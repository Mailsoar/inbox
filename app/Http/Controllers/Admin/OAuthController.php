<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EmailAccount;
use App\Services\FolderRoleDetector;
use App\Services\OAuthTokenService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

class OAuthController extends Controller
{
    /**
     * Redirect to Gmail OAuth
     */
    public function redirectToGmail(Request $request)
    {
        // Si un account_id est fourni, on réauthentifie un compte existant ; sinon c'est un ajout
        session()->forget('oauth_reauth_account_id');
        if ($request->has('account_id')) {
            $account = EmailAccount::findOrFail($request->account_id);
            session(['oauth_reauth_account_id' => $account->id]);

            Log::info('Starting OAuth re-authentication for Gmail', [
                'account_id' => $account->id,
                'email' => $account->email,
            ]);
        }

        // Générer un state unique pour éviter les attaques CSRF
        $state = Str::random(40);
        session(['oauth_state' => $state, 'oauth_provider' => 'gmail']);

        return Socialite::driver('gmail')
            ->with([
                'access_type' => 'offline',
                'prompt' => 'consent',
                'login_hint' => isset($account) ? $account->email : null,
                // Socialite tourne en stateless : l'état est envoyé ici et vérifié au retour (T-007)
                'state' => $state,
            ])
            ->stateless()
            ->redirect();
    }

