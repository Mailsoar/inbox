<?php

namespace App\Models;

use App\Helpers\EmailHelper;
use App\Models\Concerns\MatchesEmail;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Test extends Model
{
    use HasFactory, MatchesEmail;

    protected $fillable = [
        'unique_id',
        'visitor_email',
        'visitor_ip',
        'test_type',
        'specific_target',
        'audience_type',
        'expected_emails',
        'received_emails',
        'status',
        'language',
        'timeout_at',
        'expires_at',
        'sending_domain',
        'domain_analysis',
        'domain_analyzed_at',
        'marketing_consent',
        'marketing_consent_at',
    ];

    protected $casts = [
        'expected_emails' => 'integer',
        'received_emails' => 'integer',
        'timeout_at' => 'datetime',
        'expires_at' => 'datetime',
        'domain_analysis' => 'array',
        'domain_analyzed_at' => 'datetime',
        'marketing_consent' => 'boolean',
        'marketing_consent_at' => 'datetime',
        'spam_alert_sent_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($test) {
            if (empty($test->unique_id)) {
                $test->unique_id = static::generateUniqueId();
            }

            if (empty($test->timeout_at)) {
                $test->timeout_at = now()->addMinutes(config('mailsoar.email_check_timeout_minutes', 30));
            }

            if (empty($test->expires_at)) {
                $test->expires_at = now()->addDays(config('mailsoar.test_retention_days', 7));
            }
        });
    }

    public function emailAccounts(): BelongsToMany
    {
        return $this->belongsToMany(EmailAccount::class, 'test_email_accounts')
            ->withPivot('email_received', 'received_at', 'check_error')
            ->withTimestamps();
    }

    /**
     * Recompte les emails reçus depuis le pivot et termine le test quand plus aucune boîte ACTIVE
     * n'est attendue (T-045) : une boîte désactivée en cours de test n'est plus relevée et ne doit
     * pas figer le test jusqu'à son expiration. Sans aucun email reçu, le test va à l'expiration.
     */
    public function syncReceivedAndComplete(): bool
    {
        // Verrou pris AVANT les comptages, dans sa propre transaction (imbriquée dans celle du job) :
        // deux jobs de boîtes différentes du même test se succèdent au lieu de compter chacun sans
        // voir l'autre, et un test annulé pendant le relevé ne repasse pas « terminé » (revue r12)
        return DB::transaction(function () {
            $current = static::whereKey($this->getKey())->lockForUpdate()->value('status');
            $this->status = $current;
            $this->syncOriginalAttribute('status');

            $received = $this->emailAccounts()->wherePivot('email_received', true)->count();
            $waiting = $this->emailAccounts()
                ->where('email_accounts.is_active', true)
                ->wherePivot('email_received', false)
                ->exists();

            $this->received_emails = $received;
            $done = ! $waiting && $received > 0 && in_array($current, ['pending', 'in_progress'], true);
            if ($done) {
                $this->status = 'completed';
            } elseif ($received > 0 && $current === 'pending') {
                // Premier email arrivé : en cours, ce que comptent le tableau de bord et les
                // métriques (T-054)
                $this->status = 'in_progress';
            }
            $this->save();

            return $done;
        });
    }

    public function results(): HasMany
    {
        return $this->hasMany(TestResult::class);
    }

    // Alias pour compatibilité temporaire
    public function receivedEmails(): HasMany
    {
        return $this->results();
    }

    /**
     * Seul générateur d'identifiant : MS-XXXXXX, le format des routes de suivi et de la recherche
     * dans les boîtes (T-001 ; l'ancien défaut du modèle, 10 caractères sans préfixe, donnait un
     * test introuvable).
     */
    public static function generateUniqueId(): string
    {
        do {
            $id = 'MS-'.strtoupper(Str::random(6));
        } while (static::where('unique_id', $id)->exists());

        return $id;
    }

    /**
     * Fiche HubSpot déjà connue pour ce domaine professionnel (EmailHelper::businessDomain), à travers
     * les tests encore en base : la fiche propre d'un testeur du domaine, ou celle du domaine à laquelle
     * un collègue a été rattaché ; la plus récente. Null passé la rétention des tests
     * (mailsoar.test_retention_days) : le regroupement ne survit qu'aux tests (T-067).
     *
     * Préfiltre SQL sur la fin de l'adresse, contrôle exact en PHP : un domaine en x.acme.com ou
     * notacme.com passe le LIKE sans avoir le même domaine professionnel.
     *
     * Sans Public Suffix List, ne pas appeler (DmarcAnalyzer::hasPublicSuffixList, vérifié par
     * SpamAlertService::syncHubSpot) : le repli à libellés réunirait tous les *.gouv.fr.
     */
    public static function hubspotContactIdForDomain(string $domain): ?string
    {
        $suffix = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], strtolower($domain));

        $test = static::query()
            ->where(fn ($query) => $query->whereNotNull('hubspot_contact_id')->orWhereNotNull('hubspot_domain_contact_id'))
            ->whereRaw('LOWER(visitor_email) LIKE ?', ['%'.$suffix])
            ->orderByDesc('id')
            ->select(['id', 'visitor_email', 'hubspot_contact_id', 'hubspot_domain_contact_id'])
            ->cursor()
            ->first(fn (self $test) => EmailHelper::businessDomain($test->visitor_email) === $domain);

        return $test ? ($test->hubspot_contact_id ?? $test->hubspot_domain_contact_id) : null;
    }

    public function scopeActive($query)
    {
        return $query->where('expires_at', '>', now());
    }

    public function scopeExpired($query)
    {
        return $query->where('expires_at', '<=', now());
    }

    /** Statuts d'un test encore en cours de relevé. */
    public const OPEN_STATUSES = ['pending', 'in_progress'];

    /**
     * Seule définition du dépassement (T-017) : encore ouvert (pending OU in_progress) et
     * `timeout_at` passé. Les balayages, la page publique et le score la partagent.
     */
    public function scopeTimedOut($query)
    {
        return $query->whereIn('status', self::OPEN_STATUSES)
            ->where('timeout_at', '<=', now());
    }

    /**
     * Passe le test en `timeout` s'il est toujours ouvert, statut relu sous verrou : un test terminé
     * ou annulé entre-temps n'est pas écrasé. L'observateur déclenche l'alerte spam. True si fait.
     */
    public function markTimedOut(): bool
    {
        return DB::transaction(function () {
            $current = static::whereKey($this->getKey())->lockForUpdate()->value('status');
            if (! in_array($current, self::OPEN_STATUSES, true)) {
                return false;
            }

            $this->status = $current;
            $this->syncOriginalAttribute('status');
            $this->status = 'timeout';
            $this->save();

            return true;
        });
    }

    /** Balaye les tests dépassés ; renvoie ceux passés en `timeout`. */
    public static function markOverdueAsTimedOut(): Collection
    {
        return static::timedOut()->get()->filter(fn (self $test) => $test->markTimedOut())->values();
    }

    public function isComplete(): bool
    {
        return $this->status === 'completed';
    }

    public function isTimedOut(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true) && $this->timeout_at?->isPast();
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isFinished(): bool
    {
        return in_array($this->status, ['completed', 'timeout', 'cancelled'], true)
            || $this->isTimedOut();
    }

    /**
     * Nombre de réponses à partir duquel les résultats sont assez
     * représentatifs pour être affichés sans attendre les retardataires.
     */
    public function revealThreshold(): int
    {
        $ratio = (float) config('mailsoar.results_reveal_ratio', 0.8);

        return max(1, (int) ceil($this->emailAccounts->count() * $ratio));
    }

    /**
     * Moment où les résultats seront affichés même si le seuil n'est pas
     * atteint : un délai fixe compté depuis le lancement du test.
     */
    public function revealAt(): Carbon
    {
        return $this->created_at->copy()->addSeconds((int) config('mailsoar.results_reveal_delay_seconds', 120));
    }

    /**
     * Les résultats sont affichés quand le test est clos, quand assez de
     * boîtes ont répondu, ou quand le délai depuis le lancement du test
     * est écoulé, même sans aucun email reçu.
     */
    public function resultsReady(): bool
    {
        if ($this->isFinished()) {
            return true;
        }

        // Délai écoulé : on affiche les résultats même si rien n'est arrivé,
        // plutôt que de laisser le visiteur face à un compteur à zéro.
        return $this->revealAt()->isPast()
            || $this->results->count() >= $this->revealThreshold();
    }

    /**
     * Placements comptés « en boîte de réception » partout (score, barres, titre, alerte) : la boîte
     * principale et les onglets, que le destinataire voit sans chercher (décision du 2026-12-04, T-040).
     * Le score les pondère à part (onglets à 70 %), le décompte les compte comme reçus en inbox.
     */
    public const INBOX_PLACEMENTS = ['inbox', 'promotions', 'updates', 'forums', 'social'];

    /**
     * Emails comptés en boîte de réception (Test::INBOX_PLACEMENTS : boîte principale et onglets)
     */
    public function getInboxCount(): int
    {
        $inboxPlacements = self::INBOX_PLACEMENTS;

        return $this->receivedEmails()->whereIn('placement', $inboxPlacements)->count();
    }

    /**
     * Get spam count for this test
     */
    public function getSpamCount(): int
    {
        return $this->receivedEmails()->where('placement', 'spam')->count();
    }
}
