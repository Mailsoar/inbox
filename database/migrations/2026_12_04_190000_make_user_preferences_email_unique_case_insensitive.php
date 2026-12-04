<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Une adresse, une ligne de préférences, quelle que soit la casse (T-049) : l'index unique sur
 * `email` brut laissait passer Alice@ et alice@. Production vérifiée le 2026-12-04 (lecture seule) :
 * aucun doublon en minuscules, aucune adresse en casse mixte. S'il en existait, la création de
 * l'index échouerait et la migration serait annulée en entier (transaction PostgreSQL), sans perte.
 * L'index unique remplace aussi l'index simple LOWER(email) de 2026_12_04_180000.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE UNIQUE INDEX user_preferences_email_lower_unique ON user_preferences (LOWER(email))');
        DB::statement('DROP INDEX IF EXISTS user_preferences_email_lower_index');
        DB::statement('DROP INDEX IF EXISTS user_preferences_user_preferences_email_unique');
    }

    public function down(): void
    {
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS user_preferences_user_preferences_email_unique ON user_preferences (email)');
        DB::statement('CREATE INDEX IF NOT EXISTS user_preferences_email_lower_index ON user_preferences (LOWER(email))');
        DB::statement('DROP INDEX IF EXISTS user_preferences_email_lower_unique');
    }
};
