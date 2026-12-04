<?php

namespace App\Services;

use App\Models\Test;
use Illuminate\Support\Collection;

/**
 * Calcule le score de conformité, la note et les recommandations d'un test
 * à partir des résultats d'authentification déjà collectés (SPF/DKIM/DMARC).
 */
class ComplianceScoreService
{
    /**
     * Répartition du score final.
     *
     * Le placement pèse plus lourd que l'authentification : c'est le fait
     * observé, ce que le visiteur est venu mesurer. L'authentification garde
     * un poids important car elle explique le placement et dit quoi corriger.
     */
    private const PLACEMENT_WEIGHT = 0.60;

    private const AUTH_WEIGHT = 0.40;

    /** Pondération des contrôles d'authentification, sur 100. */
    private const WEIGHTS = [
        'spf' => 35,
        'dkim' => 35,
        'dmarc' => 30,
    ];

    /**
     * Contrôles d'hygiène : ils nuancent la note sans pouvoir la faire basculer.
     */
    private const BONUS = [
        'reverse_dns' => 1.5,
        'bimi' => 1.5,
    ];

    /**
     * Crédit accordé à chaque issue, sur 100.
     *
     * Le spam conserve un crédit : le message est arrivé et reste récupérable,
     * ce qui n'est pas le cas d'un message jamais délivré.
     */
    private const PLACEMENT_CREDIT = [
        'inbox' => 100,
        'promotions' => 70,
        'updates' => 70,
        'forums' => 70,
        'social' => 70,
        'other' => 20,
        'spam' => 20,
    ];

    /** Un DMARC en p=none déclare ne rien appliquer : crédit plafonné. */
    private const DMARC_NONE_FACTOR = 0.70;

    /** Un SPF non strictement "pass" conserve un crédit partiel. */
    private const SPF_PARTIAL = ['softfail', 'neutral'];

    /**
     * @return array{score:int, grade:string, checks:array, recommendations:array, placement:array}
     */
    public function analyze(Test $test): array
    {
        $results = $test->results ?? collect();

        $checks = [
            'spf' => $this->evaluateSpf($results),
            'dkim' => $this->evaluateEnum($results, 'dkim_result'),
            'dmarc' => $this->evaluateEnum($results, 'dmarc_result'),
            'reverse_dns' => $this->evaluateBoolean($results, 'reverse_dns_valid'),
            'bimi' => $this->bimiCheck($test),
        ];

        // Sans aucun résultat exploitable, on ne présente pas un score trompeur.
        if ($results->isEmpty()) {
            return [
                'score' => null,
                'grade' => null,
                'checks' => $checks,
                'recommendations' => [],
                'placement' => $this->placement($results, $test),
                'providers' => $this->byProvider($test),
            ];
        }

        $auth = $this->authenticationScore($checks, $test);
        $placementScore = $this->placementScore($test);

        // Sans aucune des deux composantes, aucun score n'a de sens.
        if ($auth === null && $placementScore === null) {
            return [
                'score' => null,
                'grade' => null,
                'checks' => $checks,
                'recommendations' => [],
                'placement' => $this->placement($results, $test),
                'providers' => $this->byProvider($test),
            ];
        }

        // Si une composante manque, l'autre porte seule la note plutôt que
        // d'être diluée par un zéro qui n'a pas été mesuré.
        if ($auth === null) {
            $score = $placementScore;
        } elseif ($placementScore === null) {
            $score = $auth;
        } else {
            $score = self::PLACEMENT_WEIGHT * $placementScore + self::AUTH_WEIGHT * $auth;
        }

        $score = (int) max(0, min(100, round($score)));

        return [
            'score' => $score,
            'grade' => $this->grade($score),
            'auth_score' => $auth === null ? null : (int) round($auth),
            'placement_score' => $placementScore === null ? null : (int) round($placementScore),
            // Les composantes portent une note, comme le score global : deux
            // lettres se comparent d'un coup d'œil, deux nombres non.
            'auth_grade' => $auth === null ? null : $this->grade((int) round($auth)),
            'placement_grade' => $placementScore === null ? null : $this->grade((int) round($placementScore)),
            'checks' => $checks,
            'recommendations' => $this->pruneContradicted($this->recommendations($checks), $test),
            'placement' => $this->placement($results, $test),
            'providers' => $this->byProvider($test),
        ];
    }

