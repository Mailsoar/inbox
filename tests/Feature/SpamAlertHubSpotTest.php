<?php

namespace Tests\Feature;

use App\Models\EmailProvider;
use App\Models\MarketingConsent;
use App\Models\Test;
use App\Services\ComplianceScoreService;
use App\Services\DomainAuthentication\DmarcAnalyzer;
use App\Services\SpamAlertService;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Pdp\Rules;
use Tests\Concerns\BuildsAlertScenarios;
use Tests\TestCase;

/**
 * Une seule fiche HubSpot par domaine professionnel : le premier testeur alerté sans fiche la crée,
 * l'alerte d'un collègue sans fiche n'y met à jour que les chiffres du test (T-067).
 */
class SpamAlertHubSpotTest extends TestCase
{
    use BuildsAlertScenarios, RefreshDatabase;

    /** @var array<string, array{email:string, properties:array<string, mixed>}> fiches du faux HubSpot */
    private array $contacts = [];

    private int $nextId = 500;

    private int $hubspotCalls = 0;

    private int $uid = 0;

    /** HubSpot injoignable : chaque appel échoue comme un délai de cURL dépassé. */
    private bool $hubspotDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mailsoar.spam_alert.enabled' => true,
            'mailsoar.spam_alert.threshold' => 25,
            'mailsoar.spam_alert.excluded_domains' => '',
            'mailsoar.free_email_domains' => [],
            'mailsoar.free_email_domains_extra' => '',
            'services.slack_feedback.bot_token' => 'xoxb-test',
            'services.slack_feedback.channel_id' => 'C123',
            'services.hubspot.access_token' => 'token',
            'services.hubspot.portal_id' => '42',
        ]);
        Cache::flush();
        EmailProvider::create(['name' => 'gmail', 'display_name' => 'Gmail', 'provider_type' => 'b2c',
            'is_valid' => true, 'is_active' => true, 'detection_priority' => 10, 'domains' => ['gmail.com']]);
        // Liste des suffixes réduite, chargée comme celle de la production : sans liste, pas de regroupement
        DmarcAnalyzer::useRules(Rules::fromString("com\nfr\ngouv.fr\nco.uk\n"));
        Http::fake(fn (Request $request) => $this->respond($request));
    }

    protected function tearDown(): void
    {
        // parent::tearDown quoi qu'il arrive : sinon la transaction du test reste ouverte et bloque le suivant
        try {
            DmarcAnalyzer::useRules(null);
        } finally {
            parent::tearDown();
        }
    }

    /** Faux HubSpot (lecture par adresse ou par id, création, mise à jour) et faux Slack. */
    private function respond(Request $request)
    {
        if (str_contains($request->url(), 'slack.com')) {
            return Http::response(['ok' => true, 'ts' => '111.222']);
        }

        $this->hubspotCalls++;
        if ($this->hubspotDown) {
            // Le message de cURL finit par l'URL, qui porte l'adresse cherchée
            throw new ConnectException('cURL error 28: Operation timed out after 10001 milliseconds for '.$request->url(), $request->toPsrRequest());
        }
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $key = rawurldecode(trim(substr($path, strlen('/crm/v3/objects/contacts')), '/'));
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if ($request->method() === 'POST') {
            $id = (string) $this->nextId++;
            $this->contacts[$id] = ['email' => $request->data()['properties']['email'], 'properties' => $request->data()['properties']];

            return Http::response(['id' => $id], 201);
        }

        $id = ($query['idProperty'] ?? null) === 'email'
            ? collect($this->contacts)->search(fn ($contact) => strcasecmp($contact['email'], $key) === 0)
            : (isset($this->contacts[$key]) ? $key : false);
        if ($id === false) {
            return Http::response(['status' => 'error'], 404);
        }

        if ($request->method() === 'PATCH') {
            $this->contacts[$id]['properties'] = array_merge($this->contacts[$id]['properties'], $request->data()['properties']);
        }

        return Http::response(['id' => (string) $id, 'properties' => $this->contacts[$id]['properties']]);
    }

    /** Test en alerte (une boîte, en spam) pour cette adresse, passé dans l'alerte ; rendu relu. */
    private function alert(string $email, bool $lastAttempt = false): Test
    {
        $test = $this->scenario(['spam'], sprintf('MS-HS%04d', ++$this->uid), 'brand.example', $email);
        app(SpamAlertService::class)->handle($test, false, $lastAttempt);

        return $test->fresh();
    }

    /** @return array<int, array<string, mixed>> propriétés des PATCH envoyés à cette fiche */
    private function patchesTo(string $id): array
    {
        return Http::recorded(fn (Request $request) => $request->method() === 'PATCH' && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), "/{$id}"))
            ->map(fn ($pair) => $pair[0]->data()['properties'])->values()->all();
    }

    private function lastSlackText(): string
    {
        $request = Http::recorded(fn (Request $request) => str_contains($request->url(), 'slack.com'))->last()[0];

        return json_encode($request->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function test_a_colleague_alert_updates_the_domain_contact_instead_of_creating_one(): void
    {
        $alice = $this->alert('Alice@acme.com');
        $bob = $this->alert('bob@acme.com');

        $this->assertCount(1, $this->contacts);
        $id = $alice->hubspot_contact_id;
        $this->assertNotNull($id);
        $this->assertSame($id, $bob->hubspot_domain_contact_id);
        $this->assertNull($bob->hubspot_contact_id);
        $this->assertSame(2, (int) $this->contacts[$id]['properties']['mailsoar_test_alert_count']);
        $this->assertStringContainsString('HubSpot: added to the existing contact for acme.com', $this->lastSlackText());
    }

    public function test_a_colleague_patch_carries_only_the_test_figures(): void
    {
        // Ni liens, ni langue, ni consentement, ni base légale, ni cycle de vie, ni propriétaire, ni adresse
        $alice = $this->alert('alice@acme.com');
        MarketingConsent::record('bob@acme.com', 'fr', '203.0.113.1');
        DB::table('tests')->update(['language' => 'fr']);

        $this->alert('bob@acme.com');

        $patches = $this->patchesTo($alice->hubspot_contact_id);
        $this->assertCount(1, $patches);
        $keys = array_keys($patches[0]);
        sort($keys);
        $this->assertSame(['mailsoar_test_alert_count', 'mailsoar_test_alerted_at', 'mailsoar_test_score',
            'mailsoar_test_sending_domain', 'mailsoar_test_spam_rate'], $keys);
    }

    public function test_the_domain_contact_is_found_through_a_colleague_once_the_first_test_is_gone(): void
    {
        $alice = $this->alert('alice@acme.com');
        $this->alert('bob@acme.com');
        Test::whereKey($alice->id)->delete();

        $carol = $this->alert('carol@acme.com');

        $this->assertCount(1, $this->contacts);
        $this->assertSame($alice->hubspot_contact_id, $carol->hubspot_domain_contact_id);
    }

    public function test_the_domain_is_matched_whatever_the_case_and_the_subdomain(): void
    {
        $alice = $this->alert('alice@acme.com');
        $bob = $this->alert('Bob@MAIL.ACME.com');

        $this->assertCount(1, $this->contacts);
        $this->assertSame($alice->hubspot_contact_id, $bob->hubspot_domain_contact_id);
    }

    public function test_a_tester_with_their_own_contact_updates_it_as_before(): void
    {
        $this->contacts['900'] = ['email' => 'bob@acme.com', 'properties' => ['mailsoar_test_alert_count' => 3]];
        $this->alert('alice@acme.com');

        $bob = $this->alert('bob@acme.com');

        $this->assertSame('900', $bob->hubspot_contact_id);
        $this->assertNull($bob->hubspot_domain_contact_id);
        $this->assertArrayHasKey('mailsoar_test_report_url', $this->patchesTo('900')[0]);
        $this->assertSame(4, (int) $this->contacts['900']['properties']['mailsoar_test_alert_count']);
    }

    public function test_webmail_addresses_keep_one_contact_each(): void
    {
        $this->alert('a@gmail.com');
        $this->alert('b@gmail.com');

        $this->assertCount(2, $this->contacts);
    }

    public function test_without_the_public_suffix_list_colleagues_keep_one_contact_each(): void
    {
        // Le repli à libellés regrouperait tous les *.gouv.fr : sans la liste, une fiche par adresse.
        // false et non null : null relirait le fichier de storage/app/psl, s'il est posé
        DmarcAnalyzer::useRules(false);

        $this->alert('alice@acme.com');
        $this->alert('bob@acme.com');

        $this->assertCount(2, $this->contacts);
    }

    public function test_a_vanished_domain_contact_gives_the_colleague_their_own(): void
    {
        $alice = $this->alert('alice@acme.com');
        unset($this->contacts[$alice->hubspot_contact_id]);

        $bob = $this->alert('bob@acme.com');

        $this->assertCount(1, $this->contacts);
        $this->assertSame('bob@acme.com', reset($this->contacts)['email']);
        $this->assertNotNull($bob->hubspot_contact_id);
        $this->assertNull($bob->hubspot_domain_contact_id);
    }

    public function test_a_retry_makes_no_hubspot_call_and_still_names_the_domain(): void
    {
        $this->alert('alice@acme.com');
        $bob = $this->alert('bob@acme.com');
        // Slack a échoué après la synchro : la réservation est rendue, le job retente
        Test::whereKey($bob->id)->update(['spam_alert_sent_at' => null]);
        $calls = $this->hubspotCalls;

        app(SpamAlertService::class)->handle($bob->fresh());

        $this->assertSame($calls, $this->hubspotCalls);
        $this->assertStringContainsString('HubSpot: added to the existing contact for acme.com', $this->lastSlackText());
    }

    public function test_a_retry_names_the_domain_contact_even_if_the_domain_became_a_webmail(): void
    {
        // La note dépend de la colonne, pas du domaine recalculé : sans elle, gdpr:erase ferait effacer
        // l'alerte d'un collègue dont le bouton mène à la fiche effacée (revue de 5f193e2)
        $this->alert('alice@acme.com');
        $bob = $this->alert('bob@acme.com');
        Test::whereKey($bob->id)->update(['spam_alert_sent_at' => null]);
        config(['mailsoar.free_email_domains' => ['acme.com']]);

        app(SpamAlertService::class)->handle($bob->fresh());

        $this->assertStringContainsString('HubSpot: added to the existing contact for', $this->lastSlackText());
    }

    public function test_a_retry_names_the_domain_of_the_contact_not_the_subdomain_of_the_address(): void
    {
        // bob@eu.acme.com rattaché sous acme.com : la reprise nomme la fiche, pas le sous-domaine (revue de 91f7473)
        $this->alert('alice@acme.com');
        $bob = $this->alert('bob@eu.acme.com');
        $this->assertNotNull($bob->fresh()->hubspot_domain_contact_id);
        Test::whereKey($bob->id)->update(['spam_alert_sent_at' => null]);
        config(['mailsoar.free_email_domains' => ['acme.com']]);

        app(SpamAlertService::class)->handle($bob->fresh());

        $this->assertStringContainsString('HubSpot: added to the existing contact for acme.com', $this->lastSlackText());
    }

    public function test_a_retry_without_the_public_suffix_list_does_not_guess_the_domain(): void
    {
        // Le repli à libellés donnerait gouv.fr pour une fiche regroupée sous dgfip.gouv.fr : sans la
        // liste, la reprise ne nomme pas de domaine (revue de 7410c38)
        $this->alert('alice@dgfip.gouv.fr');
        $bob = $this->alert('bob@dgfip.gouv.fr');
        $this->assertNotNull($bob->fresh()->hubspot_domain_contact_id);
        Test::whereKey($bob->id)->update(['spam_alert_sent_at' => null]);
        DmarcAnalyzer::useRules(false);

        app(SpamAlertService::class)->handle($bob->fresh());

        $this->assertStringContainsString('HubSpot: added to the existing contact for its domain', $this->lastSlackText());
    }

    public function test_a_retry_after_creating_the_contact_does_not_call_it_an_existing_one(): void
    {
        // Le premier essai a créé la fiche puis Slack a échoué : la reprise ne sait plus qui l'a créée
        $alice = $this->alert('alice@acme.com');
        Test::whereKey($alice->id)->update(['spam_alert_sent_at' => null]);

        app(SpamAlertService::class)->handle($alice->fresh());

        $this->assertStringContainsString('HubSpot: contact already synced on a previous attempt', $this->lastSlackText());
        $this->assertStringNotContainsString('existing contact updated', $this->lastSlackText());
    }

    public function test_a_sending_domain_cannot_ping_the_channel_from_the_notification_text(): void
    {
        // Le domaine d'envoi peut venir du d= DKIM, sans contrôle : le texte de notification est du mrkdwn (revue de 523c0cd)
        $test = $this->scenario(['spam'], 'MS-HSPING', '<!channel>', 'alice@acme.com');
        app(SpamAlertService::class)->handle($test);

        $slack = Http::recorded(fn (Request $request) => str_contains($request->url(), 'slack.com'))->last()[0];
        $this->assertStringNotContainsString('<!channel>', $slack['text']);
        $this->assertStringContainsString('&lt;!channel&gt;', $slack['text']);
    }

    public function test_an_alert_whose_test_was_erased_meanwhile_sends_nothing(): void
    {
        // gdpr:erase passe entre la réservation de l'alerte et la synchro HubSpot (pendant l'analyse) :
        // rien ne doit recréer la fiche de l'adresse effacée, ni partir dans Slack (revue de b46015f)
        $real = app(ComplianceScoreService::class);
        $this->partialMock(ComplianceScoreService::class, fn ($mock) => $mock->shouldReceive('analyze')
            ->andReturnUsing(function (Test $test) use ($real) {
                $analysis = $real->analyze($test);
                Test::whereKey($test->id)->delete();

                return $analysis;
            }));
        $calls = $this->hubspotCalls;
        $alice = $this->scenario(['spam'], 'MS-HSERAS', 'brand.example', 'alice@acme.com');

        $this->assertSame('erased', app(SpamAlertService::class)->handle($alice));

        $this->assertSame($calls, $this->hubspotCalls);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'slack.com'));
    }

    public function test_a_last_attempt_held_back_by_an_erasure_posts_nothing(): void
    {
        // gdpr:erase tient le verrou pendant sa recherche HubSpot, les tests déjà effacés : le dernier essai
        // ne doit pas demander dans Slack de ressaisir à la main la personne effacée (revue de 7bfe2b5)
        $real = app(ComplianceScoreService::class);
        $this->partialMock(ComplianceScoreService::class, fn ($mock) => $mock->shouldReceive('analyze')
            ->andReturnUsing(function (Test $test) use ($real) {
                $analysis = $real->analyze($test);
                Test::whereKey($test->id)->delete();

                return $analysis;
            }));
        $alice = $this->scenario(['spam'], 'MS-HSERA2', 'brand.example', 'alice@acme.com');
        $lock = SpamAlertService::hubspotLock(SpamAlertService::hubspotLockScope('alice@acme.com'));
        $this->assertTrue($lock->get());

        try {
            $this->assertSame('erased', app(SpamAlertService::class)->handle($alice, lastAttempt: true));
            Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'slack.com'));
        } finally {
            $lock->release();
        }
    }

    public function test_an_alert_whose_test_was_erased_before_its_claim_says_so(): void
    {
        // Effacé entre le calcul du taux et la réservation : « erased », pas « already_sent » (revue de 7bfe2b5)
        $alice = $this->scenario(['spam'], 'MS-HSERA3', 'brand.example', 'alice@acme.com');
        $erased = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($alice, &$erased) {
            if (! $erased && str_starts_with($sql, 'update "tests" set "spam_alert_sent_at"')) {
                $erased = true;
                Test::whereKey($alice->id)->delete();
            }
        });

        $this->assertSame('erased', app(SpamAlertService::class)->handle($alice));
        $this->assertTrue($erased);
    }

    public function test_a_failed_link_write_after_the_sync_does_not_ask_for_a_manual_entry(): void
    {
        // La fiche est écrite dans HubSpot, seul le lien local échoue : la note « add the lead manually »
        // ferait saisir un doublon (revue de b569fbe)
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) {
            if (str_starts_with($sql, 'update "tests" set "hubspot_contact_id"')) {
                throw new QueryException('pgsql', $sql, $bindings, new \PDOException('serialization failure'));
            }
        });

        $alice = $this->alert('alice@acme.com');

        $this->assertCount(1, $this->contacts);
        $this->assertNull($alice->hubspot_contact_id);
        $this->assertNotNull($alice->spam_alert_sent_at);
        $this->assertStringNotContainsString('HubSpot sync failed', $this->lastSlackText());
        $this->assertStringContainsString('HubSpot: new lead assigned', $this->lastSlackText());
    }

    public function test_a_held_domain_lock_hands_the_alert_back_for_a_retry(): void
    {
        $this->alert('alice@acme.com');
        $lock = Cache::lock(SpamAlertService::hubspotLockKey('acme.com'), 60);
        $this->assertTrue($lock->get());
        $calls = $this->hubspotCalls;
        $bob = $this->scenario(['spam'], 'MS-HSLOCK', 'brand.example', 'bob@acme.com');

        try {
            app(SpamAlertService::class)->handle($bob);
            $this->fail('Le verrou pris doit rendre la main au job');
        } catch (LockTimeoutException) {
        }

        $this->assertSame($calls, $this->hubspotCalls);
        $this->assertNull($bob->fresh()->spam_alert_sent_at);
        $lock->release();
    }

    public function test_a_held_domain_lock_on_the_last_attempt_still_sends_the_alert(): void
    {
        $this->alert('alice@acme.com');
        $lock = Cache::lock(SpamAlertService::hubspotLockKey('acme.com'), 60);
        $this->assertTrue($lock->get());

        $bob = $this->alert('bob@acme.com', lastAttempt: true);

        $this->assertNotNull($bob->spam_alert_sent_at);
        $this->assertNull($bob->hubspot_domain_contact_id);
        $this->assertStringContainsString('HubSpot sync failed: add the lead manually', $this->lastSlackText());
        $lock->release();
    }

    public function test_a_colleague_note_names_the_owner_of_the_domain_contact(): void
    {
        config(['services.hubspot.lead_owners' => [
            'en' => ['id' => '34698354', 'name' => 'Larry'], 'fr' => ['id' => '189883892', 'name' => 'Pierre'],
        ]]);
        $this->alert('alice@acme.com');   // test en français (défaut de la colonne) : fiche à Pierre

        $this->alert('bob@acme.com');

        $this->assertStringContainsString('HubSpot: added to the existing contact for acme.com, owned by Pierre', $this->lastSlackText());
    }

    public function test_a_hubspot_connection_failure_logs_no_address(): void
    {
        // Le message d'un échec de connexion porte l'URL de la recherche, donc l'adresse encodée
        $logged = [];
        Log::listen(function (MessageLogged $message) use (&$logged) {
            $logged[] = $message->message.' '.json_encode($message->context);
        });
        $this->hubspotDown = true;

        $alice = $this->alert('alice@acme.com');

        $this->assertNotNull($alice->spam_alert_sent_at);
        $this->assertStringContainsString('HubSpot sync failed: add the lead manually', $this->lastSlackText());
        $this->assertSame([], array_values(array_filter($logged, fn ($line) => str_contains($line, 'alice'))));
        $this->assertNotEmpty(array_filter($logged, fn ($line) => str_contains($line, 'ConnectionException')));
    }

    public function test_a_manual_run_on_a_held_domain_lock_sends_the_alert_with_the_manual_note(): void
    {
        // alerts:spam n'a pas d'essai suivant : comme le dernier essai du job, l'alerte part
        $this->alert('alice@acme.com');
        $lock = Cache::lock(SpamAlertService::hubspotLockKey('acme.com'), 60);
        $this->assertTrue($lock->get());
        $bob = $this->scenario(['spam'], 'MS-HSMAN', 'brand.example', 'bob@acme.com');

        $this->artisan('alerts:spam', ['unique_id' => 'MS-HSMAN'])->assertSuccessful();

        $this->assertNotNull($bob->fresh()->spam_alert_sent_at);
        $this->assertStringContainsString('HubSpot sync failed: add the lead manually', $this->lastSlackText());
        $lock->release();
    }

    public function test_no_other_tester_address_reaches_slack_or_the_logs(): void
    {
        $logged = [];
        Log::listen(function (MessageLogged $message) use (&$logged) {
            $logged[] = $message->message.' '.json_encode($message->context);
        });

        $this->alert('alice@acme.com');
        $this->alert('bob@acme.com');

        $this->assertStringNotContainsString('alice', $this->lastSlackText());
        $this->assertSame([], array_values(array_filter($logged, fn ($line) => str_contains($line, '@'))));
        $this->assertNotEmpty(array_filter($logged, fn ($line) => str_contains($line, 'acme.com') && str_contains($line, 'MS-HS0002')));
    }
}
