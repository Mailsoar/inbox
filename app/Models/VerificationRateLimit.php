<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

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
     * Compte une création réussie dans la fenêtre du jour. Le contrôle se fait avant, par
     * getRemaining() (qui refuse en cas d'erreur) : ici on ne fait qu'enregistrer (T-035).
     */
    public static function record(string $type, string $identifier): void
    {
        try {
            $record = static::where('type', $type)
                ->where('identifier', $identifier)
                ->where('reset_at', '>', now())
                ->first()
                ?? static::create([
                    'type' => $type,
                    'identifier' => $identifier,
                    'reset_at' => now()->endOfDay(),
                    'attempts' => 0,
                ]);

            $record->increment('attempts');
        } catch (\Throwable $e) {
            \Log::warning('Rate limit not recorded', ['type' => $type, 'error' => $e->getMessage()]);
        }
    }

    public static function getRemaining(string $type, string $identifier): int
    {
        $limit = $type === 'email'
            ? config('mailsoar.rate_limit_per_email', 10)
            : config('mailsoar.rate_limit_per_ip', 20);

        try {
            $record = static::where('type', $type)
                ->where('identifier', $identifier)
                ->where('reset_at', '>', now())
                ->first();

            return $record ? max(0, $limit - $record->attempts) : $limit;
        } catch (\Exception $e) {
            return 0;
        }
    }
}
