<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Index pour les recherches d'adresse insensibles à la casse (scope whereEmailIs, LOWER(col) = ?)
 * et pour les listes et statistiques filtrées sur tests.created_at (T-049). Ajout seul : aucune
 * donnée touchée.
 */
return new class extends Migration
{
    private const INDEXES = [
        'tests_visitor_email_lower_index' => 'tests (LOWER(visitor_email))',
        'trusted_devices_email_lower_index' => 'trusted_devices (LOWER(email))',
        'email_verifications_email_lower_index' => 'email_verifications (LOWER(email))',
        'user_preferences_email_lower_index' => 'user_preferences (LOWER(email))',
        'tests_created_at_index' => 'tests (created_at)',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $definition) {
            DB::statement("CREATE INDEX IF NOT EXISTS {$name} ON {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("DROP INDEX IF EXISTS {$name}");
        }
    }
};
