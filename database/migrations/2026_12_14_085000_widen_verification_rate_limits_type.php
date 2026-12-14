<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * verification_rate_limits.type passe de varchar(10) à varchar(20) : le quota par domaine (T-067)
 * écrit le type `test_domain` (11 caractères), refusé par l'ancienne largeur ; record() n'aurait fait
 * que journaliser l'échec, et le quota de domaine n'aurait jamais rien compté. Élargir un varchar ne
 * réécrit pas la table sous PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE verification_rate_limits ALTER COLUMN type TYPE varchar(20)');
    }

    /**
     * Les compteurs dont le type ne tient plus dans 10 caractères (ceux du quota par domaine, du jour
     * seulement) sont supprimés : le code qui les lit part avec cette migration.
     */
    public function down(): void
    {
        DB::table('verification_rate_limits')->whereRaw('length(type) > 10')->delete();
        DB::statement('ALTER TABLE verification_rate_limits ALTER COLUMN type TYPE varchar(10)');
    }
};
