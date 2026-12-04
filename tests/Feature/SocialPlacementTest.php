<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\Test;
use App\Services\ComplianceScoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * L'onglet Social de Gmail est un placement accepté par la base (T-041).
 */
class SocialPlacementTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_result_in_the_social_tab_is_stored(): void
    {
        $test = Test::create([
            'unique_id' => 'MS-SOC001', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now(), 'expires_at' => now()->addDays(7),
        ]);
        $account = EmailAccount::create(['email' => 'box@example.com', 'provider' => 'gmail', 'is_active' => true]);

        DB::table('test_results')->insert([
            'test_id' => $test->id, 'email_account_id' => $account->id, 'placement' => 'social',
            'subject' => 'Subject', 'from_email' => 'sender@example.org',
            'folder_name' => 'CATEGORY_SOCIAL', 'size_bytes' => 100, 'raw_headers' => 'X: y', 'email_date' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame('social', DB::table('test_results')->value('placement'));
    }

    public function test_the_social_tab_scores_like_the_other_gmail_tabs(): void
    {
        $credit = (new \ReflectionClassConstant(ComplianceScoreService::class, 'PLACEMENT_CREDIT'))->getValue();

        $this->assertSame($credit['promotions'], $credit['social'] ?? null);
    }

    public function test_the_live_feed_does_not_label_the_social_tab_as_spam(): void
    {
        $test = Test::create([
            'unique_id' => 'MS-SOC002', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7),
        ]);

        $this->get('/'.$test->unique_id)->assertOk()->assertSee("case 'social'", false);
    }
}
