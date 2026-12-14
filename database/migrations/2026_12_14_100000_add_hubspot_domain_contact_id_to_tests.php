<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * tests.hubspot_domain_contact_id : la fiche HubSpot du domaine professionnel à laquelle l'alerte de ce
 * test a été rattachée, quand le testeur n'avait pas de fiche à lui (T-067). Distincte de
 * hubspot_contact_id, la fiche du testeur lui-même : gdpr:erase ne doit jamais présenter celle d'un
 * collègue comme une fiche à effacer.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tests', 'hubspot_domain_contact_id')) {
            Schema::table('tests', function (Blueprint $table) {
                $table->string('hubspot_domain_contact_id', 32)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tests', 'hubspot_domain_contact_id')) {
            Schema::table('tests', function (Blueprint $table) {
                $table->dropColumn('hubspot_domain_contact_id');
            });
        }
    }
};
