<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * L'onglet Social de Gmail était refusé par la contrainte : l'insertion échouait et la boîte
 * paraissait « non reçue » (T-041).
 */
return new class extends Migration
{
    private const WITH_SOCIAL = "('inbox', 'spam', 'promotions', 'social', 'updates', 'forums', 'other')";

    private const WITHOUT_SOCIAL = "('inbox', 'spam', 'promotions', 'updates', 'forums', 'other')";

    public function up(): void
    {
        $this->replaceCheck(self::WITH_SOCIAL);
    }

    public function down(): void
    {
        // Les résultats « social » enregistrés depuis empêcheraient la contrainte d'origine
        if (DB::table('test_results')->where('placement', 'social')->exists()) {
            throw new RuntimeException('Migration irréversible : des résultats ont le placement social.');
        }

        $this->replaceCheck(self::WITHOUT_SOCIAL);
    }

    private function replaceCheck(string $values): void
    {
        DB::statement('ALTER TABLE test_results DROP CONSTRAINT IF EXISTS test_results_placement_check');
        DB::statement("ALTER TABLE test_results ADD CONSTRAINT test_results_placement_check CHECK (placement IN {$values})");
    }
};
