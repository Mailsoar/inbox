<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\EmailAccount;
use App\Models\Test;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Durcissements secondaires du panel (T-030).
 */
class AdminHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): AdminUser
    {
        return AdminUser::create([
            'name' => 'Super', 'email' => 'super@example.com', 'role' => 'super_admin', 'is_active' => true,
        ]);
    }

    public function test_the_newsletter_export_neutralises_spreadsheet_formulas(): void
    {
        Test::create([
            'unique_id' => 'MS-CSV001', 'visitor_email' => '=HYPERLINK("http://evil")@example.com',
            'visitor_ip' => '203.0.113.1', 'timeout_at' => now(), 'expires_at' => now()->addDays(7),
            'marketing_consent' => true, 'marketing_consent_at' => now(),
        ]);

        $csv = $this->actingAs($this->superAdmin(), 'admin')
            ->get(route('admin.newsletter.export'))->streamedContent();

        $this->assertStringNotContainsString("\n=", $csv);
        $this->assertStringContainsString("'=", $csv);
    }

    public function test_retrying_a_failed_job_runs_queue_retry_without_a_shell(): void
    {
        $id = DB::table('failed_jobs')->insertGetId([
            'uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', 'connection' => 'database', 'queue' => 'default',
            'payload' => '{}', 'exception' => 'x', 'failed_at' => now(),
        ]);
        Artisan::shouldReceive('call')->once()
            ->with('queue:retry', ['id' => ['aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee']])->andReturn(0);

        $this->actingAs($this->superAdmin(), 'admin')
            ->post(route('admin.queue.retry', $id))
            ->assertRedirect(route('admin.queue.index'));
    }

    public function test_a_catastrophic_pattern_does_not_hang_the_pattern_tester(): void
    {
        $started = microtime(true);

        $this->actingAs($this->superAdmin(), 'admin')
            ->postJson(route('admin.antispam-systems.test-patterns'), [
                'patterns' => ['(a+)+$', 'x~y'],
                'headers' => str_repeat('a', 5000).'!',
            ])->assertOk();

        $this->assertLessThan(2.0, microtime(true) - $started);
    }

    public function test_pages_touched_by_the_xss_fixes_still_render(): void
    {
        config(['mailsoar.standalone.frame_ancestors' => 'https://www.mailsoar.com https://*.mailsoar.com']);
        $account = EmailAccount::create(['email' => 'box@example.com', 'provider' => 'imap', 'is_active' => true]);

        $admin = $this->superAdmin();
        $this->actingAs($admin, 'admin')->get(route('admin.email-accounts.create'))->assertOk();
        $this->actingAs($admin, 'admin')->get(route('admin.email-accounts.edit', $account))->assertOk();
        $this->get(route('standalone.home'))->assertOk()
            ->assertSee('["https:\/\/www.mailsoar.com"]', false);
    }
}
