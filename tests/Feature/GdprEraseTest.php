<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\EmailVerification;
use App\Models\MarketingConsent;
use App\Models\Test;
use App\Models\TrustedDevice;
use App\Models\UserPreference;
use App\Models\VerificationRateLimit;
use App\Services\DomainAuthentication\DmarcAnalyzer;
use App\Services\HubSpotLeadService;
use App\Services\SpamAlertService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pdp\Rules;
use Tests\TestCase;

/**
 * gdpr:erase efface tout pour une adresse, et rien pour les autres (T-032).
 */
class GdprEraseTest extends TestCase
{
    use RefreshDatabase;

    private function seedFor(string $email, string $suffix): void
    {
        Test::create(['unique_id' => 'MS-ER'.$suffix, 'visitor_email' => $email, 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now(), 'expires_at' => now()->addDays(7)]);
        Test::where('unique_id', 'MS-ER'.$suffix)->update(['hubspot_contact_id' => '9'.$suffix]);
        EmailVerification::create(['email' => $email, 'code' => '123456', 'ip_address' => '203.0.113.1', 'expires_at' => now()->addHour()]);
        TrustedDevice::create(['email' => $email, 'token' => str_repeat($suffix[0], 64), 'ip_address' => '203.0.113.1', 'last_used_at' => now(), 'session_started_at' => now(), 'expires_at' => now()->addDay()]);
        UserPreference::create(['email' => $email, 'language' => 'fr']);
        MarketingConsent::record($email, 'fr', '203.0.113.1');
        VerificationRateLimit::create(['type' => 'test_email', 'identifier' => strtolower($email), 'attempts' => 1, 'reset_at' => now()->endOfDay()]);
        $account = EmailAccount::firstOrCreate(['email' => 'seed@example.org'], ['provider' => 'imap', 'is_active' => true]);
        DB::table('test_results')->insert([
            'test_id' => Test::where('unique_id', 'MS-ER'.$suffix)->value('id'), 'email_account_id' => $account->id,
            'placement' => 'inbox', 'subject' => 's', 'from_email' => 'f@example.org', 'folder_name' => 'INBOX',
            'size_bytes' => 1, 'raw_headers' => 'X: y', 'email_date' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_everything_kept_for_an_address_is_erased(): void
    {
        $this->seedFor('Alice@Example.com', '1111');
        $this->seedFor('bob@example.com', '2222');

        Test::where('unique_id', 'MS-ER1111')->update(['spam_alert_sent_at' => now()]);

        $this->artisan('gdpr:erase', ['email' => 'alice@example.com'])
            ->expectsOutputToContain('Fiche HubSpot à effacer à la main')
            // Les alertes Slack ne portent qu'une adresse masquée : l'identifiant du test les retrouve (revue de b569fbe)
            ->expectsOutputToContain('MS-ER1111')
            ->assertSuccessful();

        $this->assertSame(0, Test::whereRaw('LOWER(visitor_email) = ?', ['alice@example.com'])->count());
        $this->assertSame(0, EmailVerification::where('email', 'Alice@Example.com')->count());
        $this->assertSame(0, TrustedDevice::where('email', 'Alice@Example.com')->count());
        $this->assertSame(0, UserPreference::where('email', 'Alice@Example.com')->count());

        $this->assertSame(0, MarketingConsent::where('email', 'alice@example.com')->count());
        $this->assertSame(0, VerificationRateLimit::where('identifier', 'alice@example.com')->count());
        $this->assertSame(1, DB::table('test_results')->count());   // celui de bob

        $this->assertSame(1, Test::where('visitor_email', 'bob@example.com')->count());
        $this->assertSame(1, MarketingConsent::where('email', 'bob@example.com')->count());
        $this->assertSame(1, TrustedDevice::where('email', 'bob@example.com')->count());
    }

    public function test_a_colleague_domain_contact_is_never_listed_for_erasure(): void
    {
        // La fiche de domaine est celle d'un autre testeur : seuls les chiffres des alertes de bob, ne pas la supprimer (T-067)
        Test::create(['unique_id' => 'MS-ERDOM1', 'visitor_email' => 'bob@acme.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now(), 'expires_at' => now()->addDays(7)]);
        Test::where('unique_id', 'MS-ERDOM1')->update(['hubspot_domain_contact_id' => '777']);

        // Sortie entière : la fiche et la consigne sont dans le même message
        $this->assertSame(0, Artisan::call('gdpr:erase', ['email' => 'bob@acme.com']));
        $output = Artisan::output();

        $this->assertStringNotContainsString('Fiche HubSpot à effacer à la main', $output);
        $this->assertMatchesRegularExpression('/autre testeur du domaine : contact 777 .*ne pas la supprimer/u', $output);
    }

    public function test_erasing_the_owner_of_a_domain_contact_detaches_the_colleagues(): void
    {
        // Sinon le regroupement continuerait d'écrire sur la fiche de la personne effacée (T-067)
        $this->seedFor('alice@acme.com', '7777');
        Test::create(['unique_id' => 'MS-ERDOM2', 'visitor_email' => 'bob@acme.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now(), 'expires_at' => now()->addDays(7)]);
        Test::where('unique_id', 'MS-ERDOM2')->update(['hubspot_domain_contact_id' => '97777']);

        $this->assertSame(0, Artisan::call('gdpr:erase', ['email' => 'alice@acme.com']));

        $this->assertNull(Test::where('unique_id', 'MS-ERDOM2')->value('hubspot_domain_contact_id'));
        $this->assertStringContainsString('Tests de collègues détachés de cette fiche : 1', Artisan::output());
    }

    public function test_colleagues_are_detached_before_the_hubspot_lookup(): void
    {
        // Les tests effacés emportent l'id de la fiche : si la commande meurt pendant la recherche
        // HubSpot, les collègues doivent déjà en être détachés, un nouveau lancement ne la retrouverait plus
        $this->seedFor('alice@acme.com', '7777');
        Test::create(['unique_id' => 'MS-ERDOM4', 'visitor_email' => 'bob@acme.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now(), 'expires_at' => now()->addDays(7)]);
        Test::where('unique_id', 'MS-ERDOM4')->update(['hubspot_domain_contact_id' => '97777']);
        $attachedDuringLookup = 'non appelé';
        $this->partialMock(HubSpotLeadService::class, function ($mock) use (&$attachedDuringLookup) {
            $mock->shouldReceive('contactIdFor')->andReturnUsing(function () use (&$attachedDuringLookup) {
                $attachedDuringLookup = Test::where('unique_id', 'MS-ERDOM4')->value('hubspot_domain_contact_id');

                throw new \RuntimeException('cURL error 28 for https://api.hubapi.com/crm/v3/objects/contacts/alice%40acme.com');
            });
        });

        $this->assertSame(0, Artisan::call('gdpr:erase', ['email' => 'alice@acme.com']));

        $this->assertNull($attachedDuringLookup);
        $this->assertStringNotContainsString('alice%40acme.com', Artisan::output());
    }

    public function test_a_contact_only_hubspot_knows_is_detached_from_the_colleagues(): void
    {
        // Les tests d'alice déjà purgés : seule la recherche HubSpot par adresse retrouve sa fiche (revue de 523c0cd)
        Test::create(['unique_id' => 'MS-ERDOM5', 'visitor_email' => 'bob@acme.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now(), 'expires_at' => now()->addDays(7)]);
        Test::where('unique_id', 'MS-ERDOM5')->update(['hubspot_domain_contact_id' => '95555']);
        $this->partialMock(HubSpotLeadService::class, fn ($mock) => $mock->shouldReceive('contactIdFor')->andReturn('95555'));

        $this->assertSame(0, Artisan::call('gdpr:erase', ['email' => 'alice@acme.com']));

        $this->assertNull(Test::where('unique_id', 'MS-ERDOM5')->value('hubspot_domain_contact_id'));
        $this->assertStringContainsString('Tests de collègues détachés de cette fiche : 1', Artisan::output());
    }

    public function test_an_alert_syncing_the_domain_holds_the_erasure_back(): void
    {
        // Un job d'alerte en vol a lu la fiche du domaine : détacher pendant qu'il tient le verrou, il la
        // rattacherait juste après ; la commande attend le verrou des alertes, sinon s'arrête sans rien effacer (revue de 523c0cd)
        DmarcAnalyzer::useRules(Rules::fromString("com\n"));
        $this->seedFor('alice@acme.com', '7777');
        $lock = Cache::lock(SpamAlertService::hubspotLockKey('acme.com'), 60);
        $this->assertTrue($lock->get());

        try {
            $this->assertSame(1, Artisan::call('gdpr:erase', ['email' => 'alice@acme.com']));
            $this->assertSame(1, Test::where('visitor_email', 'alice@acme.com')->count());
            $this->assertStringContainsString('relancer la commande', Artisan::output());
        } finally {
            $lock->release();
            DmarcAnalyzer::useRules(null);
        }
    }

    public function test_an_alert_syncing_a_webmail_address_holds_its_erasure_back(): void
    {
        // Sans domaine regroupé, le verrou des alertes porte sur l'adresse elle-même (revue de b46015f)
        $this->seedFor('alice@gmail.com', '7778');
        $lock = SpamAlertService::hubspotLock(SpamAlertService::hubspotLockScope('alice@gmail.com'));
        $this->assertTrue($lock->get());

        try {
            $this->assertSame(1, Artisan::call('gdpr:erase', ['email' => 'alice@gmail.com']));
            $this->assertSame(1, Test::where('visitor_email', 'alice@gmail.com')->count());
        } finally {
            $lock->release();
        }
    }

    public function test_a_database_failure_erases_nothing_and_logs_no_address(): void
    {
        // Le message d'une QueryException porte les valeurs liées, donc l'adresse, et la console le
        // journalise (revue de b46015f)
        $this->seedFor('alice@acme.com', '7779');
        DB::statement('DROP TABLE user_preferences');

        $this->assertSame(1, Artisan::call('gdpr:erase', ['email' => 'alice@acme.com']));

        $this->assertStringContainsString('SQLSTATE', Artisan::output());
        $this->assertStringNotContainsString('alice@acme.com', Artisan::output());
        $this->assertSame(1, Test::where('visitor_email', 'alice@acme.com')->count());
    }

    public function test_a_database_failure_after_the_erasure_still_lists_the_domain_contact(): void
    {
        // Le second détachement suit la validation de l'effacement : son échec ne doit ni passer pour une
        // annulation, ni taire la fiche de domaine, que la relance ne retrouverait plus (revue de 7bfe2b5)
        foreach (['MS-ERDOM8' => ['alice@acme.com', '97777'], 'MS-ERDOM9' => ['bob@acme.com', '95555']] as $id => [$email, $contact]) {
            Test::create(['unique_id' => $id, 'visitor_email' => $email, 'visitor_ip' => '203.0.113.1',
                'timeout_at' => now(), 'expires_at' => now()->addDays(7)]);
            Test::where('unique_id', $id)->update(['hubspot_domain_contact_id' => $contact]);
        }
        $this->partialMock(HubSpotLeadService::class, fn ($mock) => $mock->shouldReceive('contactIdFor')->andReturn('95555'));
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) {
            if (str_starts_with($sql, 'update "tests"') && in_array('95555', $bindings, true)) {
                throw new QueryException('pgsql', $sql, $bindings, new \PDOException('serialization failure'));
            }
        });

        $this->assertSame(1, Artisan::call('gdpr:erase', ['email' => 'alice@acme.com']));

        $output = Artisan::output();
        $this->assertSame(0, Test::where('visitor_email', 'alice@acme.com')->count());
        $this->assertStringContainsString('Fiche HubSpot d\'un autre testeur du domaine', $output);
        $this->assertStringContainsString('Effacement validé', $output);
        $this->assertStringNotContainsString('alice@acme.com', $output);
    }

    public function test_a_failed_count_in_a_dry_run_never_claims_an_erasure(): void
    {
        // En --dry-run, le second détachement n'est qu'un comptage : son échec ne doit pas dire « Effacement
        // validé » (revue de 1477927)
        Test::create(['unique_id' => 'MS-ERDRY1', 'visitor_email' => 'bob@acme.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now(), 'expires_at' => now()->addDays(7)]);
        Test::where('unique_id', 'MS-ERDRY1')->update(['hubspot_domain_contact_id' => '95555']);
        $this->seedFor('alice@acme.com', '7780');
        $this->partialMock(HubSpotLeadService::class, fn ($mock) => $mock->shouldReceive('contactIdFor')->andReturn('95555'));
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) {
            if (str_starts_with($sql, 'select count(*) as aggregate from "tests" where "hubspot_domain_contact_id" in')
                && in_array('95555', $bindings, true)) {
                throw new QueryException('pgsql', $sql, $bindings, new \PDOException('serialization failure'));
            }
        });

        // $this->artisan() et non Artisan::output(), vide au premier test d'un processus (T-095)
        $this->artisan('gdpr:erase', ['email' => 'alice@acme.com', '--dry-run' => true])
            ->expectsOutputToContain('Simulation')
            // Le comptage a échoué : un nombre affiché serait faux (revue de b569fbe)
            ->expectsOutputToContain('à détacher de cette fiche : inconnu')
            ->doesntExpectOutputToContain('Effacement validé')
            ->assertExitCode(1);

        $this->assertSame(1, Test::where('visitor_email', 'alice@acme.com')->count());
    }

    public function test_alerts_of_purged_tests_are_searched_by_the_masked_address(): void
    {
        // Les tests partent au bout de la rétention, leurs alertes Slack restent : sans identifiant, la
        // forme masquée qu'elles montrent est la seule piste (revue de a2e449c)
        MarketingConsent::record('alice@acme.com', 'fr', '203.0.113.1');

        // Une seule attente : une négative sur ce message serait prise par la positive (.claude/testing.md)
        $this->artisan('gdpr:erase', ['email' => 'alice@acme.com'])
            ->expectsOutputToContain('a***@acme.com')
            ->assertSuccessful();
    }

    public function test_the_slack_step_names_the_sending_domains_to_tell_alerts_apart(): void
    {
        // a***@acme.com est aussi l'adresse masquée d'adam@acme.com : le domaine d'envoi n'est qu'un indice
        // entre organisations différentes, l'historique de la fiche liste les tests de l'adresse (revue de e65a871)
        $this->seedFor('alice@acme.com', '7781');
        Test::where('unique_id', 'MS-ER7781')->update(['sending_domain' => 'brand.example']);

        // Une attente par message : deux attentes dans le même message, une seule serait cochée
        $this->artisan('gdpr:erase', ['email' => 'alice@acme.com'])
            ->expectsOutputToContain('brand.example')
            ->expectsOutputToContain('mailsoar_test_report_url')
            ->assertSuccessful();
    }

    public function test_the_slack_step_says_unattributable_alerts_stay_in_slack(): void
    {
        // Décision de l'utilisateur du 2026-12-14 (T-100) : les alertes que la consigne ne peut pas
        // attribuer restent dans Slack, la consigne le dit au lieu de laisser la question ouverte
        $this->seedFor('alice@acme.com', '7787');

        $this->artisan('gdpr:erase', ['email' => 'alice@acme.com'])
            ->expectsOutputToContain('restent dans Slack')
            ->assertSuccessful();
    }

    public function test_alerts_of_colleagues_added_to_the_contact_to_erase_are_kept(): void
    {
        // adam@acme.com, rattaché à la fiche d'alice, a la même adresse masquée, le même bouton HubSpot et
        // souvent le même domaine d'envoi : seule la note de son alerte le distingue, et l'historique de
        // mailsoar_test_sending_domain mêle ses domaines à ceux d'alice (revue de 6122921)
        $this->seedFor('alice@acme.com', '7782');

        $this->artisan('gdpr:erase', ['email' => 'alice@acme.com'])
            ->expectsOutputToContain('« '.SpamAlertService::DOMAIN_CONTACT_NOTE.' »')
            ->doesntExpectOutputToContain('mailsoar_test_sending_domain')
            ->assertSuccessful();
    }

    public function test_a_sending_domain_cannot_send_control_bytes_to_the_terminal(): void
    {
        // OutputFormatter::escape() laisse passer ESC : une séquence venue du d= d'une signature DKIM
        // masquerait ou réécrirait la sortie de l'opérateur (revue de 5f193e2)
        $this->seedFor('alice@acme.com', '7784');
        Test::where('unique_id', 'MS-ER7784')->update(['sending_domain' => "x\e[8m.example"]);

        $this->artisan('gdpr:erase', ['email' => 'alice@acme.com'])
            ->doesntExpectOutputToContain("\e")
            ->assertSuccessful();
    }

    public function test_a_sending_domain_cannot_send_c1_controls_to_the_terminal(): void
    {
        // U+009B (CSI) encodé en UTF-8 : un octet à la fois, la regex C0 le laissait passer, et des
        // terminaux l'interprètent comme ESC [ (revue de 91f7473)
        $this->seedFor('alice@acme.com', '7785');
        Test::where('unique_id', 'MS-ER7785')->update(['sending_domain' => "x\u{9B}8m.example"]);

        $this->artisan('gdpr:erase', ['email' => 'alice@acme.com'])
            ->doesntExpectOutputToContain("\u{9B}")
            ->assertSuccessful();
    }

    public function test_a_sending_domain_cannot_reorder_the_terminal_line(): void
    {
        // U+202E (bidi) retourne l'affichage du reste de la consigne, sur tout terminal (revue de 91f7473)
        $this->seedFor('alice@acme.com', '7786');
        Test::where('unique_id', 'MS-ER7786')->update(['sending_domain' => "x\u{202E}elpmaxe.com"]);

        $this->artisan('gdpr:erase', ['email' => 'alice@acme.com'])
            ->doesntExpectOutputToContain("\u{202E}")
            ->assertSuccessful();
    }

    public function test_a_sending_domain_with_console_tags_does_not_break_the_slack_step(): void
    {
        // Le domaine d'envoi peut venir du d= d'une signature DKIM, que l'expéditeur choisit ; affiché sans
        // échappement, « <fg=zz> » lèverait une exception après l'effacement validé (revue de 6122921)
        $this->seedFor('alice@acme.com', '7783');
        Test::where('unique_id', 'MS-ER7783')->update(['sending_domain' => '<fg=zz>.example']);

        $this->artisan('gdpr:erase', ['email' => 'alice@acme.com'])
            ->expectsOutputToContain('<fg=zz>.example')
            ->assertSuccessful();
    }

    public function test_a_dry_run_detaches_no_colleague(): void
    {
        $this->seedFor('alice@acme.com', '7777');
        Test::create(['unique_id' => 'MS-ERDOM3', 'visitor_email' => 'bob@acme.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now(), 'expires_at' => now()->addDays(7)]);
        Test::where('unique_id', 'MS-ERDOM3')->update(['hubspot_domain_contact_id' => '97777']);

        $this->assertSame(0, Artisan::call('gdpr:erase', ['email' => 'alice@acme.com', '--dry-run' => true]));

        $this->assertSame('97777', Test::where('unique_id', 'MS-ERDOM3')->value('hubspot_domain_contact_id'));
        $this->assertStringContainsString('Tests de collègues à détacher de cette fiche : 1', Artisan::output());
    }

    public function test_dry_run_erases_nothing(): void
    {
        $this->seedFor('alice@example.com', '1111');

        $this->artisan('gdpr:erase', ['email' => 'alice@example.com', '--dry-run' => true])->assertSuccessful();

        $this->assertSame(1, Test::count());
    }
}
