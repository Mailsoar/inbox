<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Ne fait rien (T-052) : la migration créait une table nommée « false », sans usage. Déjà
        // jouée partout ; le schéma de base (pgsql-schema.sql) ne contient pas cette table.
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Rien à défaire
    }
};
