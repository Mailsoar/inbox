<?php

namespace Database\Seeders;

use App\Models\AntispamSystem;
use Illuminate\Database\Seeder;

/**
 * Systèmes anti-spam reconnus dans les en-têtes et les MX, telles qu'en production le 2026-12-04 (T-051). N'écrase jamais une ligne existante.
 */
class AntispamSystemSeeder extends Seeder
{
    use SeedsFromJson;

    public function run(): void
    {
        $this->seedFromJson(AntispamSystem::class, 'antispam_systems.json', ['name']);
    }
}