    /**
     * Composante authentification, sur 100.
     *
     * Un contrôle sans donnée mesurée est exclu du calcul, dénominateur
     * compris : on ne pénalise pas ce qui n'a pas pu être vérifié.
     */
    private function authenticationScore(array $checks, Test $test): ?float
    {
        $earned = 0.0;
        $available = 0.0;

        foreach (self::WEIGHTS as $key => $weight) {
            if (($checks[$key]['total'] ?? 0) === 0) {
                continue;
            }

            $ratio = $checks[$key]['ratio'];

            // Un DMARC qui passe mais publie p=none ne protège rien : il ne
            // peut pas valoir autant qu'une politique réellement appliquée.
            if ($key === 'dmarc' && $this->dmarcPolicyIsNone($test)) {
                $ratio *= self::DMARC_NONE_FACTOR;
            }

            $available += $weight;
            $earned += $weight * $ratio;
        }

        if ($available <= 0) {
            return null;
        }

        $score = $earned / $available * 100;

        // Hygiène : un léger bonus, incapable de renverser la note.
        foreach (self::BONUS as $key => $points) {
            if (($checks[$key]['total'] ?? 0) > 0) {
                $score += $points * $checks[$key]['ratio'];
            }
        }

        return min(100, $score);
    }

    /**
     * Composante placement, sur 100.
     *
     * Moyennée par fournisseur et non par adresse : sinon un fournisseur
     * disposant de plusieurs boîtes pèserait mécaniquement plus lourd.
     */
    private function placementScore(Test $test): ?float
    {
        $finished = $test->isFinished();

        $scores = [];

        foreach ($test->emailAccounts->groupBy(fn ($a) => $a->getRealProvider()) as $accounts) {
            $credits = [];

            foreach ($accounts as $account) {
                $result = $test->results->firstWhere('email_account_id', $account->id);

                if ($result) {
                    $credits[] = self::PLACEMENT_CREDIT[$result->placement] ?? 20;

                    continue;
                }

                // Boîte injoignable au dernier relevé : on ne sait pas, ce n'est pas un échec (T-044)
                if (self::isUnavailable($account)) {
                    continue;
                }

                // Tant que le test tourne, une boîte muette n'est pas un échec.
                if ($finished) {
                    $credits[] = 0;
                }
            }

            if ($credits !== []) {
                $scores[] = array_sum($credits) / count($credits);
            }
        }

        return $scores === [] ? null : array_sum($scores) / count($scores);
    }

    /** La politique DMARC publiée vaut-elle p=none ? */
    private function dmarcPolicyIsNone(Test $test): bool
    {
        return ($test->domain_analysis['dmarc']['policy'] ?? null) === 'none';
    }

    /**
     * BIMI d'après l'analyse DNS du domaine : rien n'écrit `bimi_present`, dont le défaut `false`
     * faisait lire un échec sur chaque boîte et masquait le repli DNS du bonus (T-054).
     *
     * @return array{status:string, ratio:float, passed:int, total:int}
     */
    private function bimiCheck(Test $test): array
    {
        if (! isset($test->domain_analysis['bimi'])) {
            return ['status' => 'none', 'ratio' => 0.0, 'passed' => 0, 'total' => 0];
        }
        $published = $this->bimiIsPublished($test);

        return ['status' => $published ? 'pass' : 'fail', 'ratio' => $published ? 1.0 : 0.0, 'passed' => (int) $published, 'total' => 1];
    }

    private function bimiIsPublished(Test $test): bool
    {
        return ! empty($test->domain_analysis['bimi']['configured']);
    }

    /**
     * Écarte les recommandations que le diagnostic DNS dément.
     *
     * Les verdicts lus dans les en-têtes peuvent être incomplets. Quand le
     * DNS montre un mécanisme correctement publié, il fait foi : recommander de
     * le mettre en place serait faux et décrédibiliserait le reste — sauf si toutes les boîtes
     * ont rapporté un échec pour ce mécanisme.
     */
    private function pruneContradicted(array $recommendations, Test $test): array
    {
        $dns = $test->domain_analysis ?? [];

        if ($dns === []) {
            return $recommendations;
        }

        return array_values(array_filter($recommendations, function (array $reco) use ($dns) {
            $mechanism = $dns[$reco['key']] ?? null;

            if (! $mechanism) {
                return true;
            }

            // BIMI est déclaré publié par son propre indicateur.
            $published = $reco['key'] === 'bimi'
                ? ! empty($mechanism['configured'])
                : ! empty($mechanism['record']);

            if (! $published) {
                return true;
            }

            // Publié, mais toutes les boîtes ont rapporté un échec : l'enregistrement ne couvre pas
            // cet envoi, la recommandation reste (T-038). BIMI n'a pas de verdict fiable en en-tête.
            if ($reco['key'] !== 'bimi' && $reco['status'] === 'fail' && ($reco['failed'] ?? 0) > 0) {
                return true;
            }

            // Publié mais fautif : la recommandation garde tout son sens.
            $hasError = collect($mechanism['findings'] ?? [])
                ->contains(fn ($f) => ($f['level'] ?? '') === 'error');

            return $hasError;
        }));
    }

