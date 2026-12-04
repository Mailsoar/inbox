<?php

namespace Tests\Unit;

use App\Services\DomainAuthentication\BimiAnalyzer;
use App\Services\DomainAuthentication\DnsResolver;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * BimiAnalyzer ne doit jamais aller chercher une URL BIMI qui vise le réseau interne (T-011).
 */
class BimiAnalyzerFetchTest extends TestCase
{
    public function test_a_logo_url_on_an_internal_address_is_not_requested(): void
    {
        Http::fake();
        $dns = Mockery::mock(DnsResolver::class);
        $dns->shouldReceive('txtStartingWith')
            ->andReturn(['v=BIMI1; l=https://127.0.0.1/logo.svg; a=https://169.254.169.254/latest/meta-data']);

        (new BimiAnalyzer($dns))->analyze('example.org', null, ['enforced' => true]);

        Http::assertNothingSent();
    }
}
