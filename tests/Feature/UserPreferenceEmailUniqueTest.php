<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Une ligne de préférences par adresse, quelle que soit la casse (T-049).
 */
class UserPreferenceEmailUniqueTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_spellings_of_one_address_cannot_both_have_preferences(): void
    {
        DB::table('user_preferences')->insert(['email' => 'alice@example.com', 'created_at' => now(), 'updated_at' => now()]);

        $this->expectException(QueryException::class);
        DB::table('user_preferences')->insert(['email' => 'Alice@Example.com', 'created_at' => now(), 'updated_at' => now()]);
    }
}
