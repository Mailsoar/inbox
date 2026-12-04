<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * IP du client (T-022) et journalisation des secrets (T-023).
 */
class RequestSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_x_forwarded_for_from_the_client_is_ignored(): void
    {
        // nginx a déjà mis la vraie IP du visiteur dans REMOTE_ADDR (CF-Connecting-IP) :
        // un X-Forwarded-For envoyé par le visiteur ne doit pas la remplacer.
        Route::get('/_probe/ip', fn () => request()->ip());

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withHeader('X-Forwarded-For', '6.6.6.6, 203.0.113.9')
            ->get('/_probe/ip')
            ->assertSeeText('203.0.113.9');
    }

    public function test_imap_password_is_never_logged_when_creating_an_account(): void
    {
        $secret = 'S3cret-Imap-Pass!';
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message.' '.json_encode($message->context);
        });

        $admin = AdminUser::create([
            'name' => 'Admin', 'email' => 'admin@example.com', 'role' => 'admin', 'is_active' => true,
        ]);

        // Échec de validation (pas d'hôte IMAP) : chemin qui journalisait la requête en ERROR.
        $this->actingAs($admin, 'admin')->post(route('admin.email-accounts.store'), [
            'email' => 'box@example.com',
            'provider' => 'imap',
            'password' => $secret,
        ]);

        $this->assertNotEmpty($logged);
        foreach ($logged as $line) {
            $this->assertStringNotContainsString($secret, $line);
        }
    }
}
