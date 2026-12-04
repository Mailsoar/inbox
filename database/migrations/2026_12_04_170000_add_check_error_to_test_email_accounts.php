<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dernière erreur de relevé d'une boîte pour un test : une boîte injoignable n'est pas une
 * boîte qui n'a rien reçu (T-044).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('test_email_accounts', function (Blueprint $table) {
            $table->string('check_error', 255)->nullable()->after('last_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('test_email_accounts', function (Blueprint $table) {
            $table->dropColumn('check_error');
        });
    }
};
