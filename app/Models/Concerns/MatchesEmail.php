<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Comparaison d'adresse sans casse : `Alice@` et `alice@` sont la même boîte pour la vérification
 * du code, la session « mes tests » et ses appareils (revues de b655499 et be309b8).
 */
trait MatchesEmail
{
    public function scopeWhereEmailIs(Builder $query, ?string $email, string $column = 'email'): Builder
    {
        return $query->whereRaw('LOWER('.$query->getGrammar()->wrap($column).') = ?', [mb_strtolower((string) $email)]);
    }
}
