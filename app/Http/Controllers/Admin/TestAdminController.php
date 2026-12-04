<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\AnalyzeSendingDomainJob;
use App\Models\AdminUser;
use App\Models\Test;
use App\Models\TestResult;
use App\Services\ComplianceScoreService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TestAdminController extends Controller
{
    public function index(Request $request)
    {
        // Récupérer la période depuis la requête, la session ou la préférence utilisateur
        $user = auth('admin')->user();

        // Même période que le tableau de bord, bornée aux valeurs du menu (T-049)
        $period = AdminUser::resolvePeriod($request, $user);

        $period = (int) $period;
        $periodStart = now()->subDays($period)->startOfDay();

        // Vérifier si on doit afficher l'historique
        $showHistory = $request->get('history', false);

        // Colonnes utiles seulement, boîtes comptées sans être chargées (T-049)
        $query = Test::with(['receivedEmails' => fn ($q) => $q->select(['id', 'test_id', 'placement', 'spf_result', 'dkim_result', 'dmarc_result'])])
            ->withCount(['emailAccounts', 'emailAccounts as unavailable_count' => fn ($q) => $q
                // Boîtes injoignables, hors du dénominateur comme sur la page publique (revue r14)
                // même définition que ComplianceScoreService::isUnavailable : erreur non vide, rien reçu (revue r15)
                ->whereNotNull('test_email_accounts.check_error')->where('test_email_accounts.check_error', '!=', '')
                ->where('test_email_accounts.email_received', false)]);

        // Appliquer le filtre de période global
        $query->where('created_at', '>=', $periodStart);

        // Filtres additionnels
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('unique_id', 'like', '%'.$request->search.'%')
                    ->orWhere('visitor_email', 'like', '%'.$request->search.'%');
            });
        }

        $tests = $query->orderBy('created_at', 'desc')
            ->paginate(20)
            ->withQueryString();

        // Enrichir les données pour l'affichage
        $tests->getCollection()->transform(function ($test) {
            $receivedEmails = $test->receivedEmails;
            $totalAccounts = $test->email_accounts_count;

            // Stats d'authentification tirées des résultats déjà chargés, pas d'une requête par test
            $authScore = null; // null = pas de données
            if ($receivedEmails->isNotEmpty()) {
                $passes = $receivedEmails->where('spf_result', 'pass')->count()
                    + $receivedEmails->where('dkim_result', 'pass')->count()
                    + $receivedEmails->where('dmarc_result', 'pass')->count();
                $authScore = round($passes / ($receivedEmails->count() * 3) * 100);
            }

            return (object) [
                'id' => $test->id,
                'unique_id' => $test->unique_id,
                'visitor_email' => $test->visitor_email,
                'audience_type' => $test->audience_type,
                'marketing_consent' => $test->marketing_consent,
                'marketing_consent_at' => $test->marketing_consent_at,
                'status' => $test->status,
                'created_at' => $test->created_at,
                'total_accounts' => $totalAccounts,
                'received_count' => $receivedEmails->count(),
                'inbox_count' => $receivedEmails->whereIn('placement', Test::getInboxPlacements())->count(),
                'spam_count' => $receivedEmails->where('placement', 'spam')->count(),
                'completion_rate' => $totalAccounts > 0 ? round(($receivedEmails->count() / $totalAccounts) * 100, 1) : 0,
                'auth_score' => $authScore,
                'has_auth_issues' => $authScore !== null && $authScore < 70,
                // Même règle que la page publique et l'alerte Slack : spam sur les boîtes joignables (revues r13, r14)
                'spam_rate' => (int) round(ComplianceScoreService::placementCounts($receivedEmails, $totalAccounts, (int) $test->unavailable_count)['spam_rate']),
            ];
        });

        // Statistiques pour les filtres basées sur la période
        $statusCounts = Test::where('created_at', '>=', $periodStart)
            ->select('status', DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();

        // Garantir que tous les statuts sont présents
        $statusCounts = array_merge([
            'pending' => 0,
            'in_progress' => 0,
            'completed' => 0,
            'cancelled' => 0,
            'timeout' => 0,
        ], $statusCounts);

        // Statistiques des tests - Combinaison intelligente historique + live
        if ($period == 1) {
            $historyStats = null;
            // Dernières 24h : afficher par heure (données live uniquement)
            $testsPerHour = Test::where('created_at', '>=', now()->subHours(24))
                ->select(
                    DB::raw('EXTRACT(HOUR FROM created_at) as hour'),
                    DB::raw('count(*) as total'),
                    DB::raw("SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending"),
                    DB::raw("SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) as in_progress"),
                    DB::raw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed"),
                    DB::raw("SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled"),
                    DB::raw("SUM(CASE WHEN status = 'timeout' THEN 1 ELSE 0 END) as timeout")
                )
                ->groupBy(DB::raw('EXTRACT(HOUR FROM created_at)'))
                ->orderBy('hour')
                ->get()
                ->map(function ($item) {
                    $total = $item->total;

                    return [
                        'hour' => $item->hour,
                        'label' => $item->hour.'h',
                        'total' => $total,
                        'pending_percent' => $total > 0 ? round(($item->pending / $total) * 100, 1) : 0,
                        'progress_percent' => $total > 0 ? round(($item->in_progress / $total) * 100, 1) : 0,
                        'completed_percent' => $total > 0 ? round(($item->completed / $total) * 100, 1) : 0,
                        'cancelled_percent' => $total > 0 ? round(($item->cancelled / $total) * 100, 1) : 0,
                        'timeout_percent' => $total > 0 ? round(($item->timeout / $total) * 100, 1) : 0,
                    ];
                });
        } else {
            // Plus de 24h : Combiner historique + données live
            $retentionDays = config('mailsoar.test_retention_days', 7);
            $retentionCutoff = now()->subDays($retentionDays)->startOfDay();

            // 1. Récupérer les données historiques pour les dates > retention
            $historicalData = [];
            if ($periodStart < $retentionCutoff) {
                $historicalData = DB::table('test_metrics_history')
                    ->where('metric_date', '>=', $periodStart->format('Y-m-d'))
                    ->where('metric_date', '<', $retentionCutoff->format('Y-m-d'))
                    ->select(
                        'metric_date as date',
                        'total_tests as total',
                        'pending_tests as pending',
                        'in_progress_tests as in_progress',
                        'completed_tests as completed',
                        'timeout_tests as timeout'
                    )
                    ->get()
                    ->keyBy('date');
            }

            // 2. Récupérer les données live pour les dates récentes
            $liveData = Test::where('created_at', '>=', max($periodStart, $retentionCutoff))
                ->select(
                    DB::raw('created_at::date as date'),
                    DB::raw('count(*) as total'),
                    DB::raw("SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending"),
                    DB::raw("SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) as in_progress"),
                    DB::raw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed"),
                    DB::raw("SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled"),
                    DB::raw("SUM(CASE WHEN status = 'timeout' THEN 1 ELSE 0 END) as timeout")
                )
                ->groupBy(DB::raw('created_at::date'))
                ->get()
                ->keyBy('date');

            // 3. Fusionner les données
            $allDates = collect($historicalData)->merge($liveData)->sortKeys();

            $testsPerHour = $allDates->map(function ($item) {
                $total = $item->total ?? 0;
                $cancelled = $item->cancelled ?? 0; // Peut être null dans l'historique

                return [
                    'hour' => 0,
                    'label' => Carbon::parse($item->date)->format('M d'),
                    'total' => $total,
                    'pending_percent' => $total > 0 ? round(($item->pending / $total) * 100, 1) : 0,
                    'progress_percent' => $total > 0 ? round((($item->{'in-progress'} ?? $item->in_progress) / $total) * 100, 1) : 0,
                    'completed_percent' => $total > 0 ? round(($item->completed / $total) * 100, 1) : 0,
                    'cancelled_percent' => $total > 0 ? round(($cancelled / $total) * 100, 1) : 0,
                    'timeout_percent' => $total > 0 ? round(($item->timeout / $total) * 100, 1) : 0,
                ];
            })->values();

            // Stats pour l'affichage
            if ($showHistory) {
                // Mode historique complet
                $historyStats = DB::table('test_metrics_history')
                    ->where('metric_date', '>=', $periodStart->format('Y-m-d'))
                    ->select(
                        DB::raw('SUM(total_tests) as total_tests'),
                        DB::raw('SUM(completed_tests) as completed_tests'),
                        DB::raw('SUM(pending_tests) as pending_tests'),
                        DB::raw('SUM(in_progress_tests) as in_progress_tests'),
                        DB::raw('SUM(timeout_tests) as timeout_tests'),
                        DB::raw('AVG(inbox_rate) as avg_inbox_rate'),
                        DB::raw('AVG(spam_rate) as avg_spam_rate')
                    )
                    ->first();
            } else {
                $historyStats = null;
            }
        }

        // Top 10 des visiteurs avec problèmes (leads potentiels)
        $topVisitors = Test::where('created_at', '>=', $periodStart)
            ->select(
                'visitor_email',
                DB::raw('count(*) as test_count'),
                DB::raw('MAX(created_at) as last_test'),
                DB::raw('AVG(received_emails) as avg_received'),
                DB::raw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed_tests")
            )
            ->groupBy('visitor_email')
            ->orderByDesc('test_count')
            ->limit(10)
            ->get();

        // Spam et authentification des tests terminés de ces visiteurs : une requête agrégée au lieu
        // de trois par visiteur (T-049)
        $visitorStats = TestResult::join('tests', 'tests.id', '=', 'test_results.test_id')
            ->whereIn('tests.visitor_email', $topVisitors->pluck('visitor_email'))
            ->where('tests.created_at', '>=', $periodStart)
            ->where('tests.status', 'completed')
            ->groupBy('tests.visitor_email')
            ->select(
                'tests.visitor_email',
                DB::raw('COUNT(*) as total'),
                DB::raw("SUM(CASE WHEN test_results.placement = 'spam' THEN 1 ELSE 0 END) as spam_count"),
                DB::raw("AVG(CASE WHEN test_results.spf_result = 'pass' THEN 100 ELSE 0 END) as spf_score"),
                DB::raw("AVG(CASE WHEN test_results.dkim_result = 'pass' THEN 100 ELSE 0 END) as dkim_score"),
                DB::raw("AVG(CASE WHEN test_results.dmarc_result = 'pass' THEN 100 ELSE 0 END) as dmarc_score")
            )
            ->get()
            ->keyBy('visitor_email');

        $topVisitors = $topVisitors
            ->map(function ($visitor) use ($visitorStats) {
                $stats = $visitorStats->get($visitor->visitor_email);

                $spamRate = $stats && $stats->total > 0
                    ? round(($stats->spam_count / $stats->total) * 100)
                    : 0;

                $authScore = $stats && $stats->spf_score !== null
                    ? round(($stats->spf_score + $stats->dkim_score + $stats->dmarc_score) / 3)
                    : null;

                return [
                    'email' => $visitor->visitor_email,
                    'test_count' => $visitor->test_count,
                    'last_test' => $visitor->last_test,
                    'spam_rate' => $spamRate,
                    'auth_score' => $authScore,
                    'has_issues' => $spamRate > 30 || ($authScore !== null && $authScore < 70),
                    'issue_type' => $spamRate > 30 ? 'spam' : (($authScore !== null && $authScore < 70) ? 'auth' : null),
                ];
            });

        return view('admin.tests.index', compact(
            'tests',
            'statusCounts',
            'testsPerHour',
            'topVisitors',
            'period',
            'showHistory',
            'historyStats'
        ));
    }

    public function show(Test $test)
    {
        // `results` (et non son alias receivedEmails) : unavailableCount() le lit, sans quoi il rechargeait
        // tous les résultats, en-têtes bruts compris. Boîtes non supprimées, comme la liste et la page
        // publique (revue r15).
        $test->load(['results' => fn ($q) => $q->select(['id', 'test_id', 'email_account_id', 'from_email', 'subject',
            'folder_name', 'placement', 'spf_result', 'dkim_result', 'dmarc_result', 'created_at']),
            'emailAccounts' => fn ($q) => $q->with('emailProvider')->orderBy('email_accounts.provider')]);
        // Résultats des seules boîtes affichées : ceux d'une boîte supprimée faisaient dépasser Reçus
        // le nombre de boîtes (revue r16)
        $test->setRelation('results', $test->results->whereIn('email_account_id', $test->emailAccounts->modelKeys())->values());
        $test->setRelation('receivedEmails', $test->results);
        $results = $test->results->keyBy('email_account_id');
        // Fournisseur calculé une fois par boîte, pour les totaux et pour la ligne
        $providers = $test->emailAccounts->mapWithKeys(fn ($account) => [$account->id => $account->getRealProvider()]);
        $unavailable = ComplianceScoreService::unavailableCount($test);

        // Vue absente depuis toujours : la page, liée par Slack, HubSpot et le tableau de bord, levait une
        // 500 (revue r14). Tout est calculé sur les résultats déjà chargés.
        $stats = [
            'total_accounts' => $test->emailAccounts->count(),
            'received_count' => $results->count(),
            'unavailable_count' => $unavailable,
            'pending_count' => max(0, $test->emailAccounts->count() - $results->count() - $unavailable),
        ] + ComplianceScoreService::placementCounts($test->receivedEmails, $test->emailAccounts->count(), $unavailable);

        $providerStats = $test->emailAccounts->groupBy(fn ($account) => $providers[$account->id])
            ->map(fn ($accounts) => [
                'total' => $accounts->count(),
                'inbox' => $accounts->filter(fn ($a) => in_array($results->get($a->id)?->placement, Test::INBOX_PLACEMENTS, true))->count(),
                'spam' => $accounts->filter(fn ($a) => $results->get($a->id)?->placement === 'spam')->count(),
            ])->sortKeys();

        $authStats = collect(['spf', 'dkim', 'dmarc'])->mapWithKeys(fn ($check) => [
            $check => $test->receivedEmails->countBy(fn ($r) => $r->{$check.'_result'} ?: 'none')->sortDesc()->all(),
        ]);

        return view('admin.tests.show', compact('test', 'results', 'providers', 'stats', 'providerStats', 'authStats'));
    }

    public function destroy(Test $test)
    {
        $test->delete();

        return redirect()->route('admin.tests.index')
            ->with('success', 'Test supprimé avec succès');
    }

    /**
     * Force recheck of a test
     */
    public function forceRecheck(Test $test)
    {
        // Permettre la re-vérification de tous les tests (même completed)
        // pour permettre de trouver des emails manqués
        if ($test->status === 'cancelled') {
            return redirect()->route('admin.tests.index')
                ->with('error', 'Ce test a été annulé et ne peut pas être re-vérifié.');
        }

        try {
            // Déterminer si on doit effacer les résultats existants
            $clearExisting = request()->get('clear', false);

            if ($clearExisting) {
                // Re-vérification complète : effacer tous les résultats

                // 1. Supprimer tous les test results
                TestResult::where('test_id', $test->id)->delete();

                // 2. Réinitialiser le compteur
                $test->received_emails = 0;

                // 3. Réinitialiser la table pivot
                DB::table('test_email_accounts')
                    ->where('test_id', $test->id)
                    ->update([
                        'email_received' => false,
                        'received_at' => null,
                        'last_checked_at' => null,
                    ]);

                $message = "La re-vérification complète du test #{$test->unique_id} a été lancée (résultats existants effacés).";
            } else {
                // Re-vérification simple : garder les résultats existants

                // Juste réinitialiser last_checked_at pour forcer une nouvelle vérification
                DB::table('test_email_accounts')
                    ->where('test_id', $test->id)
                    ->where('email_received', false) // Seulement pour les non-reçus
                    ->update([
                        'last_checked_at' => null,
                    ]);

                $message = "La re-vérification du test #{$test->unique_id} a été lancée (recherche des emails manquants).";
            }

            // Mettre à jour le statut du test
            $test->status = 'in_progress';
            // Même délai qu'un test neuf (T-054)
            $test->timeout_at = now()->addMinutes((int) config('mailsoar.email_check_timeout_minutes', 30));
            // Analyse de domaine close sans données (échec) : rouverte, et relancée après l'effacement
            // éventuel des résultats ; sans résultat, le prochain email reçu la relancera (revues r16, r17)
            $reopenAnalysis = $test->domain_analyzed_at !== null && $test->domain_analysis === null;
            if ($reopenAnalysis) {
                $test->domain_analyzed_at = null;
            }
            $test->save();
            if ($reopenAnalysis) {
                AnalyzeSendingDomainJob::dispatch($test->id);
            }

            // Les jobs ProcessEmailAddressJob vont automatiquement traiter ce test
            // car il est maintenant in_progress avec un timeout_at dans le futur

            return redirect()->route('admin.tests.index')
                ->with('success', $message)
                ->with('info', 'Le test sera traité automatiquement dans les prochaines minutes.');
        } catch (\Exception $e) {
            return redirect()->route('admin.tests.index')
                ->with('error', 'Erreur lors de la re-vérification: '.$e->getMessage());
        }
    }

    /**
     * Annule un test ouvert : en attente ou en cours, comme l'annulation publique. Un test passe en
     * cours dès le premier email (e0ff9e3) : réservée à « pending », elle ne servait presque plus (revue r15).
     */
    public function cancel(Test $test)
    {
        if (! in_array($test->status, Test::OPEN_STATUSES, true)) {
            return redirect()->route('admin.tests.index')
                ->with('error', 'Seuls les tests en attente ou en cours peuvent être annulés.');
        }

        try {
            // Sous verrou, statut relu : un test terminé au même instant par syncReceivedAndComplete
            // n'est pas écrasé (revue r16)
            $cancelled = DB::transaction(function () use ($test) {
                $current = Test::whereKey($test->getKey())->lockForUpdate()->value('status');
                if (! in_array($current, Test::OPEN_STATUSES, true)) {
                    return false;
                }
                $test->forceFill(['status' => 'cancelled'])->save();

                return true;
            });
            if (! $cancelled) {
                return redirect()->route('admin.tests.index')
                    ->with('error', "Le test #{$test->unique_id} vient de se terminer : il n'a pas été annulé.");
            }

            return redirect()->route('admin.tests.index')
                ->with('success', "Le test #{$test->unique_id} a été annulé.");
        } catch (\Exception $e) {
            return redirect()->route('admin.tests.index')
                ->with('error', 'Erreur lors de l\'annulation: '.$e->getMessage());
        }
    }
}
