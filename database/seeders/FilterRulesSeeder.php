<?php

namespace Database\Seeders;

use App\Models\FilterRule;
use Illuminate\Database\Seeder;

/**
 * Règles de filtrage des adresses de test (domaines jetables, IP, MX), telles qu'en production le 2026-12-04 (T-051). N'écrase jamais une ligne existante.
 */
class FilterRulesSeeder extends Seeder
{
    use SeedsFromJson;

    public function run(): void
    {
        $this->seedFromJson(FilterRule::class, 'filter_rules.json', ['type', 'value']);
    }
}
