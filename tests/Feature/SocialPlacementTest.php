<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\Test;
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
}
