<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;

class AdminUser extends Authenticatable
{
    /** Périodes du menu de l'admin, en jours => libellé ; les deux menus sont rendus d'ici (revue r14). */
    public const DASHBOARD_PERIODS = [
        '1' => 'Dernières 24h', '7' => '7 derniers jours', '14' => '14 derniers jours',
        '30' => '30 derniers jours', '60' => '2 mois', '90' => '3 mois', '180' => '6 mois',
    ];

    /**
     * Période de l'admin : requête, puis session, puis préférence enregistrée ; une valeur hors du
     * menu retombe sur 7 jours (une période libre lançait une requête par jour demandé et était
     * enregistrée comme préférence).
     */
    public static function resolvePeriod(Request $request, ?self $user): string
    {
        $period = $request->has('period')
            ? (string) $request->get('period')
            : (string) session('admin_period', $user?->dashboard_period ?? '7');
        if (! array_key_exists($period, self::DASHBOARD_PERIODS)) {
            $period = '7';
        }

        session(['admin_period' => $period]);
        if ($user && $period !== (string) $user->dashboard_period) {
            $user->forceFill(['dashboard_period' => $period])->save();
        }

        return $period;
    }

    use HasFactory;

    protected $fillable = [
        'email',
        'name',
        'google_id',
        'avatar',
        'is_active',
        'last_login_at',
        'dashboard_period',
        'role',
        'permissions',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'last_login_at' => 'datetime',
        'permissions' => 'array',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function isAllowedEmail(): bool
    {
        // Check if user is from allowed domain
        $allowedDomains = explode(',', config('services.google.allowed_domains', ''));
        $allowedDomains = array_map('trim', $allowedDomains);

        $emailDomain = substr(strrchr($this->email, '@'), 1);

        // Check if email domain is allowed
        if (in_array($emailDomain, $allowedDomains)) {
            return true;
        }

        // Also check if email is in the super admin list
        return $this->isSystemSuperAdmin();
    }

    /**
     * Check if user is a system-defined super admin (from env)
     */
    public function isSystemSuperAdmin(): bool
    {
        $superAdminEmails = explode(',', config('services.google.allowed_emails', ''));
        $superAdminEmails = array_map('trim', $superAdminEmails);

        return in_array($this->email, $superAdminEmails);
    }

    public function updateLastLogin(): void
    {
        $this->update(['last_login_at' => now()]);
    }

    /**
     * Check if user is a super admin
     */
    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    /**
     * Check if user is at least an admin
     */
    public function isAdmin(): bool
    {
        return in_array($this->role, ['super_admin', 'admin']);
    }

    /**
     * Check if user has a specific permission
     */
    public function hasPermission(string $permission): bool
    {
        // Super admins have all permissions
        if ($this->isSuperAdmin()) {
            return true;
        }

        // Check role-based permissions
        $rolePermissions = $this->getRolePermissions();
        if (in_array($permission, $rolePermissions)) {
            return true;
        }

        // Check custom permissions
        if ($this->permissions && in_array($permission, $this->permissions)) {
            return true;
        }

        return false;
    }

    /**
     * Get default permissions for the user's role
     */
    protected function getRolePermissions(): array
    {
        return static::permissionsForRole((string) $this->role);
    }

    /**
     * Permissions données par un rôle, sans les permissions personnalisées.
     */
    public static function permissionsForRole(string $role): array
    {
        return match ($role) {
            'super_admin' => [
                'view_all',
                'manage_tests',
                'manage_email_accounts',
                'manage_providers',
                'manage_admins',
                'delete_data',
                'view_logs',
                'run_commands',
                'system_config',
            ],
            'admin' => [
                'view_all',
                'manage_tests',
                'manage_email_accounts',
                'manage_providers',
                'view_logs',
            ],
            'viewer' => [
                'view_all',
                'manage_tests',
            ],
            default => [],
        };
    }

    /**
     * On ne donne que ce qu'on a : un rôle n'est attribuable que si l'éditeur détient déjà toutes
     * ses permissions ; super_admin reste réservé aux super-admins (T-025).
     */
    public function canGrantRole(string $role): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $role !== 'super_admin'
            && collect(static::permissionsForRole($role))->every(fn ($p) => $this->hasPermission($p));
    }

    /**
     * Get role display name
     */
    public function getRoleDisplayName(): string
    {
        return match ($this->role) {
            'super_admin' => 'Super Administrator',
            'admin' => 'Administrator',
            'viewer' => 'Viewer',
            default => 'Unknown',
        };
    }
}
