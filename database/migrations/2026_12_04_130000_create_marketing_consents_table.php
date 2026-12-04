<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Preuve du consentement marketing, hors des tests (purgés après 7 jours) : une ligne par adresse,
 * avec le texte accepté, sa langue, la date, l'IP, et la date de retrait (T-013).
 * Les consentements encore portés par des tests sont repris.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_consents', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->text('consent_text');
            $table->string('language', 2);
            $table->string('source', 100);
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('consented_at');
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
        });

        // Reprise : le premier consentement de chaque adresse encore présent dans tests
        DB::statement(<<<'SQL'
            INSERT INTO marketing_consents (email, consent_text, language, source, ip_address, consented_at, created_at, updated_at)
            SELECT DISTINCT ON (LOWER(visitor_email))
                   LOWER(visitor_email), '(repris des tests, texte non conservé)', COALESCE(language, 'fr'),
                   'MailSoar Inbox Tester', visitor_ip, COALESCE(marketing_consent_at, created_at), NOW(), NOW()
            FROM tests
            WHERE marketing_consent = true
            ORDER BY LOWER(visitor_email), COALESCE(marketing_consent_at, created_at)
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_consents');
    }
};