    /** SPF : "pass" vaut plein crédit, softfail/neutral la moitié. */
    private function evaluateSpf(Collection $results): array
    {
        $values = $results->pluck('spf_result')->filter()->values();
        if ($values->isEmpty()) {
            return ['status' => 'none', 'ratio' => 0.0, 'passed' => 0, 'total' => 0];
        }

        $passed = $values->filter(fn ($v) => $v === 'pass')->count();
        $partial = $values->filter(fn ($v) => in_array($v, self::SPF_PARTIAL, true))->count();
        $ratio = ($passed + $partial * 0.5) / $values->count();

        return [
            'status' => $passed === $values->count() ? 'pass' : ($passed > 0 || $partial > 0 ? 'partial' : 'fail'),
            'ratio' => $ratio,
            'passed' => $passed,
            'total' => $values->count(),
            // Échecs francs (pas none ni temperror) : seuls ils établissent qu'un enregistrement
            // publié ne couvre pas l'envoi (revue r12)
            'failed' => $values->filter(fn ($v) => in_array($v, ['fail', 'permerror'], true))->count(),
        ];
    }

    private function evaluateEnum(Collection $results, string $column): array
    {
        $values = $results->pluck($column)->filter()->values();
        if ($values->isEmpty()) {
            return ['status' => 'none', 'ratio' => 0.0, 'passed' => 0, 'total' => 0];
        }

        $passed = $values->filter(fn ($v) => $v === 'pass')->count();

        return [
            'status' => $passed === $values->count() ? 'pass' : ($passed > 0 ? 'partial' : 'fail'),
            'ratio' => $passed / $values->count(),
            'passed' => $passed,
            'total' => $values->count(),
            'failed' => $values->filter(fn ($v) => $v === 'fail')->count(),
        ];
    }

    private function evaluateBoolean(Collection $results, string $column): array
    {
        $values = $results->pluck($column)->filter(fn ($v) => $v !== null)->values();
        if ($values->isEmpty()) {
            return ['status' => 'none', 'ratio' => 0.0, 'passed' => 0, 'total' => 0];
        }

        $passed = $values->filter(fn ($v) => (bool) $v)->count();

        return [
            'status' => $passed === $values->count() ? 'pass' : ($passed > 0 ? 'partial' : 'fail'),
            'ratio' => $passed / $values->count(),
            'passed' => $passed,
            'total' => $values->count(),
        ];
    }

    private function grade(int $score): string
    {
        // Seuils abaissés : le placement entrant dans la note, un A doit
        // désormais signifier « bien configuré ET bien délivré ».
        return match (true) {
            $score >= 90 => 'A',
            $score >= 75 => 'B',
            $score >= 60 => 'C',
            $score >= 45 => 'D',
            default => 'F',
        };
    }

    /**
     * Placement agrégé par fournisseur. On ne montre pas le détail adresse par
     * adresse : ce qui intéresse l'expéditeur, c'est le comportement de Gmail
     * ou de Microsoft, pas celui d'une boîte en particulier.
     *
     * Chaque ligne porte son audience (b2c / b2b, d'après le type saisi sur
     * les boîtes) : le filtrage grand public et professionnel diffère, les
     * résultats sont donc présentés en deux groupes.
     *
     * @return array<int, array{provider:string, audience:string, total:int, received:int, inbox:int, spam:int, other:int, rate:int, placement:string}>
     */
    public function byProvider(Test $test): array
    {
        return $test->emailAccounts
            ->groupBy(fn ($account) => self::audienceOf($account).'|'.$account->getRealProvider())
            ->map(function ($accounts, $key) use ($test) {
                [$audience, $provider] = explode('|', $key, 2);
                $ids = $accounts->pluck('id');
                $rows = $test->results->whereIn('email_account_id', $ids);

                $inbox = $rows->whereIn('placement', Test::INBOX_PLACEMENTS)->count();
                $spam = $rows->where('placement', 'spam')->count();
                $other = $rows->count() - $inbox - $spam;
                $unavailable = $accounts->filter(fn ($account) => self::isUnavailable($account)
                    && ! $rows->contains('email_account_id', $account->id))->count();
                // Une boîte injoignable n'entre pas dans le taux (T-044)
                $total = $accounts->count() - $unavailable;

                // Le taux se rapporte à toutes les boîtes du fournisseur : une
                // adresse restée muette compte comme un échec de placement.
                $rate = $total > 0 ? (int) round($inbox / $total * 100) : 0;

                return [
                    'provider' => $provider,
                    'audience' => $audience,
                    'total' => $total,
                    'unavailable' => $unavailable,
                    'received' => $rows->count(),
                    'inbox' => $inbox,
                    'spam' => $spam,
                    'other' => $other,
                    'rate' => $rate,
                    'placement' => match (true) {
                        $rows->isEmpty() && $total === 0 => 'unavailable',
                        $rows->isEmpty() => 'missing',
                        $inbox >= max($spam, $other) => 'inbox',
                        $spam >= $other => 'spam',
                        default => 'other',
                    },
                ];
            })
            ->sortByDesc('rate')
            ->values()
            ->all();
    }

