<?php

namespace App\Models;

use App\Helpers\EmailHelper;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;

class EmailAccount extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Réactiver une boîte, par l'admin ou par le retest, efface le motif de sa désactivation
     * automatique et l'état du retest : une boîte coupée ensuite à la main n'est jamais retestée sur
     * un motif périmé, et une boîte recoupée plus tard repart d'un compte neuf (revues r29, r30).
     * Le retest réécrit lui-même son compte de réactivations après l'enregistrement.
     */
    protected static function booted(): void
    {
        static::saving(function (EmailAccount $account) {
            if ($account->isDirty('is_active') && $account->is_active) {
                $account->disabled_at = null;
                $account->disabled_reason = null;
                if ($account->exists) {
                    $account->forgetRetestState();
                }
            }
        });
        // Une boîte supprimée (soft delete compris) ne garde pas d'état de retest (revue r31)
        static::deleted(fn (EmailAccount $account) => $account->forgetRetestState());
    }

    public function forgetRetestState(): void
    {
        Cache::forget($this->retestFailuresKey());
        Cache::forget($this->retestReactivationsKey());
        Cache::forget($this->retestThrottledKey());
    }

    /** Retests limités par le fournisseur d'affilée. */
    public function retestThrottledKey(): string
    {
        return "retest-disabled:throttled:{$this->id}";
    }

    /** Retests ratés d'affilée depuis la dernière désactivation (email:retest-disabled). */
    public function retestFailuresKey(): string
    {
        return "retest-disabled:failures:{$this->id}";
    }

    /** Réactivations par le retest suivies d'une coupure en moins de 7 jours, et date de la dernière. */
    public function retestReactivationsKey(): string
    {
        return "retest-disabled:reactivations:{$this->id}";
    }

    protected $fillable = [
        'email',
        'name',
        'provider',
        'account_type',
        'auth_type',
        'access_token',
        'refresh_token',
        'token_expires_at',
        'oauth_token',
        'oauth_refresh_token',
        'oauth_expires_at',
        'last_token_refresh',
        'password',
        'imap_settings',
        'connection_status',
        'last_connection_check',
        'connection_error',
        'imap_host',
        'imap_port',
        'imap_encryption',
        'imap_username',
        'imap_password',
        'is_active',
        'is_authenticated',
        'disabled_at',
        'disabled_reason',
    ];

    protected $casts = [
        'imap_settings' => 'array',
        'is_active' => 'boolean',
        'is_authenticated' => 'boolean',
        'token_expires_at' => 'datetime',
        'oauth_expires_at' => 'datetime',
        'last_token_refresh' => 'datetime',
        'last_connection_check' => 'datetime',
        'disabled_at' => 'datetime',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
        'oauth_token',
        'oauth_refresh_token',
        'password',
        'imap_password',
    ];

    public function tests(): BelongsToMany
    {
        return $this->belongsToMany(Test::class, 'test_email_accounts')
            ->withPivot('email_received', 'received_at')
            ->withTimestamps();
    }

    public function receivedEmails(): HasMany
    {
        return $this->hasMany(TestResult::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeAuthenticated($query)
    {
        return $query->where('is_authenticated', true);
    }

    public function scopeByProvider($query, string $provider)
    {
        return $query->where('provider', $provider);
    }

    public function scopeByType($query, string $type)
    {
        return $query->where('account_type', $type);
    }

    public function needsTokenRefresh(): bool
    {
        if ($this->auth_type !== 'oauth' || ! $this->token_expires_at) {
            return false;
        }

        return $this->token_expires_at->subMinutes(5)->isPast();
    }

    /**
     * Antispam systems associated with this account
     */
    public function antispamSystems(): BelongsToMany
    {
        return $this->belongsToMany(AntispamSystem::class, 'email_account_antispam')
            ->withPivot(['detected_at', 'created_at']);
    }

    /**
     * Email provider associé
     */
    public function emailProvider(): BelongsTo
    {
        return $this->belongsTo(EmailProvider::class, 'provider', 'name');
    }

    /**
     * Folder mappings for this account
     */
    public function folderMappings(): HasMany
    {
        return $this->hasMany(EmailFolderMapping::class);
    }

    /**
     * Get main inbox folder
     */
    public function getInboxFolder(): ?string
    {
        $mapping = $this->folderMappings()->where('folder_type', 'inbox')->first();

        return $mapping ? $mapping->folder_name : null;
    }

    /**
     * Get spam folder
     */
    public function getSpamFolder(): ?string
    {
        $mapping = $this->folderMappings()->where('folder_type', 'spam')->first();

        return $mapping ? $mapping->folder_name : null;
    }

    /**
     * Get additional inbox folders
     */
    public function getAdditionalInboxes()
    {
        return $this->folderMappings()->where('is_additional_inbox', true)->get();
    }

    /**
     * Get display name for the provider
     */
    public function getProviderDisplayName(): string
    {
        // Si c'est un compte IMAP générique avec un fournisseur associé
        if ($this->provider === 'imap' && $this->imapProvider) {
            return $this->imapProvider->display_name;
        }

        // Sinon, utiliser les noms standards
        $providerNames = [
            'gmail' => 'Gmail',
            'outlook' => 'Outlook',
            'microsoft' => 'Microsoft',
            'yahoo' => 'Yahoo',
            'imap' => 'IMAP',
        ];

        return $providerNames[$this->provider] ?? ucfirst($this->provider);
    }

    /**
     * Get the real provider name based on domain and MX records
     */
    public function getRealProvider(): string
    {
        $domain = substr(strrchr($this->email, '@'), 1);

        // D'abord utiliser le helper pour détecter le provider basé sur domaine/MX
        $detectedProvider = EmailHelper::detectProviderFromEmail($this->email);

        // Si c'est un domaine personnalisé avec OAuth
        if ($this->auth_type === 'oauth') {
            // Récupérer les domaines standards du provider OAuth
            $standardDomains = [];
            if ($this->emailProvider && $this->emailProvider->domains) {
                $domains = is_string($this->emailProvider->domains) ?
                    json_decode($this->emailProvider->domains, true) :
                    $this->emailProvider->domains;
                if (is_array($domains)) {
                    $standardDomains = $domains;
                }
            }

            // Offre professionnelle ou grand public : le type saisi sur la
            // boîte fait foi. La liste de domaines ne sert qu'à défaut, car
            // elle ne peut pas tout couvrir (domaines nationaux oubliés, offres
            // professionnelles sur domaine personnalisé).
            $isBusiness = in_array($this->account_type, ['b2b', 'b2c'], true)
                ? $this->account_type === 'b2b'
                : ! in_array($domain, $standardDomains);

            // Pour Gmail OAuth avec domaine personnalisé → Google Workspace
            if ($this->provider === 'gmail') {
                if ($isBusiness) {
                    return 'Google Workspace';
                }

                // Domaine Gmail standard
                return $detectedProvider ?: 'Gmail';
            }

            // Pour Outlook/Microsoft OAuth avec domaine personnalisé → Microsoft 365
            if ($this->provider === 'outlook' || $this->provider === 'microsoft') {
                if ($isBusiness) {
                    // Domaine personnalisé
                    // Si c'est détecté comme Outlook/Hotmail par MX, c'est en fait Microsoft 365
                    if ($detectedProvider === 'Outlook / Hotmail' || $detectedProvider === 'Outlook') {
                        return 'Microsoft 365';
                    }

                    // Si un autre provider est détecté par MX (comme Proofpoint), l'utiliser
                    return $detectedProvider ?: 'Microsoft 365';
                }

                // Domaine Microsoft standard
                return $detectedProvider ?: 'Outlook / Hotmail';
            }
        }

        // Si un provider est détecté par domaine/MX, le retourner
        if ($detectedProvider) {
            return $detectedProvider;
        }

        // Fallback: utiliser le display_name du provider configuré
        if ($this->emailProvider) {
            return $this->emailProvider->display_name;
        }

        // Pour les comptes IMAP sans provider identifié
        if ($this->provider === 'imap') {
            return 'Autres';
        }

        return ucfirst($this->provider);
    }
}
