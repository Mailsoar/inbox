<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const GMX_INSTRUCTIONS = "L'accès IMAP est désactivé par défaut chez GMX. Dans le webmail GMX, ouvrez Paramètres → POP3 & IMAP et cochez « Autoriser l'accès via POP3 et IMAP », puis enregistrez. Si la validation en deux étapes est activée, utilisez un mot de passe d'application.";

    private const WEBDE_INSTRUCTIONS = "L'accès IMAP est désactivé par défaut chez Web.de. Dans le webmail, ouvrez Einstellungen → POP3/IMAP Abruf et cochez « POP3 und IMAP Zugriff erlauben ». Si la validation en deux étapes est activée, utilisez un mot de passe d'application.";

    private const PROTON_INSTRUCTIONS = "Proton Mail chiffre vos e-mails et ne propose pas d'accès IMAP direct. La connexion passe obligatoirement par Proton Mail Bridge (offre Proton payante), qui doit tourner sur une machine joignable par notre serveur. Renseignez l'adresse et le port du Bridge ainsi que le mot de passe affiché par le Bridge (et non votre mot de passe Proton).";

    public function up(): void
    {
        DB::table('email_providers')->where('name', 'gmx')->update([
            'domains' => json_encode(['gmx.com', 'gmx.de', 'gmx.net', 'gmx.fr', 'gmx.at', 'gmx.ch', 'gmx.us', 'gmx.co.uk', 'gmx.es', 'gmx.it']),
            'imap_encryption' => 'ssl',
            'instructions' => self::GMX_INSTRUCTIONS,
            'updated_at' => now(),
        ]);

        DB::table('email_providers')->where('name', 'webde')->update([
            'instructions' => self::WEBDE_INSTRUCTIONS,
            'updated_at' => now(),
        ]);

        if (! DB::table('email_providers')->where('name', 'proton')->exists()) {
            DB::table('email_providers')->insert([
                'name' => 'proton',
                'display_name' => 'Proton Mail (via Proton Bridge)',
                'description' => 'Proton Mail — accès IMAP uniquement via Proton Mail Bridge',
                'provider_type' => 'b2c',
                'country' => 'ch',
                'is_valid' => true,
                'is_active' => true,
                'detection_priority' => 100,
                'imap_host' => '127.0.0.1',
                'imap_port' => 1143,
                'imap_encryption' => 'tls',
                'validate_cert' => false,
                'supports_oauth' => false,
                'supports_idle' => false,
                'domains' => json_encode(['proton.me', 'protonmail.com', 'protonmail.ch', 'pm.me']),
                'requires_app_password' => true,
                'instructions' => self::PROTON_INSTRUCTIONS,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Irréversible (T-052) : les anciennes instructions et le chiffrement de gmx et webde ne sont pas connus ; supprimer proton à la main si besoin
        throw new RuntimeException('Migration irréversible : les anciennes instructions et le chiffrement de gmx et webde ne sont pas connus ; supprimer proton à la main si besoin');
    }
};