    /** Audience d'une boîte ; à défaut de type saisi, grand public. */
    public static function audienceOf($account): string
    {
        return $account->account_type === 'b2b' ? 'b2b' : 'b2c';
    }

    /** Répartition du placement, et décompte des boîtes ayant reçu. */
    private function placement(Collection $results, Test $test): array
    {
        return self::placementCounts($results, $test->emailAccounts->count(), self::unavailableCount($test));
    }

    /**
     * Boîte dont le dernier relevé a échoué (pivot `check_error`) et qui n'a rien reçu : on ignore
     * où l'email a atterri, elle sort des dénominateurs au lieu de compter comme non délivrée (T-044).
     */
    public static function isUnavailable($account): bool
    {
        return ! empty($account->pivot?->check_error) && ! $account->pivot?->email_received;
    }

    public static function unavailableCount(Test $test): int
    {
        return $test->emailAccounts->filter(fn ($account) => self::isUnavailable($account)
            && ! $test->results->contains('email_account_id', $account->id))->count();
    }

    /**
     * Clé du constat sous la note : il désigne ce qui la tire vers le bas. Tout reçu mais une part en
     * onglets (comptés 70 % par la note) a son propre constat, au lieu d'un « seules N sur N »
     * contradictoire (revue r13).
     */
    public static function verdictKey(array $analysis, array $placement): string
    {
        $auth = $analysis['auth_score'] ?? null;
        $place = $analysis['placement_score'] ?? null;
        $good = 75;

        return match (true) {
            ($analysis['score'] ?? null) === null => 'verdict_no_data',
            $auth === null || $place === null => 'verdict_partial',
            $auth >= $good && $place >= $good => 'verdict_all_good',
            $auth >= $good && $placement['inbox'] >= $placement['total'] && ($placement['tabs'] ?? 0) > 0 => 'verdict_placement_tabs',
            $auth >= $good => 'verdict_placement_weak',
            $place >= $good => 'verdict_auth_weak',
            default => 'verdict_both_weak',
        };
    }

    /**
     * Décompte unique du placement (T-040) : `inbox` compte la boîte principale et les onglets
     * (Test::INBOX_PLACEMENTS), `tabs` la part des onglets, `spam_rate` rapporte le spam à toutes les
     * boîtes du test, comme la page publique, et non aux seuls emails reçus.
     *
     * `total` exclut les boîtes injoignables (`unavailable`), comptées à part (T-044).
     *
     * @return array{inbox:int, tabs:int, spam:int, other:int, received:int, total:int, unavailable:int, missing:int, spam_rate:float}
     */
    public static function placementCounts(Collection $results, int $boxes, int $unavailable = 0): array
    {
        $total = max(0, $boxes - $unavailable);
        $received = $results->count();
        $inbox = $results->whereIn('placement', Test::INBOX_PLACEMENTS)->count();
        $spam = $results->where('placement', 'spam')->count();

        return [
            'inbox' => $inbox,
            'tabs' => $inbox - $results->where('placement', 'inbox')->count(),
            'spam' => $spam,
            'other' => max(0, $received - $inbox - $spam),
            'received' => $received,
            'total' => $total,
            'unavailable' => $unavailable,
            'missing' => max(0, $total - $received),
            'spam_rate' => $total > 0 ? $spam / $total * 100 : 0.0,
        ];
    }

    /**
     * Recommandations ordonnées par gravité. Les clés de traduction vivent
     * dans messages.recommendations.* afin de rester bilingues.
     */
    private function recommendations(array $checks): array
    {
        $catalog = [
            'dmarc' => 'critical',
            'dkim' => 'high',
            'spf' => 'high',
            'reverse_dns' => 'medium',
            'bimi' => 'info',
        ];

        $out = [];
        foreach ($catalog as $key => $priority) {
            // Rien à recommander si le contrôle passe, ou s'il n'a pas pu être mesuré.
            if ($checks[$key]['status'] === 'pass' || $checks[$key]['total'] === 0) {
                continue;
            }
            $out[] = [
                'key' => $key,
                'priority' => $priority,
                'status' => $checks[$key]['status'],
                'failed' => $checks[$key]['failed'] ?? 0,
                'title' => __("messages.recommendations.{$key}_title"),
                'description' => __("messages.recommendations.{$key}_desc"),
            ];
        }

        $order = ['critical' => 0, 'high' => 1, 'medium' => 2, 'info' => 3];
        usort($out, fn ($a, $b) => $order[$a['priority']] <=> $order[$b['priority']]);

        return $out;
    }
}
