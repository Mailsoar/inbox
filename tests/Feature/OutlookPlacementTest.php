<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\EmailFolderMapping;
use App\Models\EmailProvider;
use App\Services\EmailServices\OutlookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * OutlookService classe les dossiers lus hors relevé avec la règle du relevé (placementOfFolder,
 * 61456ed) : table de mappings d'abord, puis nom de dossier indésirable connu (revue r14).
 */
class OutlookPlacementTest extends TestCase
{
    use RefreshDatabase;

    public function test_outlook_folders_are_placed_by_mapping_then_by_junk_name(): void
    {
        $provider = EmailProvider::create(['name' => 'outlook', 'display_name' => 'Outlook', 'type' => 'b2c', 'is_valid' => true]);
        $account = EmailAccount::create(['email' => 'box@outlook.example', 'provider' => 'outlook', 'is_active' => true]);
        foreach (['Boîte de réception' => 'inbox', 'Courrier indésirable' => 'spam'] as $folder => $type) {
            EmailFolderMapping::create(['email_account_id' => $account->id, 'email_provider_id' => $provider->id,
                'folder_name' => $folder, 'folder_type' => $type]);
        }
        $service = new OutlookService($account->fresh());
        $place = fn (string $folder) => (fn () => $this->placementOfFolder($folder))->call($service);

        $this->assertSame('inbox', $place('Boîte de réception'));
        $this->assertSame('spam', $place('Courrier indésirable'));
        $this->assertSame('spam', $place('Junk Email'));
        $this->assertSame('inbox', $place('Archive'));
    }
}
