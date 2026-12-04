<?php

namespace App\Services;

use App\Exceptions\NoAccountsAvailableException;
use App\Models\EmailAccount;
use App\Models\MarketingConsent;
use App\Models\Test;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TestService
{
    /**
     * Create a new test
     */
    public function createTest(array $data): Test
    {
        DB::beginTransaction();

        try {
            // L'identifiant peut avoir été réservé par la page publique, afin que le
            // visiteur l'insère dans son email avant même de lancer le test.
            $uniqueId = $this->claimUniqueId($data['unique_id'] ?? null);

            // Créer le test
            $test = Test::create([
                'unique_id' => $uniqueId,
                'visitor_email' => $data['visitor_email'],
                'visitor_ip' => $data['visitor_ip'] ?? request()->ip() ?? '0.0.0.0',
                'audience_type' => $data['audience_type'],
                'status' => 'pending',
                'expected_emails' => 0,
                'received_emails' => 0,
                'language' => $data['language'] ?? app()->getLocale() ?? 'fr',
                'timeout_at' => now()->addMinutes(config('mailsoar.email_check_timeout_minutes', 30)),
                'expires_at' => now()->addDays(config('mailsoar.test_retention_days', 7)),
                'marketing_consent' => $consent = (bool) ($data['marketing_consent'] ?? false),
                'marketing_consent_at' => $consent ? now() : null,
            ]);

            // Preuve du consentement, gardée hors des tests purgés après 7 jours (T-013)
            if ($consent) {
                // Propriétaire vérifié : décidé par le contrôleur, qui connaît la session (revue de b655499)
                MarketingConsent::record($test->visitor_email, $test->language, $test->visitor_ip,
                    (bool) ($data['verified_owner'] ?? false));

                // Case cochée mais retrait maintenu : le test ne doit pas afficher « Accepté »
                // (revue de 3558204)
                if (! MarketingConsent::isActiveFor($test->visitor_email)) {
                    $test->forceFill(['marketing_consent' => false, 'marketing_consent_at' => null])->save();
                }
            }

            // Sélectionner les comptes email selon l'audience, au nombre demandé (DEFAULT_TEST_SIZE,
            // plafonné par le contrôleur au nombre de boîtes actives) au lieu de 10 en dur (T-036)
            $size = max(1, (int) ($data['test_size'] ?? config('mailsoar.default_test_size', 25)));
            // Boîtes déjà montrées au visiteur, qui leur a envoyé son email : celles-là exactement,
            // encore actives ; sans réservation, une sélection neuve (T-063)
            $reserved = array_values(array_filter((array) ($data['account_ids'] ?? []), 'is_int'));
            $accounts = $reserved !== []
                ? EmailAccount::where('is_active', true)->whereIn('id', $reserved)->get()->take($size)
                : collect();
            if ($accounts->isEmpty()) {
                $accounts = $this->selectAccountsForTest($data['audience_type'], $size);
            }

            // La sélection b2c/b2b stricte peut ne rien rendre alors que d'autres boîtes sont actives :
            // pas de test à zéro boîte, qui attendrait jusqu'à expiration sans rien pouvoir recevoir
            if ($accounts->isEmpty()) {
                throw new NoAccountsAvailableException("Aucune boîte active pour l'audience {$data['audience_type']}");
            }

            // Attacher les comptes au test
            foreach ($accounts as $account) {
                $test->emailAccounts()->attach($account->id, [
                    'email_received' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Mettre à jour le nombre d'emails attendus
            $test->expected_emails = $accounts->count();
            $test->save();

            DB::commit();

            return $test->load('emailAccounts');

        } catch (\Exception $e) {
            DB::rollback();
            throw $e;
        }
    }

    /**
     * Retient l'identifiant réservé par la page publique s'il est valide et
     * toujours libre, sinon en génère un nouveau. Le visiteur a pu le coller
     * dans son email avant de lancer le test : on évite de le changer.
     */
    private function claimUniqueId(?string $reserved): string
    {
        if ($reserved
            && preg_match('/^MS-[A-Z0-9]{6}$/', $reserved)
            && ! Test::where('unique_id', $reserved)->exists()) {
            return $reserved;
        }

        return Test::generateUniqueId();
    }

    /**
     * Boîtes du test, au hasard : b2c ou b2b strict selon `account_type`, mixte = ceil(limit/2) b2c
     * puis complété ; limit = test_size (T-036).
     */
    public function selectAccountsForTest(string $audienceType, int $limit): Collection
    {
        $accounts = collect();

        // Définir les providers selon le type d'audience
        $providersByType = [
            'b2c' => ['gmail', 'yahoo', 'outlook'],
            'b2b' => ['outlook', 'gmail'],
            'mixed' => ['gmail', 'outlook', 'yahoo'],
        ];

        $providers = $providersByType[$audienceType] ?? $providersByType['mixed'];

        if ($audienceType === 'b2c') {
            // Pour B2C, ne prendre que des comptes B2C
            $accounts = EmailAccount::where('is_active', true)
                ->where('account_type', 'b2c')
                ->whereIn('provider', $providers)
                ->inRandomOrder()
                ->limit($limit)
                ->get();
        } elseif ($audienceType === 'b2b') {
            // Pour B2B, ne prendre que des comptes B2B
            $accounts = EmailAccount::where('is_active', true)
                ->where('account_type', 'b2b')
                ->whereIn('provider', $providers)
                ->inRandomOrder()
                ->limit($limit)
                ->get();
        } else {
            // Pour mixed, prendre un mélange de B2C et B2B
            $b2cCount = ceil($limit / 2);
            $b2bCount = $limit - $b2cCount;

            $b2cAccounts = EmailAccount::where('is_active', true)
                ->where('account_type', 'b2c')
                ->whereIn('provider', $providers)
                ->inRandomOrder()
                ->limit($b2cCount)
                ->get();

            $b2bAccounts = EmailAccount::where('is_active', true)
                ->where('account_type', 'b2b')
                ->whereIn('provider', $providers)
                ->inRandomOrder()
                ->limit($b2bCount)
                ->get();

            $accounts = $b2cAccounts->merge($b2bAccounts);
        }

        // Si on n'a pas assez de comptes du type demandé, compléter avec d'autres comptes
        if ($accounts->count() < $limit) {
            $remaining = $limit - $accounts->count();

            // Pour B2C et B2B stricts, on ne complète qu'avec le même type
            if ($audienceType === 'b2c') {
                $additionalAccounts = EmailAccount::where('is_active', true)
                    ->where('account_type', 'b2c')
                    ->whereNotIn('id', $accounts->pluck('id'))
                    ->inRandomOrder()
                    ->limit($remaining)
                    ->get();
            } elseif ($audienceType === 'b2b') {
                $additionalAccounts = EmailAccount::where('is_active', true)
                    ->where('account_type', 'b2b')
                    ->whereNotIn('id', $accounts->pluck('id'))
                    ->inRandomOrder()
                    ->limit($remaining)
                    ->get();
            } else {
                // Pour mixed, on peut prendre n'importe quel type
                $additionalAccounts = EmailAccount::where('is_active', true)
                    ->whereNotIn('id', $accounts->pluck('id'))
                    ->inRandomOrder()
                    ->limit($remaining)
                    ->get();
            }

            $accounts = $accounts->merge($additionalAccounts);
        }

        return $accounts->take($limit);
    }
}
