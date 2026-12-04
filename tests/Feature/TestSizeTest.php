<?php

namespace Tests\Feature;

use App\Exceptions\NoAccountsAvailableException;
use App\Models\EmailAccount;
use App\Models\Test;
use App\Services\TestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Taille du test lue dans la configuration, et jamais de test sans boîte (T-036).
 */
class TestSizeTest extends TestCase
{
    use RefreshDatabase;

    private function boxes(int $count, string $type): void
    {
        foreach (range(1, $count) as $i) {
            EmailAccount::create([
                'email' => "{$type}{$i}@example.com", 'provider' => 'gmail', 'account_type' => $type, 'is_active' => true,
            ]);
        }
    }

    private function create(string $audience, ?int $size = null): Test
    {
        return app(TestService::class)->createTest(array_filter([
            'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'audience_type' => $audience, 'test_size' => $size,
        ], fn ($v) => $v !== null));
    }

    public function test_the_requested_size_is_used_instead_of_ten(): void
    {
        $this->boxes(15, 'b2c');

        $this->assertSame(12, $this->create('b2c', 12)->expected_emails);
    }

    public function test_the_configured_size_applies_by_default(): void
    {
        $this->boxes(15, 'b2c');
        config(['mailsoar.default_test_size' => 14]);

        $this->assertSame(14, $this->create('b2c')->expected_emails);
    }

    public function test_no_test_is_created_without_a_box_for_the_audience(): void
    {
        $this->boxes(3, 'b2c');

        try {
            $this->create('b2b');
            $this->fail('Un test sans boîte ne doit pas être créé');
        } catch (NoAccountsAvailableException) {
        }

        $this->assertSame(0, Test::count());
    }
}
