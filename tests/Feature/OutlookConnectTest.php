<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Services\EmailServices\ImapConnections;
use App\Services\EmailServices\OutlookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sans faux client injecté, OutlookService va jusqu'à sa propre connexion au lieu de lever une
 * TypeError sur sa propriété $client (bug trouvé en reliant les boîtes de production au dev).
 */
class OutlookConnectTest extends TestCase
{
    use RefreshDatabase;

    public function test_without_an_injected_client_outlook_reaches_its_own_connection_logic(): void
    {
        // Aucun faux client : le service doit construire sa connexion, qui échoue ici faute d'identifiants
        ImapConnections::resolveUsing(fn () => null);
        $account = EmailAccount::create(['email' => 'box@outlook.example', 'provider' => 'outlook', 'auth_type' => 'oauth', 'is_active' => true]);

        $result = (new OutlookService($account))->testConnection();

        $this->assertFalse($result['success']);
        $this->assertStringContainsString("Aucune méthode d'authentification", $result['message']);
    }
}
