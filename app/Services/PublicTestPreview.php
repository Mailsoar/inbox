<?php

namespace App\Services;

use App\Models\EmailAccount;
use App\Models\Test;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Prépare ce que la page publique affiche avant qu'un test n'existe :
 * la liste des boîtes de test et un identifiant de suivi réservé.
 *
 * L'identifiant est mémorisé en session afin que le test créé porte bien
 * celui que le visiteur a copié dans son email.
 */
class PublicTestPreview
{
    private const SESSION_KEY = 'reserved_test_id';

    /** Boîtes montrées au visiteur, rattachées telles quelles au test qu'il crée (T-063). */
    private const ACCOUNTS_KEY = 'reserved_account_ids';

    /** Identifiant de suivi réservé pour la session courante. */
    public function trackingId(): string
    {
        $reserved = session(self::SESSION_KEY);

        // On réutilise l'identifiant tant qu'il reste libre.
        if ($reserved && preg_match('/^MS-[A-Z0-9]{6}$/', $reserved)
            && ! Test::where('unique_id', $reserved)->exists()) {
            return $reserved;
        }

        $id = Test::generateUniqueId();

        session([self::SESSION_KEY => $id]);

        return $id;
    }

    /** Oublie l'identifiant réservé, une fois le test créé. */
    public function release(): void
    {
        session()->forget([self::SESSION_KEY, self::ACCOUNTS_KEY]);
    }

    /** @return array<int, int> */
    public function reservedAccountIds(): array
    {
        return array_map('intval', (array) session(self::ACCOUNTS_KEY, []));
    }

    /**
     * Boîtes de test présentées au visiteur : la sélection que le test rattachera (même règle que
     * TestService, audience mixte de la page publique), réservée en session. Toutes les boîtes
     * actives n'étaient rattachées qu'en dessous de test_size (T-063). La réservation est refaite si
     * une de ses boîtes a été désactivée ou si elle est plus courte que ce qui est disponible.
     *
     * @return array<int, array{email:string, provider:string}>
     */
    public function seedList(): array
    {
        $size = max(1, (int) config('mailsoar.default_test_size', 25));
        $ids = $this->reservedAccountIds();
        $accounts = $ids === [] ? collect()
            : EmailAccount::where('is_active', true)->whereIn('id', $ids)->get();
        $wanted = min($size, EmailAccount::where('is_active', true)->count());

        if ($ids === [] || $accounts->count() !== count($ids) || count($ids) < $wanted) {
            $accounts = app(TestService::class)->selectAccountsForTest('mixed', $size);
            session([self::ACCOUNTS_KEY => $accounts->pluck('id')->map(fn ($id) => (int) $id)->all()]);
        }

        return EloquentCollection::make($accounts->all())->load('emailProvider')
            ->sortBy('provider')
            ->map(fn (EmailAccount $account) => [
                'email' => $account->email,
                'provider' => $account->getRealProvider(),
            ])
            ->values()
            ->all();
    }
}
