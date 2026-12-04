<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;

class GoogleAuthController extends Controller
{
    public function redirect()
    {
        return Socialite::driver('google')
            ->scopes(['email', 'profile'])
            // Laisse choisir le compte : sinon Google reprend le compte actif
            // du navigateur, souvent une adresse personnelle refusée ensuite.
            ->with(['prompt' => 'select_account'])
            ->redirect();
    }

    public function callback()
    {
        try {
            $googleUser = Socialite::driver('google')->user();

            // Vérifier si l'email est autorisé par domaine
            $allowedDomains = explode(',', config('services.google.allowed_domains', ''));
            $allowedDomains = array_filter(array_map(fn ($d) => strtolower(trim($d)), $allowedDomains));

            $emailDomain = strtolower(substr(strrchr($googleUser->getEmail(), '@'), 1));

            // Debug : log des informations
            \Log::info('Google Auth Attempt', [
                'email_domain' => $emailDomain,
                'allowed_domains' => $allowedDomains,
                'is_allowed' => in_array($emailDomain, $allowedDomains),
            ]);

            if (! in_array($emailDomain, $allowedDomains)) {
                \Log::warning('Google Auth refused: domain not allowed', ['email_domain' => $emailDomain]);

                // Retour sur la page de connexion, qui affiche le motif
                return redirect()->route('admin.login')->with('error', 'Accès non autorisé. Votre domaine email (@'.$emailDomain.') n\'est pas autorisé.');
            }

            // Adresse vérifiée par Google, et compte géré par le Workspace du domaine (hd) : une
            // adresse du domaine ouverte comme compte Google personnel ne suffit pas (T-030). Le hd est
            // le domaine principal du Workspace : comparé à la liste autorisée, pas au domaine de
            // l'adresse, qui peut être un domaine secondaire du même Workspace (T-062).
            $raw = $googleUser->getRaw();
            if (($raw['email_verified'] ?? false) !== true || ! in_array(strtolower((string) ($raw['hd'] ?? '')), $allowedDomains, true)) {
                \Log::warning('Google Auth refused: unverified email or not a Workspace account', ['email_domain' => $emailDomain]);

                return redirect()->route('admin.login')->with('error', 'Accès non autorisé : connectez-vous avec votre compte Google Workspace.');
            }

            // Créer ou mettre à jour l'utilisateur admin
            // Tronquer l'URL de l'avatar si elle est trop longue
            $avatarUrl = $googleUser->getAvatar();
            if (strlen($avatarUrl) > 255) {
                // Extraire juste l'URL de base sans les paramètres
                $avatarUrl = strtok($avatarUrl, '?');
                if (strlen($avatarUrl) > 255) {
                    $avatarUrl = null; // Si toujours trop long, ne pas stocker
                }
            }

            // Un compte désactivé le reste : se reconnecter ne le réactive plus (T-010). Seul un
            // nouveau compte naît actif.
            $adminUser = AdminUser::firstOrNew(['email' => $googleUser->getEmail()]);
            if ($adminUser->exists && ! $adminUser->is_active && ! $adminUser->isSystemSuperAdmin()) {
                \Log::warning('Google Auth refused: account deactivated', ['admin_id' => $adminUser->id]);

                return redirect()->route('admin.login')->with('error', 'Ce compte administrateur est désactivé.');
            }
            $adminUser->fill([
                'name' => $googleUser->getName(),
                'google_id' => $googleUser->getId(),
                'avatar' => $avatarUrl,
            ]);
            if (! $adminUser->exists || $adminUser->isSystemSuperAdmin()) {
                $adminUser->is_active = true;
            }
            $adminUser->save();

            // Auto-assign super_admin role to system-defined super admins
            if ($adminUser->isSystemSuperAdmin() && $adminUser->role !== 'super_admin') {
                $adminUser->update(['role' => 'super_admin']);
                \Log::info('System super admin role assigned', ['email' => $adminUser->email]);
            }

            // Set default role for new users from allowed domain
            if (! $adminUser->role) {
                $adminUser->update(['role' => 'viewer']);
                \Log::info('Default viewer role assigned to new user', ['email' => $adminUser->email]);
            }

            $adminUser->updateLastLogin();

            // Connexion de l'utilisateur admin
            Auth::guard('admin')->login($adminUser, true); // true pour "remember me"

            // Forcer la régénération de la session
            session()->regenerate();

            // Debug : vérifier la connexion
            \Log::info('Admin login status after login', [
                'is_logged_in' => Auth::guard('admin')->check(),
                'user_id' => Auth::guard('admin')->id(),
                'session_id' => session()->getId(),
            ]);

            return redirect()->intended(route('admin.dashboard'))->with('success', 'Connexion réussie.');

        } catch (\Exception $e) {
            \Log::error('Google Auth Error: '.$e->getMessage());

            return redirect()->route('admin.login')->with('error', 'Erreur lors de l\'authentification Google.');
        }
    }

    public function logout(Request $request)
    {
        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('success', 'Déconnexion réussie.');
    }
}
