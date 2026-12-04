<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\EmailAccount;
use App\Models\Test;
use App\Services\ComplianceScoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Statut « en cours » posé sur le chemin vivant, délai du recheck, BIMI lu dans le DNS (T-054).
 */
class TestLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function withBoxes(int $boxes, array $extra = []): Test
    {
        $test = Test::create([
            'unique_id' => 'MS-LIF001', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7),
        ] + $extra);
        foreach (range(1, $boxes) as $i) {
            $account = EmailAccount::create(['email' => "box{$i}@example.com", 'provider' => 'gmail', 'is_active' => true]);
            $test->emailAccounts()->attach($account->id, ['email_received' => false]);
        }

        return $test->fresh();
    }

    public function test_the_first_email_puts_the_test_in_progress(): void
    {
        $test = $this->withBoxes(2);
        DB::table('test_email_accounts')->where('test_id', $test->id)->limit(1)
            ->whereIn('email_account_id', [$test->emailAccounts->first()->id])->update(['email_received' => true]);

        $test->syncReceivedAndComplete();

        $this->assertSame('in_progress', $test->fresh()->status);
    }

    public function test_a_recheck_uses_the_configured_test_duration(): void
    {
        config(['mailsoar.email_check_timeout_minutes' => 45]);
        $this->freezeTime();
        $test = $this->withBoxes(1, ['status' => 'timeout']);
        $admin = AdminUser::create(['name' => 'S', 'email' => 's@example.com', 'role' => 'super_admin', 'is_active' => true]);

        $this->actingAs($admin, 'admin')->patch(route('admin.tests.force-recheck', $test))->assertRedirect();

        $this->assertSame(now()->addMinutes(45)->toDateTimeString(), $test->fresh()->timeout_at->toDateTimeString(), (string) session('error'));
    }

    public function test_bimi_is_read_from_the_dns_analysis_not_from_the_unwritten_column(): void
    {
        $test = $this->withBoxes(1, ['domain_analysis' => ['bimi' => ['configured' => true]]]);
        $account = $test->emailAccounts->first();
        DB::table('test_results')->insert([
            'test_id' => $test->id, 'email_account_id' => $account->id, 'placement' => 'inbox', 'spf_result' => 'pass',
            'subject' => 'S', 'from_email' => 'a@brand.example', 'folder_name' => 'INBOX', 'size_bytes' => 1,
            'raw_headers' => 'X: y', 'email_date' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $analysis = app(ComplianceScoreService::class)->analyze($test->fresh(['results', 'emailAccounts']));

        $this->assertSame('pass', $analysis['checks']['bimi']['status']);
    }
}
