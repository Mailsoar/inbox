<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\Test;
use App\Services\ComplianceScoreService;
use App\Services\DomainAuthentication\DmarcAnalyzer;
use App\Services\DomainAuthentication\SpfAnalyzer;
use App\Services\EmailAuthenticationParser;
use App\Services\SendingDomainAnalyzer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\FakeDnsResolver;
use Tests\TestCase;

/**
 * Le score ne déclare pas conforme une authentification qui ne l'est pas (T-038).
 */
class AuthenticationVerdictsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_subdomain_inherits_the_subdomain_policy_of_its_organization(): void
    {
        $dns = new FakeDnsResolver(['_dmarc.brand.example' => ['v=DMARC1; p=reject; sp=none; rua=mailto:d@brand.example']]);

        $dmarc = (new DmarcAnalyzer($dns))->analyze('news.brand.example');

        $this->assertSame('none', $dmarc['policy']);
        $this->assertSame('sp', $dmarc['policy_tag']);
        $this->assertFalse($dmarc['enforced']);
        $this->assertContains('dmarc_policy_none', array_column($dmarc['findings'], 'code'));
    }

    public function test_the_all_mechanism_is_a_whole_term(): void
    {
        $dns = new FakeDnsResolver(['brand.example' => ['v=spf1 include:spf-all.example ~all']]);

        $this->assertSame('soft fail (~all)', (new SpfAnalyzer($dns))->analyze('brand.example')['policy']);
    }

    public function test_a_pass_from_the_esp_signature_only_is_not_a_dkim_pass_for_the_sender(): void
    {
        $headers = "Authentication-Results: mx.example; dkim=pass header.d=esp.example; spf=pass; dmarc=fail\r\n";

        $this->assertSame('fail', EmailAuthenticationParser::verdicts($headers, 'brand.example')['dkim']);
        $this->assertSame('pass', EmailAuthenticationParser::verdicts($headers, 'mail.esp.example')['dkim']);
    }

    public function test_an_upstream_arc_pass_does_not_override_the_receiver_fail(): void
    {
        $headers = "Authentication-Results: mx.example; dkim=fail header.d=brand.example; dmarc=fail\r\n"
            ."ARC-Authentication-Results: i=1; relay.example; dkim=pass header.d=brand.example; dmarc=pass\r\n";

        $verdicts = EmailAuthenticationParser::verdicts($headers, 'brand.example');

        $this->assertSame('fail', $verdicts['dkim']);
        $this->assertSame('fail', $verdicts['dmarc']);
    }

    public function test_a_signature_without_verdict_is_not_a_pass(): void
    {
        $headers = "DKIM-Signature: v=1; d=brand.example; s=s1; b=x\r\nFrom: news@brand.example\r\n";

        $this->assertNotSame('pass', EmailAuthenticationParser::verdicts($headers, 'brand.example')['dkim']);
    }

    public function test_a_published_record_does_not_hide_a_failure_reported_by_every_box(): void
    {
        $test = Test::create([
            'unique_id' => 'MS-AUTH01', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7), 'status' => 'completed',
            'domain_analysis' => ['dkim' => ['record' => 'v=DKIM1; k=rsa; p=abc', 'findings' => []]],
        ]);
        foreach (['a@example.com', 'b@example.com'] as $email) {
            $account = EmailAccount::create(['email' => $email, 'provider' => 'gmail', 'is_active' => true]);
            DB::table('test_results')->insert([
                'test_id' => $test->id, 'email_account_id' => $account->id, 'placement' => 'inbox', 'dkim_result' => 'fail',
                'subject' => 'Test', 'from_email' => 'news@brand.example', 'folder_name' => 'INBOX', 'size_bytes' => 1,
                'raw_headers' => 'X: y', 'email_date' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $analysis = app(ComplianceScoreService::class)->analyze($test->fresh());

        $this->assertContains('dkim', array_column($analysis['recommendations'], 'key'));
    }

    public function test_a_dns_failure_is_not_reported_as_a_missing_record(): void
    {
        $test = Test::create([
            'unique_id' => 'MS-AUTH02', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7),
        ]);
        $account = EmailAccount::create(['email' => 'box@example.com', 'provider' => 'gmail', 'is_active' => true]);
        DB::table('test_results')->insert([
            'test_id' => $test->id, 'email_account_id' => $account->id, 'placement' => 'inbox',
            'subject' => 'Test', 'from_email' => 'news@brand.example', 'folder_name' => 'INBOX', 'size_bytes' => 1,
            'raw_headers' => "From: news@brand.example\r\n", 'email_date' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $dns = new FakeDnsResolver(['_dmarc.brand.example' => ['v=DMARC1; p=reject']], failing: ['brand.example']);

        $analysis = (new SendingDomainAnalyzer($dns))->analyze($test->fresh());

        $codes = array_column($analysis['spf']['findings'], 'code');
        $this->assertContains('dns_unavailable', $codes);
        $this->assertNotContains('spf_missing', $codes);
    }

    public function test_verdicts_quoted_in_a_comment_are_not_the_receiver_ones(): void
    {
        $headers = "Authentication-Results: mx.google.com; arc=pass (i=1 spf=pass dmarc=pass); spf=fail smtp.mailfrom=x@brand.example; dmarc=fail header.from=brand.example\r\n";

        $verdicts = EmailAuthenticationParser::verdicts($headers, 'brand.example');

        $this->assertSame('fail', $verdicts['spf']);
        $this->assertSame('fail', $verdicts['dmarc']);
    }

    public function test_a_failed_subdomain_lookup_does_not_borrow_the_parent_policy(): void
    {
        $dns = new FakeDnsResolver(['_dmarc.brand.example' => ['v=DMARC1; p=reject']], failing: ['_dmarc.news.brand.example']);

        $dmarc = (new DmarcAnalyzer($dns))->analyze('news.brand.example');

        $this->assertNull($dmarc['policy']);
    }
}
