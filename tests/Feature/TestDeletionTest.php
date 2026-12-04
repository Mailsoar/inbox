<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\Test;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Supprimer un test supprime ses emails reçus (T-031).
 */
class TestDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_a_test_deletes_its_results(): void
    {
        $test = Test::create([
            'unique_id' => 'MS-DEL001', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now(), 'expires_at' => now()->addDays(7),
        ]);
        $account = EmailAccount::create(['email' => 'box@example.com', 'provider' => 'imap', 'is_active' => true]);
        DB::table('test_results')->insert([
            'test_id' => $test->id, 'email_account_id' => $account->id, 'placement' => 'inbox',
            'subject' => 'Secret subject', 'from_email' => 'sender@example.org',
            'folder_name' => 'INBOX', 'size_bytes' => 100, 'raw_headers' => 'X: y', 'email_date' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $test->delete();

        $this->assertSame(0, DB::table('test_results')->count());
    }
}
