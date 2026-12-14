<?php

namespace Tests\Feature;

use App\Helpers\EmailHelper;
use App\Http\Controllers\Admin\FilterRuleController;
use App\Models\EmailProvider;
use App\Models\FilterRule;
use App\Services\MxDetectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Règles de filtrage : frontière de point, jokers, CIDR, règles allow (T-039).
 */
class FilterRuleMatchingTest extends TestCase
{
    use RefreshDatabase;

    private function rule(string $type, string $value, string $action = 'block'): void
    {
        FilterRule::create(['type' => $type, 'value' => $value, 'action' => $action, 'is_active' => true]);
    }

    public function test_a_domain_rule_does_not_block_another_domain_ending_the_same_way(): void
    {
        $this->rule('domain', 'mail.com');

        $this->assertTrue(FilterRule::isDomainBlocked('mail.com'));
        $this->assertTrue(FilterRule::isDomainBlocked('eu.mail.com'));
        $this->assertFalse(FilterRule::isDomainBlocked('gmail.com'));
        $this->assertFalse(FilterRule::isDomainBlocked('hotmail.com'));
    }

    public function test_a_wildcard_rule_blocks_subdomains_and_case_is_ignored(): void
    {
        $this->rule('domain', '*.yopmail.com');

        $this->assertTrue(FilterRule::isDomainBlocked('YOPmail.com'));
        $this->assertTrue(FilterRule::isDomainBlocked('a.b.yopmail.com'));
    }

    public function test_an_allow_rule_wins_over_a_block_rule(): void
    {
        $this->rule('domain', 'mailsoar.com');
        $this->rule('domain', 'test.mailsoar.com', 'allow');

        $this->assertTrue(FilterRule::isDomainBlocked('mailsoar.com'));
        $this->assertFalse(FilterRule::isDomainBlocked('test.mailsoar.com'));
    }

    public function test_cidr_and_wildcard_ip_rules_are_applied(): void
    {
        $this->rule('ip', '203.0.113.0/24');
        $this->rule('ip', '10.*.*.*');
        $this->rule('ip', '203.0.113.9', 'allow');

        $this->assertTrue(FilterRule::isIpBlocked('203.0.113.7'));
        $this->assertTrue(FilterRule::isIpBlocked('10.1.2.3'));
        $this->assertFalse(FilterRule::isIpBlocked('203.0.113.9'));
        $this->assertFalse(FilterRule::isIpBlocked('198.51.100.1'));
    }

    public function test_saving_a_rule_does_not_flush_the_whole_cache(): void
    {
        Cache::put('unrelated', 'kept');

        $this->rule('domain', 'example.org');

        $this->assertSame('kept', Cache::get('unrelated'));
        $this->assertTrue(FilterRule::isDomainBlocked('example.org'));
    }

    public function test_a_quoted_local_part_does_not_hide_a_blocked_domain(): void
    {
        $this->rule('domain', 'yopmail.com');

        $this->assertTrue(EmailHelper::isBlocked('"a@gmail.com"@yopmail.com'));
    }

    public function test_an_exact_ipv6_rule_matches_any_spelling_of_the_address(): void
    {
        $this->rule('ip', '2001:db8:0:0:0:0:0:1');

        $this->assertTrue(FilterRule::isIpBlocked('2001:db8::1'));
    }

    public function test_a_wildcard_ip_rule_with_an_impossible_octet_is_refused(): void
    {
        $valid = new \ReflectionMethod(FilterRuleController::class, 'validIpRule');

        $this->assertTrue($valid->invoke(null, '10.*.*.*'));
        $this->assertFalse($valid->invoke(null, '999.*.*.*'));
    }

    public function test_the_provider_check_reads_the_domain_after_the_last_at(): void
    {
        // Le validateur du formulaire lisait le domaine après le PREMIER @ : un fournisseur bloqué
        // passait derrière une partie locale entre guillemets (revue de 9db698a)
        EmailProvider::create(['name' => 'tempmail', 'display_name' => 'TempMail', 'provider_type' => 'temporary',
            'is_valid' => true, 'detection_priority' => 100, 'domains' => ['tempmail.example']]);

        $this->assertFalse((new MxDetectionService)->analyzeEmail('"a@b"@TempMail.example')['valid']);
    }

    public function test_the_admin_tester_reads_the_domain_after_the_last_at(): void
    {
        $this->rule('domain', 'yopmail.com');

        $result = app(FilterRuleController::class)->test(Request::create('/', 'POST', [
            'test_value' => '"a@b"@YopMail.com', 'test_type' => 'email',
        ]))->getData(true);

        $this->assertTrue($result['domain_blocked']);
        $this->assertTrue($result['blocked']);
    }

    public function test_an_mx_rule_blocks_a_domain_hosted_by_that_mail_server(): void
    {
        // Jetable hébergé sous un domaine neuf : le domaine passe, son MX le trahit (T-064)
        $this->rule(FilterRule::TYPE_MX, 'mail.guerrillamail.com');
        FilterRule::$mxResolver = fn (string $domain) => $domain === 'fresh-throwaway.example'
            ? ['MAIL.GuerrillaMail.com.'] : ['mx.legit.example'];

        $this->assertTrue(EmailHelper::isBlocked('a@fresh-throwaway.example'));
        $this->assertFalse(EmailHelper::isBlocked('a@legit.example'));
    }

    public function test_an_mx_allow_rule_overrides_the_block(): void
    {
        $this->rule(FilterRule::TYPE_MX, 'guerrillamail.com');
        $this->rule(FilterRule::TYPE_MX, 'mail.guerrillamail.com', 'allow');
        FilterRule::$mxResolver = fn () => ['mail.guerrillamail.com'];

        $this->assertFalse(EmailHelper::isBlocked('a@fresh-throwaway.example'));
    }

    public function test_the_admin_tester_reports_an_mx_block_like_the_public_form(): void
    {
        // L'outil disait « Email autorisé » pour une adresse que le formulaire public refuse (revue r19)
        $this->rule(FilterRule::TYPE_MX, 'mail.guerrillamail.com');
        FilterRule::$mxResolver = fn () => ['mail.guerrillamail.com'];

        $result = app(FilterRuleController::class)->test(Request::create('/', 'POST', [
            'test_value' => 'a@fresh-throwaway.example', 'test_type' => 'email',
        ]))->getData(true);

        $this->assertFalse($result['domain_blocked']);
        $this->assertTrue($result['mx_blocked']);
        $this->assertTrue($result['blocked']);
    }

    public function test_mx_hosts_are_resolved_once_per_domain(): void
    {
        // Même cache que la validation des adresses : une résolution par domaine et par heure (revue r19)
        Cache::put('mx_records:cached.example', [['host' => 'mx.cached.example', 'priority' => 10]], 3600);

        $this->assertSame(['mx.cached.example'], MxDetectionService::hosts('Cached.Example'));
    }
}
