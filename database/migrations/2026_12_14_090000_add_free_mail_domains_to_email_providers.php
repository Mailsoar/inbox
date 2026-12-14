<?php

use App\Models\EmailProvider;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Domaines de webmails ajoutés à la ligne de leur fournisseur (T-067) : une adresse hotmail.fr ou
 * yahoo.co.uk n'était reconnue comme webmail par aucune ligne, et aurait partagé avec tous ses
 * utilisateurs le quota quotidien par domaine. Les lignes absentes sont ignorées ; aucune n'est
 * créée. Les webmails sans ligne vont dans config('mailsoar.free_email_domains'), comme yahoo.co.jp :
 * Yahoo! JAPAN est un autre opérateur (MX mail.yahoo.co.jp), pas la ligne yahoo.
 */
return new class extends Migration
{
    private const DOMAINS = [
        'outlook' => ['hotmail.fr', 'hotmail.co.uk', 'hotmail.de', 'hotmail.it', 'hotmail.es', 'hotmail.be',
            'outlook.fr', 'outlook.de', 'outlook.es', 'outlook.it', 'outlook.be', 'live.fr', 'live.co.uk',
            'live.de', 'live.it', 'live.nl', 'live.be', 'live.ca', 'windowslive.com', 'hotmail.ca',
            'hotmail.com.br', 'outlook.com.br', 'live.com.au'],
        'yahoo' => ['yahoo.co.uk', 'yahoo.de', 'yahoo.es', 'yahoo.it', 'yahoo.ca', 'yahoo.com.au',
            'yahoo.co.in', 'yahoo.be', 'yahoo.com.br'],
        'orange' => ['voila.fr'],
        'free' => ['aliceadsl.fr'],
        'sfr' => ['club-internet.fr', 'numericable.fr'],
        'zoho' => ['zohomail.com', 'zohomail.eu'],
    ];

    public function up(): void
    {
        $this->change(fn (array $current, array $added) => array_values(array_unique(array_merge($current, $added))));
    }

    /** Retire les domaines ajoutés ici, y compris s'ils avaient été saisis à la main entre-temps. */
    public function down(): void
    {
        $this->change(fn (array $current, array $added) => array_values(array_diff($current, $added)));
    }

    private function change(callable $merge): void
    {
        foreach (self::DOMAINS as $name => $added) {
            $row = DB::table('email_providers')->where('name', $name)->first(['id', 'domains']);
            if (! $row) {
                continue;
            }
            $current = json_decode((string) $row->domains, true) ?: [];
            DB::table('email_providers')->where('id', $row->id)
                ->update(['domains' => json_encode($merge($current, $added)), 'updated_at' => now()]);
        }

        // Écriture de masse, sans événement de modèle : les caches de détection et des webmails
        // (EmailHelper::detectProviderFromEmail, webmailDomains) doivent changer de version
        EmailProvider::bumpCacheVersion();
    }
};
