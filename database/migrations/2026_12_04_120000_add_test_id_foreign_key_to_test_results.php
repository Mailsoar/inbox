<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * test_results n'avait pas de clé étrangère vers tests : supprimer un test laissait ses emails
 * reçus (raw_email, en-têtes, sujet, expéditeur) en base pour toujours (T-031).
 * Les résultats déjà orphelins sont supprimés, puis la clé est posée en cascade.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DELETE FROM test_results r WHERE NOT EXISTS (SELECT 1 FROM tests t WHERE t.id = r.test_id)');

        Schema::table('test_results', function ($table) {
            $table->foreign('test_id')->references('id')->on('tests')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        // Les résultats orphelins supprimés ne reviennent pas : seule la clé est retirée.
        Schema::table('test_results', function ($table) {
            $table->dropForeign(['test_id']);
        });
    }
};
