<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\Test;
use App\Services\SendingDomainAnalyzer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\FakeDnsResolver;
use Tests\TestCase;

/**
 * Chaque protocole est lu sur le domaine qu'il authentifie (T-037) : un envoi par un ESP ne montre
 * pas le DMARC de l'ESP comme celui de l'expéditeur.
 */
class SendingDomainAnalyzerTest extends TestCase
{
    use RefreshDatabase;

    private function resultWithHeaders(string $headers, string $from = 'news@brand.example'): Test
    {
        $test = Test::create([
            'unique_id' => 'MS-DOM001', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7),
        ]);
        $account = EmailAccount::create(['email' => 'box@example.com', 'provider' => 'gmail', 'is_active' => true]);
        DB::table('test_results')->insert([
            'test_id' => $test->id, 'email_account_id' => $account->id, 'placement' => 'inbox',
            'subject' => 'Test', 'from_email' => $from, 'folder_name' => 'INBOX', 'size_bytes' => 1,
            'raw_headers' => $headers, 'email_date' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $test->fresh();
    }

    private const ESP_HEADERS = "Return-Path: <bounce+123@mail.esp.example>\r\n"
        ."DKIM-Signature: v=1; a=rsa-sha256; d=esp.example; s=s1;\r\n bh=abc; b=def\r\n"
        ."From: Brand News <news@brand.example>\r\n"
        ."Subject: Test MS-DOM001\r\n";

    public function test_dmarc_and_bimi_are_read_on_the_from_domain_and_spf_on_the_return_path(): void
    {
        $dns = new FakeDnsResolver([
            '_dmarc.brand.example' => ['v=DMARC1; p=reject'],
            '_dmarc.esp.example' => ['v=DMARC1; p=none'],
            'mail.esp.example' => ['v=spf1 include:_spf.esp.example -all'],
        ]);

        $analysis = (new SendingDomainAnalyzer($dns))->analyze($this->resultWithHeaders(self::ESP_HEADERS));

        $this->assertSame('brand.example', $analysis['domain']);
        $this->assertSame('mail.esp.example', $analysis['spf_domain']);
        $this->assertSame('reject', $analysis['dmarc']['policy']);
        $this->assertContains('_dmarc.brand.example', $dns->asked);
        $this->assertNotContains('_dmarc.esp.example', $dns->asked);
    }

    public function test_without_any_envelope_sender_spf_falls_back_to_the_from_domain(): void
    {
        $dns = new FakeDnsResolver;
        $headers = "From: news@brand.example\r\nDKIM-Signature: v=1; d=esp.example; s=s1; b=x\r\n";

        $analysis = (new SendingDomainAnalyzer($dns))->analyze($this->resultWithHeaders($headers));

        $this->assertSame('brand.example', $analysis['spf_domain']);
    }

    public function test_without_return_path_the_receiver_mailfrom_gives_the_spf_domain(): void
    {
        $headers = "Authentication-Results: mx.example; spf=pass smtp.mailfrom=bounce@mail.esp.example\r\n"
            ."From: news@brand.example\r\n";

        $analysis = (new SendingDomainAnalyzer(new FakeDnsResolver))->analyze($this->resultWithHeaders($headers));

        $this->assertSame('mail.esp.example', $analysis['spf_domain']);
        $this->assertFalse($analysis['spf_domain_guessed']);
    }

    public function test_a_failed_dkim_key_lookup_is_not_reported_as_a_missing_key(): void
    {
        $headers = "Return-Path: <b@brand.example>\r\nDKIM-Signature: v=1; a=rsa-sha256; d=brand.example; s=s1; b=x\r\nFrom: news@brand.example\r\n";

        $analysis = (new SendingDomainAnalyzer(new FakeDnsResolver([], failing: ['s1._domainkey.brand.example'])))
            ->analyze($this->resultWithHeaders($headers));

        $codes = array_column($analysis['dkim']['findings'], 'code');
        $this->assertNotContains('dkim_key_missing', $codes);
        $this->assertContains('dns_unavailable', $codes);
    }
}
