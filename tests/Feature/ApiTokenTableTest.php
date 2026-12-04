<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * La table Sanctum existe : un jeton inconnu donne 401, pas une erreur SQL (T-006).
 */
class ApiTokenTableTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unknown_bearer_token_is_refused_not_a_server_error(): void
    {
        $this->withToken('1|unknown-token')->getJson('/api/user')->assertUnauthorized();
    }
}
