<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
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
     * d'origine. Un consentement retiré n'est remplacé par le nouveau que si $verifiedOwner :
     * l'adresse a été vérifiée dans cette session (« mes tests ») ; sinon le retrait tient
     * (revue de f9c3644). Dans sa propre transaction : le verrou de ligne n'a d'effet qu'ainsi.
     */
    public static function record(string $email, string $language, ?string $ip, bool $verifiedOwner = false): self
    {
        return DB::transaction(fn () => static::recordLocked(mb_strtolower(trim($email)), $language, $ip, $verifiedOwner));
    }

    private static function recordLocked(string $email, string $language, ?string $ip, bool $verifiedOwner): self
    {
        // Ligne créée vide si absente : deux consentements simultanés ne se heurtent plus à
        // l'index unique (revue de f9c3644)
        static::query()->insertOrIgnore([
            'email' => $email, 'consent_text' => '', 'language' => $language, 'source' => self::SOURCE,
            'consented_at' => now(), 'withdrawn_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $consent = static::where('email', $email)->lockForUpdate()->first();

        if ($consent->withdrawn_at === null && $consent->consent_text !== '') {
            // Preuve d'origine gardée ; la date de dernière activité avance (durée de conservation)
            $consent->touch();

            return $consent;
        }

        // Un retrait ne s'annule que par l'adresse elle-même : n'importe qui peut créer un test
        // avec l'adresse d'un autre et cocher la case (revue de f9c3644). Une ligne vide vient
        // d'être créée par insertOrIgnore : c'est un premier consentement.
        if ($consent->consent_text !== '' && ! $verifiedOwner) {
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

    /**
     * Durée de conservation (décision du 2026-12-04) : 3 ans après la dernière activité de la ligne
     * (`updated_at` : consentement, nouveau test coché par une adresse déjà consentante, retrait).
     */
    public const RETENTION_YEARS = 3;

    public static function isActiveFor(string $email): bool
    {
        return static::active()->where('email', mb_strtolower(trim($email)))->exists();
    }

    /** Lien signé, sans échéance, qui mène à la page de désinscription de cette adresse. */
    public static function unsubscribeUrl(string $email, ?string $language = null): string
    {
        // lang hors signature (ValidateSignature::$except) : la page suit la langue du lien
        return URL::signedRoute('marketing.unsubscribe', ['email' => mb_strtolower(trim($email))])
            .($language ? '&lang='.$language : '');
    }
}
