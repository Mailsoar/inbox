<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class VerificationRateLimit extends Model
{
    use HasFactory;

    protected $fillable = [
        'identifier',
        'type',
        'attempts',
        'reset_at',
    ];

    protected $casts = [
        'reset_at' => 'datetime',
        'attempts' => 'integer',
    ];

    /**
     * Quota de création de tests. Ses lignes ont leurs propres types : la même table porte la
     * limite d'envoi des codes « mes tests » (VerificationRateLimiter, types email et ip), qui ne
     * doit ni consommer ce quota ni être consommée par lui (revue de 456bbc6).
     */
    private const TYPES = ['email' => 'test_email', 'ip' => 'test_ip'];

    private static function limitFor(string $type): int
    {
        return $type === 'email'
            ? (int) config('mailsoar.rate_limit_per_email', 50)
            : (int) config('mailsoar.rate_limit_per_ip', 100);
    }

    /** La ligne de cette adresse ou IP ; une seule par (identifier, type), index unique oblige. */
    private static function row(string $type, string $identifier): ?self
    {
        return static::where('type', self::TYPES[$type])->where('identifier', $identifier)->first();
    }

    /**
     * Compte une création réussie. La ligne de la veille est remise à zéro au lieu d'en créer une
     * seconde : l'index unique (identifier, type) faisait échouer la création dès le deuxième jour,
     * en silence, et plus rien n'était compté (revue de 456bbc6). Le contrôle se fait avant, par
     * getRemaining(), qui refuse en cas d'erreur (T-035).
     */
    public static function record(string $type, string $identifier): void
    {
        try {
            $record = static::row($type, $identifier) ?? new static([
                'type' => self::TYPES[$type],
                'identifier' => $identifier,
                'attempts' => 0,
                'reset_at' => now()->endOfDay(),
            ]);

            if ($record->exists && $record->reset_at->isPast()) {
                $record->attempts = 0;
                $record->reset_at = now()->endOfDay();
            }

            $record->attempts++;
            $record->save();
        } catch (\Throwable $e) {
            \Log::warning('Rate limit not recorded', ['type' => $type, 'error' => $e->getMessage()]);
        }
    }

    public static function getRemaining(string $type, string $identifier): int
    {
        try {
            $record = static::row($type, $identifier);
            $used = $record && $record->reset_at->isFuture() ? $record->attempts : 0;

            return max(0, static::limitFor($type) - $used);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** Fin de la fenêtre en cours, ou null s'il n'y en a pas. */
    public static function resetsAt(string $type, string $identifier): ?Carbon
    {
        $record = static::row($type, $identifier);

        return $record && $record->reset_at->isFuture() ? $record->reset_at : null;
    }
}
