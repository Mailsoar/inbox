<?php

namespace Database\Seeders;

use App\Models\EmailProvider;
use Illuminate\Database\Seeder;

/**
 * Fournisseurs de messagerie (détection, IMAP, cadence de relevé), telles qu'en production le 2026-12-04 (T-051). N'écrase jamais une ligne existante.
 */
class EmailProviderSeeder extends Seeder
{
    use SeedsFromJson;

    public function run(): void
    {
        $this->seedFromJson(EmailProvider::class, 'email_providers.json', ['name']);
    }
}
