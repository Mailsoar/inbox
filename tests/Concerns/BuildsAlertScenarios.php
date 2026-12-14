<?php

namespace Tests\Concerns;

use App\Models\EmailAccount;
use App\Models\Test;
use Illuminate\Support\Facades\DB;

/**
 * Un test en fin de relevé, avec ses boîtes et ses placements : partagé par les tests de l'alerte spam
 * (PlacementRuleTest, SpamAlertHubSpotTest, T-067).
 */
trait BuildsAlertScenarios
{
    /** @param array<int, string|null> $placements une entrée par boîte, null = rien reçu, unreachable = relevé en échec */
    protected function scenario(array $placements, string $uid = 'MS-PLC001', ?string $sendingDomain = 'brand.example', string $email = 'alice@gmail.com'): Test
    {
        $test = Test::create([
            'unique_id' => $uid, 'visitor_email' => $email, 'visitor_ip' => '203.0.113.1',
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
}
