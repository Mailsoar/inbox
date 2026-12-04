<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\Test;
use App\Services\ComplianceScoreService;
use App\Services\SpamAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * Une seule règle de placement pour le score, les barres, le titre et l'alerte (T-040).
 */
class PlacementRuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mailsoar.spam_alert.enabled' => true,
            'mailsoar.spam_alert.threshold' => 25,
            'mailsoar.spam_alert.excluded_domains' => '',
            'services.slack_feedback.bot_token' => 'xoxb-test',
            'services.slack_feedback.channel_id' => 'C123',
            'services.hubspot.access_token' => null,
        ]);
        Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '111.222'])]);
    }

    /** @param array<int, string|null> $placements une entrée par boîte, null = rien reçu, unreachable = relevé en échec */
    private function scenario(array $placements, string $uid = 'MS-PLC001', ?string $sendingDomain = 'brand.example'): Test
    {
        $test = Test::create([
            'unique_id' => $uid, 'visitor_email' => 'alice@gmail.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7),
        ]);
        DB::table('tests')->where('id', $test->id)->update(['sending_domain' => $sendingDomain]);

        foreach ($placements as $i => $placement) {
            $account = EmailAccount::create(['email' => "box{$i}-{$uid}@example.com", 'provider' => 'gmail', 'is_active' => true]);
            // « unreachable » : relevé en échec, rien reçu
            $unreachable = $placement === 'unreachable';
            $placement = $unreachable ? null : $placement;
            $test->emailAccounts()->attach($account->id, [
                'email_received' => $placement !== null, 'check_error' => $unreachable ? 'IMAP login refused' : null,
            ]);
            if ($placement !== null) {
                DB::table('test_results')->insert([
                    'test_id' => $test->id, 'email_account_id' => $account->id, 'placement' => $placement,
                    'subject' => 'S', 'from_email' => 'news@brand.example', 'folder_name' => 'X', 'size_bytes' => 1,
                    'raw_headers' => 'X: y', 'email_date' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        return $test->fresh(['results', 'emailAccounts']);
    }

    public function test_tabs_count_as_inbox_in_the_title_and_the_provider_bars(): void
    {
        $test = $this->scenario(['inbox', 'promotions', 'social', 'spam']);

        $counts = ComplianceScoreService::placementCounts($test->results, 4);
        $bars = app(ComplianceScoreService::class)->byProvider($test);

        $this->assertSame(3, $counts['inbox']);
        $this->assertSame(2, $counts['tabs']);
        $this->assertSame(3, $bars[0]['inbox']);
        $this->assertSame(75, $bars[0]['rate']);
    }

    public function test_the_alert_divides_by_every_box_like_the_public_page(): void
    {
        // 2 reçus sur 10, tous deux en spam : 20 %, pas 100 %
        $test = $this->scenario(['spam', 'spam', ...array_fill(0, 8, null)]);

        $this->assertSame('below_threshold', app(SpamAlertService::class)->handle($test));
    }

    public function test_a_zero_threshold_does_not_alert_without_spam(): void
    {
        config(['mailsoar.spam_alert.threshold' => 0]);

        $this->assertSame('below_threshold', app(SpamAlertService::class)->handle($this->scenario([null, null])));
    }

    public function test_without_sending_domain_a_webmail_visitor_does_not_join_another_thread(): void
    {
        $earlier = $this->scenario(['spam'], 'MS-PLC002', null);
        DB::table('tests')->where('id', $earlier->id)->update(['spam_alert_sent_at' => now(), 'spam_alert_slack_ts' => '999.000']);

        $result = app(SpamAlertService::class)->handle($this->scenario(['spam'], 'MS-PLC003', null));

        $this->assertSame('sent', $result);
    }

    public function test_an_analysis_failure_releases_the_reservation(): void
    {
        $test = $this->scenario(['spam']);
        $compliance = Mockery::mock(ComplianceScoreService::class);
        $compliance->shouldReceive('analyze')->andThrow(new \RuntimeException('boom'));
        $this->app->instance(ComplianceScoreService::class, $compliance);

        try {
            app(SpamAlertService::class)->handle($test);
        } catch (\RuntimeException) {
        }

        $this->assertNull($test->fresh()->spam_alert_sent_at);
    }

    public function test_an_unreachable_box_is_left_out_instead_of_counted_as_not_delivered(): void
    {
        $test = $this->scenario(['inbox', 'unreachable', 'unreachable', null]);

        $analysis = app(ComplianceScoreService::class)->analyze($test);
        $row = app(ComplianceScoreService::class)->byProvider($test)[0];

        $this->assertSame(2, $analysis['placement']['total']);
        $this->assertSame(2, $analysis['placement']['unavailable']);
        $this->assertSame(2, $row['unavailable']);
        $this->assertSame(50, $row['rate']);
        $this->assertSame(['not_received' => 1, 'unavailable' => 2], collect($this->getJson("/test/{$test->unique_id}/status")->json('accounts'))
            ->reject(fn ($a) => $a['received'])
            ->countBy(fn ($a) => $a['unavailable'] ? 'unavailable' : 'not_received')->sortKeys()->all());
    }

    public function test_all_received_in_tabs_does_not_read_as_only_n_of_n(): void
    {
        $test = $this->scenario(['promotions', 'promotions', 'updates', 'inbox']);
        $counts = ComplianceScoreService::placementCounts($test->results, 4);
        $analysis = ['score' => 70, 'auth_score' => 100, 'placement_score' => 70];

        $this->assertSame('verdict_placement_tabs', ComplianceScoreService::verdictKey($analysis, $counts));
        $this->assertSame('verdict_placement_weak', ComplianceScoreService::verdictKey($analysis, ['inbox' => 2, 'total' => 4, 'tabs' => 1]));
    }

    public function test_the_live_feed_treats_tabs_as_inbox_and_labels_other_folders(): void
    {
        $this->scenario(['promotions', 'other']);

        $page = $this->get('/MS-PLC001')->assertOk();

        $page->assertSee('"inboxPlacements":["inbox","promotions","updates","forums","social"]', false);
        $page->assertSee(json_encode(__('messages.results.other_folder')), false);
    }

    public function test_the_results_say_how_many_boxes_were_unreachable(): void
    {
        $test = $this->scenario(['inbox', 'unreachable', null]);
        DB::table('tests')->where('id', $test->id)->update(['status' => 'completed', 'language' => 'fr']);

        // X/Y et la barre du fournisseur rétrécissent : la page dit pourquoi (T-066)
        $this->get('/MS-PLC001?lang=fr')->assertOk()->assertSee('1 boîte injoignable, hors du calcul');
    }
}
