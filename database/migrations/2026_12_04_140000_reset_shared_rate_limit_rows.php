<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Avant 433f0e9, quota de création et limite d'envoi des codes écrivaient les mêmes lignes
 * (types email/ip). Le quota a désormais ses types (test_email/test_ip) : les anciennes lignes
 * mêlées compteraient des tests comme des demandes de code. Elles sont remises à zéro une fois ;
 * au pire, une adresse retrouve ses 3 demandes de code du jour (revue de f9c3644).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('verification_rate_limits')->whereIn('type', ['email', 'ip'])->delete();
    }

    public function down(): void
    {
        // Compteurs éphémères : rien à restaurer
    }
};
