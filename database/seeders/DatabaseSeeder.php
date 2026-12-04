<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Données de référence (fournisseurs, anti-spam, règles), sans écraser l'existant (T-051).
     * Les boîtes de test (EmailAccountSeeder) ne sont pas semées : elles se connectent dans l'admin.
     */
    public function run(): void
    {
        $this->call([
            AntispamSystemSeeder::class,
            EmailProviderSeeder::class,
            FilterRulesSeeder::class,
        ]);
    }
}
