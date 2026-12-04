<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T-006 : le dump marquait la migration Sanctum comme exécutée sans créer sa table ; une requête
 * avec un jeton Bearer sur /api/* finissait en erreur SQL (500). Crée la table là où elle manque,
 * avec les colonnes de la migration Sanctum 3.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('personal_access_tokens')) {
            return;
        }

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // La table appartient à la migration Sanctum : ne pas la supprimer ici
    }
};
