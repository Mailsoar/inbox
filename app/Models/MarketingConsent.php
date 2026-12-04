<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;

/**
 * Consentement marketing d'une adresse : preuve (texte, langue, date, IP) et retrait (T-013).
 */
class MarketingConsent extends Model
{
    public const SOURCE = 'MailSoar Inbox Tester';

    protected $fillable = [
        'email', 'consent_text', 'language', 'source', 'ip_address', 'consented_at', 'withdrawn_at',
    ];

    protected $casts = [
        'consented_at' => 'datetime',
        'withdrawn_at' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->whereNull('withdrawn_at');
    }

    /**
     * Enregistre un consentement donné maintenant. Un consentement déjà actif garde sa preuve
     * d'origine ; un consentement retiré puis redonné est remplacé par le nouveau.
     */
    public static function record(string $email, string $language, ?string $ip): self
    {
        $consent = static::firstOrNew(['email' => mb_strtolower(trim($email))]);

        if ($consent->exists && $consent->withdrawn_at === null) {
            return $consent;
        }

        $consent->fill([
            'consent_text' => __('messages.home.marketing_consent', [], $language),
            'language' => $language,
            'source' => self::SOURCE,
            'ip_address' => $ip,
            'consented_at' => now(),
            'withdrawn_at' => null,
        ])->save();

        return $consent;
    }

    public static function isActiveFor(string $email): bool
    {
        return static::active()->where('email', mb_strtolower(trim($email)))->exists();
    }

    /** Lien signé, sans échéance, qui mène à la page de désinscription de cette adresse. */
    public static function unsubscribeUrl(string $email): string
    {
        return URL::signedRoute('marketing.unsubscribe', ['email' => mb_strtolower(trim($email))]);
    }
}