    /**
     * Handle Gmail OAuth callback
     */
    public function handleGmailCallback(Request $request)
    {
        Log::info('Gmail OAuth callback started', [
            // Ni l'URL complète, ni la requête, ni la session : elles portent le code OAuth.
            'params' => array_keys($request->query()),
            'admin_auth' => auth('admin')->check(),
            'admin_user' => auth('admin')->user() ? auth('admin')->user()->email : null,
        ]);

        if (! $this->hasValidState($request, 'gmail')) {
            return $this->invalidStateResponse('Gmail');
        }

        try {
            $user = Socialite::driver('gmail')->stateless()->user();

            Log::info('Gmail user authenticated', [
                'email' => $user->getEmail(),
                'name' => $user->getName(),
                'has_token' => ! empty($user->token),
                'has_refresh_token' => ! empty($user->refreshToken),
                'expires_in' => $user->expiresIn ?? 'null',
            ]);

            // Vérifier si c'est une réauthentification
            // Consommé à chaque retour, quelle qu'en soit l'issue : resté en session, il faisait d'un
            // ajout suivant une réauthentification de l'ancien compte (revue de de951c1)
            $reauthAccountId = session()->pull('oauth_reauth_account_id');
            if ($reauthAccountId) {
                $emailAccount = EmailAccount::findOrFail($reauthAccountId);

                // Vérifier que l'email correspond
                if ($emailAccount->email !== $user->getEmail()) {
                    Log::warning('OAuth re-authentication email mismatch', [
                        'expected' => $emailAccount->email,
                        'received' => $user->getEmail(),
                    ]);

                    return redirect()
                        ->route('admin.email-accounts.edit', $emailAccount)
                        ->with('error', 'L\'email ne correspond pas au compte à réauthentifier.');
                }

                Log::info('Re-authenticating existing Gmail account', [
                    'account_id' => $emailAccount->id,
                    'email' => $emailAccount->email,
                ]);
            } else {
                // Créer un compte temporaire NON ACTIF
                $emailAccount = EmailAccount::firstOrCreate(
                    ['email' => $user->getEmail()],
                    [
                        'provider' => 'gmail',
                        'name' => $user->getName(),
                        'auth_type' => 'oauth', // IMPORTANT: Définir auth_type pour OAuth
                        'is_active' => false, // IMPORTANT: Pas actif par défaut
                    ]
                );
            }

            // Sauvegarder les tokens OAuth
            $emailAccount->update([
                'auth_type' => 'oauth', // S'assurer que auth_type est bien oauth
                'oauth_token' => encrypt($user->token),
                // Google et Microsoft omettent souvent le refresh token à une reconnexion : on garde
                // l'ancien plutôt que de l'effacer (T-046)
                'oauth_refresh_token' => $user->refreshToken ? encrypt($user->refreshToken) : $emailAccount->oauth_refresh_token,
                'oauth_expires_at' => now()->addSeconds($user->expiresIn ?? 3600),
                'last_connection_check' => now(),
                'connection_status' => 'success',
            ]);
            // Reconnectée : la pause posée après un jeton refusé est levée
            $emailAccount->forceFill(['backoff_until' => null, 'connection_error' => null])->save();

            Log::info('Gmail account saved', [
                'account_id' => $emailAccount->id,
                'email' => $emailAccount->email,
            ]);

            // Nettoyer la session OAuth
            session()->forget(['oauth_state', 'oauth_provider', 'oauth_reauth_account_id']);

            // Rediriger vers la page d'édition pour finaliser la configuration
            Log::info('Redirecting to edit page', [
                'route' => route('admin.email-accounts.edit', $emailAccount),
                'account_id' => $emailAccount->id,
            ]);

            return redirect()
                ->route('admin.email-accounts.edit', $emailAccount)
                ->with('success', 'Authentification Gmail réussie. Veuillez finaliser la configuration du compte.');

        } catch (\Exception $e) {
            Log::error('Gmail OAuth callback error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return redirect()
                ->route('admin.email-accounts.create')
                ->with('error', 'Erreur lors de la connexion Gmail : '.$e->getMessage());
        }
    }

    /**
     * Redirect to Microsoft OAuth
     */
    public function redirectToMicrosoft(Request $request)
    {
        // Si un account_id est fourni, on réauthentifie un compte existant ; sinon c'est un ajout
        session()->forget('oauth_reauth_account_id');
        if ($request->has('account_id')) {
            $account = EmailAccount::findOrFail($request->account_id);
            session(['oauth_reauth_account_id' => $account->id]);

            Log::info('Starting OAuth re-authentication for Microsoft', [
                'account_id' => $account->id,
                'email' => $account->email,
            ]);
        }

        // Générer un state unique pour éviter les attaques CSRF
        $state = Str::random(40);
        session(['oauth_state' => $state, 'oauth_provider' => 'microsoft']);

        return Socialite::driver('microsoft')
            ->scopes([
                'https://outlook.office.com/IMAP.AccessAsUser.All',
                'https://outlook.office.com/SMTP.Send',
                'offline_access',
                'openid',
                'profile',
                'email',
            ])
            ->with([
                'prompt' => 'select_account',  // Force le choix du compte
                'access_type' => 'offline',
                'login_hint' => isset($account) ? $account->email : null,
                // Socialite tourne en stateless : l'état est envoyé ici et vérifié au retour (T-007)
                'state' => $state,
            ])
            ->stateless()
            ->redirect();
    }

    /**
     * Handle Microsoft OAuth callback
     */
    public function handleMicrosoftCallback(Request $request)
    {
        Log::info('Microsoft OAuth callback started', [
            // Ni l'URL complète, ni la requête, ni la session : elles portent le code OAuth.
            'params' => array_keys($request->query()),
            'admin_auth' => auth('admin')->check(),
            'admin_user' => auth('admin')->user() ? auth('admin')->user()->email : null,
        ]);

        if (! $this->hasValidState($request, 'microsoft')) {
            return $this->invalidStateResponse('Microsoft');
        }

        try {
            $user = Socialite::driver('microsoft')->stateless()->user();

            Log::info('Microsoft user authenticated', [
                'email' => $user->getEmail(),
                'name' => $user->getName(),
                'has_token' => ! empty($user->token),
                'has_refresh_token' => ! empty($user->refreshToken),
                'expires_in' => $user->expiresIn ?? 'null',
            ]);

            // Vérifier si c'est une réauthentification
            // Consommé à chaque retour, quelle qu'en soit l'issue : resté en session, il faisait d'un
            // ajout suivant une réauthentification de l'ancien compte (revue de de951c1)
            $reauthAccountId = session()->pull('oauth_reauth_account_id');
            if ($reauthAccountId) {
                $emailAccount = EmailAccount::findOrFail($reauthAccountId);

                // Vérifier que l'email correspond
                if ($emailAccount->email !== $user->getEmail()) {
                    Log::warning('OAuth re-authentication email mismatch', [
                        'expected' => $emailAccount->email,
                        'received' => $user->getEmail(),
                    ]);

                    return redirect()
                        ->route('admin.email-accounts.edit', $emailAccount)
                        ->with('error', 'L\'email ne correspond pas au compte à réauthentifier.');
                }

                Log::info('Re-authenticating existing Microsoft account', [
                    'account_id' => $emailAccount->id,
                    'email' => $emailAccount->email,
                ]);
            } else {
                // Créer un compte temporaire NON ACTIF
                $emailAccount = EmailAccount::firstOrCreate(
                    ['email' => $user->getEmail()],
                    [
                        'provider' => 'outlook',
                        'name' => $user->getName(),
                        'auth_type' => 'oauth', // IMPORTANT: Définir auth_type pour OAuth
                        'is_active' => false, // IMPORTANT: Pas actif par défaut
                    ]
                );
            }

            // Sauvegarder les tokens OAuth
            $emailAccount->update([
                'auth_type' => 'oauth', // S'assurer que auth_type est bien oauth
                'oauth_token' => encrypt($user->token),
                // Google et Microsoft omettent souvent le refresh token à une reconnexion : on garde
                // l'ancien plutôt que de l'effacer (T-046)
                'oauth_refresh_token' => $user->refreshToken ? encrypt($user->refreshToken) : $emailAccount->oauth_refresh_token,
                'oauth_expires_at' => now()->addSeconds($user->expiresIn ?? 3600),
                'last_connection_check' => now(),
                'connection_status' => 'success',
            ]);
            // Reconnectée : la pause posée après un jeton refusé est levée
            $emailAccount->forceFill(['backoff_until' => null, 'connection_error' => null])->save();

            Log::info('Microsoft account saved', [
                'account_id' => $emailAccount->id,
                'email' => $emailAccount->email,
            ]);

            // IMPORTANT: Always force a token refresh to convert JWT to opaque token
            $oauthService = new OAuthTokenService;

            Log::info('Forcing token refresh to get opaque token', [
                'account_id' => $emailAccount->id,
                'email' => $emailAccount->email,
            ]);

            // Force refresh to get opaque token (v1.0 endpoint)
            $refreshSuccess = $oauthService->refreshMicrosoftToken($emailAccount, force: true);

            if ($refreshSuccess) {
                Log::info('Token refreshed to opaque format', [
                    'account_id' => $emailAccount->id,
                    'email' => $emailAccount->email,
                ]);

                // Reload account and test connection
                $emailAccount->refresh();
                $connectionWorking = $oauthService->testImapConnection($emailAccount);

                if ($connectionWorking) {
                    $emailAccount->update([
                        'connection_status' => 'success',
                        'last_connection_check' => now(),
                        'connection_error' => null,
                    ]);

                    Log::info('Microsoft account connection verified after refresh', [
                        'account_id' => $emailAccount->id,
                        'email' => $emailAccount->email,
                    ]);

                    // Détecter automatiquement Boîte de réception / Spam
                    FolderRoleDetector::autoConfigure($emailAccount);
                } else {
                    Log::warning('Connection still failing after token refresh', [
                        'account_id' => $emailAccount->id,
                        'email' => $emailAccount->email,
                    ]);
                    $connectionWorking = false;
                }
            } else {
                Log::error('Failed to refresh token to opaque format', [
                    'account_id' => $emailAccount->id,
                    'email' => $emailAccount->email,
                ]);
                $connectionWorking = false;
            }

            // Nettoyer la session OAuth
            session()->forget(['oauth_state', 'oauth_provider', 'oauth_reauth_account_id']);

            // Rediriger vers la page d'édition pour finaliser la configuration
            Log::info('Redirecting to edit page', [
                'route' => route('admin.email-accounts.edit', $emailAccount),
                'account_id' => $emailAccount->id,
            ]);

            // Message based on connection status
            $message = $connectionWorking
                ? 'Authentification Microsoft réussie et connexion IMAP vérifiée. Veuillez finaliser la configuration du compte.'
                : 'Authentification Microsoft réussie mais connexion IMAP à vérifier. Veuillez finaliser la configuration du compte.';

            $messageType = $connectionWorking ? 'success' : 'warning';

            return redirect()
                ->route('admin.email-accounts.edit', $emailAccount)
                ->with($messageType, $message);

        } catch (\Exception $e) {
            Log::error('Microsoft OAuth callback error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return redirect()
                ->route('admin.email-accounts.create')
                ->with('error', 'Erreur lors de la connexion Microsoft : '.$e->getMessage());
        }
    }

    /**
     * L'état renvoyé par le fournisseur doit être celui posé en session par connect, pour le même
     * fournisseur. Il est consommé ici : un retour ne sert qu'une fois (T-007).
     */
    private function hasValidState(Request $request, string $provider): bool
    {
        $expected = session()->pull('oauth_state');
        $expectedProvider = session()->pull('oauth_provider');
        $received = $request->query('state');

        return is_string($expected) && $expected !== ''
            && $expectedProvider === $provider
            && is_string($received)
            && hash_equals($expected, $received);
    }

    private function invalidStateResponse(string $label)
    {
        Log::warning('OAuth callback refused: missing or invalid state', ['provider' => $label]);
        session()->forget('oauth_reauth_account_id');

        return redirect()
            ->route('admin.email-accounts.index')
            ->with('error', "Connexion {$label} refusée : session OAuth absente ou expirée. Relancez la connexion.");
    }
}
