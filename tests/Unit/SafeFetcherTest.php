<?php

namespace Tests\Unit;

use App\Services\DomainAuthentication\SafeFetcher;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Récupération des URL BIMI lues dans un DNS contrôlé par le testeur (T-011).
 */
class SafeFetcherTest extends TestCase
{
    private function fetcher(array $ips): SafeFetcher
    {
        return new SafeFetcher(fn (string $host) => $ips);
    }

    public static function forbiddenUrls(): array
    {
        return [
            'http' => ['http://bimi.example.org/logo.svg', ['93.184.216.34']],
            'loopback' => ['https://bimi.example.org/logo.svg', ['127.0.0.1']],
            'private' => ['https://bimi.example.org/logo.svg', ['10.0.0.5']],
            'metadata' => ['https://bimi.example.org/logo.svg', ['169.254.169.254']],
            'ipv6 loopback' => ['https://bimi.example.org/logo.svg', ['::1']],
            'one private among public' => ['https://bimi.example.org/logo.svg', ['93.184.216.34', '192.168.1.1']],
            'unresolvable' => ['https://bimi.example.org/logo.svg', []],
            'literal ip' => ['https://127.0.0.1/logo.svg', ['127.0.0.1']],
            'other port' => ['https://bimi.example.org:8443/logo.svg', ['93.184.216.34']],
            'credentials' => ['https://user:pass@bimi.example.org/logo.svg', ['93.184.216.34']],
            'carrier-grade nat' => ['https://bimi.example.org/logo.svg', ['100.64.1.1']],
            'benchmark range' => ['https://bimi.example.org/logo.svg', ['198.18.0.1']],
            'ipv6 documentation' => ['https://bimi.example.org/logo.svg', ['2001:db8::1']],
            'nat64' => ['https://bimi.example.org/logo.svg', ['64:ff9b::a00:1']],
        ];
    }

    /** @dataProvider forbiddenUrls */
    public function test_forbidden_targets_are_never_requested(string $url, array $ips): void
    {
        Http::fake();

        $this->assertNull($this->fetcher($ips)->fetch($url, 1000));

        Http::assertNothingSent();
    }

    public function test_a_public_https_url_is_fetched_and_capped(): void
    {
        Http::fake(['https://bimi.example.org/*' => Http::response(str_repeat('a', 5000), 200, ['Content-Type' => 'image/svg+xml'])]);

        $body = $this->fetcher(['93.184.216.34'])->fetch('https://bimi.example.org/logo.svg', 1000, $type);

        $this->assertSame(1000, strlen($body));
        $this->assertSame('image/svg+xml', $type);
    }

    public function test_a_redirect_is_not_followed(): void
    {
        Http::fake(['https://bimi.example.org/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/'])]);

        $this->assertNull($this->fetcher(['93.184.216.34'])->fetch('https://bimi.example.org/logo.svg', 1000));
        Http::assertSentCount(1);
    }
}
