<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ProviderController;
use App\Models\EmailAccount;
use App\Models\EmailProvider;
use App\Services\EmailServices\ImapConnections;
use App\Services\OAuthTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Garde « aucune connexion réelle en test » sur les chemins qui y échappaient, et purge du cache
 * fichier (T-065).
 */
class NoRealConnectionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_admin_provider_check_goes_through_the_guard(): void
    {
        $provider = EmailProvider::create(['name' => 'probe', 'display_name' => 'Probe', 'type' => 'b2c', 'is_valid' => true,
            'detection_priority' => 1, 'imap_host' => 'imap.invalid', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'smtp_host' => 'smtp.invalid', 'smtp_port' => 465, 'smtp_encryption' => 'ssl']);

        $messages = (string) app(ProviderController::class)->test($provider)->getData(true)['message'];

        $this->assertStringContainsString('Connexion réelle interdite pendant les tests', $messages);
    }

    public function test_the_oauth_imap_check_goes_through_the_guard(): void
    {
        $account = EmailAccount::create(['email' => 'box@outlook.example', 'provider' => 'outlook', 'is_active' => true,
            'auth_type' => 'oauth', 'oauth_token' => encrypt('token')]);

        // Le faux client injecté est utilisé à la place d'une vraie session
        $fake = new class
        {
            public int $connects = 0;

            public function connect(): void
            {
                $this->connects++;
            }

            public function disconnect(): void {}
        };
        ImapConnections::resolveUsing(fn () => $fake);

        (new OAuthTokenService)->testImapConnection($account);

        $this->assertSame(1, $fake->connects);
    }

    public function test_expired_file_cache_entries_are_deleted(): void
    {
        $path = storage_path('framework/testing/cache-prune');
        File::deleteDirectory($path);
        config(['cache.default' => 'prune', 'cache.stores.prune' => ['driver' => 'file', 'path' => $path]]);
        Cache::put('old', 'x', 60);
        Cache::put('fresh', 'y', 3600);
        Cache::forever('kept', 'z');
        $this->travel(10)->minutes();
        // Écrits il y a plus d'une minute : un fichier tout juste réécrit (verrou repris) est laissé
        foreach (File::allFiles($path) as $file) {
            touch($file->getPathname(), time() - 600);
        }

        $this->artisan('cache:prune-files')->assertSuccessful();

        $this->assertCount(2, File::allFiles($path));
        $this->assertSame('y', Cache::get('fresh'));
        $this->assertSame('z', Cache::get('kept'));
        File::deleteDirectory($path);
    }
}
