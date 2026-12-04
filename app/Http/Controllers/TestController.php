<?php

namespace App\Http\Controllers;

use App\Exceptions\NoAccountsAvailableException;
use App\Helpers\EmailHelper;
use App\Mail\VerificationCodeMail;
use App\Models\EmailAccount;
use App\Models\EmailVerification;
use App\Models\MarketingConsent;
use App\Models\Test;
use App\Models\TrustedDevice;
use App\Models\UserPreference;
use App\Models\VerificationRateLimit;
use App\Rules\ValidEmailProvider;
use App\Services\ComplianceScoreService;
use App\Services\PublicTestPreview;
use App\Services\TestService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Jenssegers\Agent\Agent;

class TestController extends Controller
{
    protected $testService;

    /** Codes faux tolérés par adresse et par IP, par quart d'heure (T-008, T-062). */
    private const MAX_CODE_ATTEMPTS = 5;

    /** Codes faux pour une adresse, toutes IP confondues, avant annulation du code en attente (T-062). */
    private const MAX_CODE_ATTEMPTS_PER_DAY = 20;

    /** @return array{0: string, 1: string} clé adresse+IP (15 min), clé adresse seule (24 h) */
    private static function codeAttemptKeys(string $email, ?string $ip): array
    {
        $address = sha1(strtolower(trim($email)));

        return ['verify-code:'.$address.':'.sha1((string) $ip), 'verify-code-address:'.$address];
    }

    public function __construct(TestService $testService)
    {
        $this->testService = $testService;
    }

    /**
     * Afficher le formulaire de création de test
     */
    public function create(Request $request)
    {
        // Gérer le changement de langue
        if ($request->has('lang')) {
            $language = in_array($request->lang, ['fr', 'en']) ? $request->lang : 'fr';
            session(['language' => $language]);
            app()->setLocale($language);
        } else {
            // Utiliser la langue de session ou détecter depuis le navigateur
            $language = session('language', $this->detectLanguage($request));
            app()->setLocale($language);
        }

        // Le parcours de création est désormais intégré à la page d'accueil.
        // On conserve la route pour ne pas casser les liens existants.
        return redirect()->route('home', ['lang' => app()->getLocale()]);
    }

    /**
     * Check rate limits for an email
     */
    public function checkLimits(Request $request)
    {
        $email = $request->input('email');

        if (! $email || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json([
                'valid' => false,
                'message' => 'Invalid email',
            ]);
        }

        $remaining = VerificationRateLimit::getRemaining('email', EmailHelper::normalize($email));
        $limit = config('mailsoar.rate_limit_per_email', 50);

        return response()->json([
            'valid' => true,
            'remaining' => $remaining,
            'limit' => $limit,
            'percentage' => round(($remaining / $limit) * 100),
        ]);
    }

    /**
     * Créer un nouveau test (formulaire POST)
     */
    public function store(Request $request)
    {
        if ($request->ajax()) {
            // Ni adresse ni IP : le domaine suffit à suivre l'activité (T-033)
            Log::info('[TEST_CREATE] Store method started', [
                'email_domain' => substr(strrchr((string) $request->input('visitor_email'), '@') ?: '', 1),
            ]);

            // reCAPTCHA en premier : obligatoire dès qu'il est configuré. Omettre le champ ne doit
            // plus suffire à passer (T-009).
            if ($this->recaptchaRequired()) {
                $recaptchaToken = $request->input('g-recaptcha-response');
                $recaptchaResponse = is_string($recaptchaToken) && $recaptchaToken !== ''
                    ? $this->verifyRecaptcha($recaptchaToken)
                    : ['success' => false];
                if (! ($recaptchaResponse['success'] ?? false) || ($recaptchaResponse['score'] ?? 0) < 0.5) {
                    Log::warning('[TEST_CREATE] reCAPTCHA failed');

                    return response()->json([
                        'success' => false,
                        'message' => __('messages.verification.recaptcha_failed'),
                        'error_code' => 'RECAPTCHA_FAILED',
                    ], 200);
                }
            }

            $email = $request->input('visitor_email');
            $normalizedEmail = $email ? EmailHelper::normalize($email) : null;
            $ip = $request->ip();

            // Vérifier si l'IP est bloquée
            if (EmailHelper::isIpBlocked($ip)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Access denied from this IP address.',
                    'error_code' => 'IP_BLOCKED',
                ], 200);
            }

            if ($normalizedEmail) {
                $emailRemaining = VerificationRateLimit::getRemaining('email', $normalizedEmail);

                if ($emailRemaining === 0) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Daily limit reached for this email. Please try again tomorrow or use a different email.',
                        'rate_limit' => [
                            'allowed' => false,
                            'remaining' => 0,
                            'limit' => config('mailsoar.rate_limit_per_email', 50),
                        ],
                        'error_code' => 'RATE_LIMIT_EXCEEDED',
                        'is_rate_limited' => true,
                    ], 200);
                }
            }

            $ipRemaining = VerificationRateLimit::getRemaining('ip', $ip);

            if ($ipRemaining === 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Daily limit reached for this IP address. Please try again tomorrow.',
                    'rate_limit' => [
                        'allowed' => false,
                        'remaining' => 0,
                        'limit' => config('mailsoar.rate_limit_per_ip', 100),
                    ],
                    'error_code' => 'RATE_LIMIT_EXCEEDED',
                    'is_rate_limited' => true,
                ], 200);
            }

            $validator = Validator::make($request->all(), [
                'visitor_email' => ['required', 'email', 'max:255', new ValidEmailProvider],
                'audience_type' => 'required|in:b2c,b2b,mixed',
                'marketing_consent' => 'nullable|boolean',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                    'message' => 'Please check your input and try again.',
                    'error_code' => 'VALIDATION_ERROR',
                ], 200);
            }

            $email = $request->input('visitor_email');

            // Domaine ou serveurs MX bloqués : après les quotas et la validation, la résolution MX
            // d'un domaine choisi par le visiteur ne précède plus aucun contrôle (revue r19)
            if (EmailHelper::isBlocked($email)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This email domain is not allowed.',
                    'error_code' => 'DOMAIN_BLOCKED',
                ], 200);
            }
            $audienceType = $request->input('audience_type');

            if (strlen($ip) > 255) {
                $ips = explode(',', $ip);
                $ip = trim($ips[0]);
                if (strlen($ip) > 255) {
                    $ip = substr($ip, 0, 255);
                }
            }

            // Le quota se compte sur l'adresse normalisée (alias + et points Gmail compris) et ne
            // se consomme qu'une fois le test créé (T-035). Déjà calculée plus haut quand l'adresse
            // était fournie (T-062).
            $normalizedEmail ??= EmailHelper::normalize($email);

            try {
                Log::info('[TEST_CREATE] Checking email accounts');
                $accountCount = EmailAccount::where('is_active', true)->count();

                if ($accountCount === 0) {
                    // Une seule réponse NO_ACCOUNTS_AVAILABLE, celle du catch ci-dessous (T-066)
                    throw new NoAccountsAvailableException('Aucune boîte active');
                }

                Log::info('[TEST_CREATE] Creating test', ['accounts' => $accountCount]);
                $preview = app(PublicTestPreview::class);

                $test = $this->testService->createTest([
                    'visitor_email' => $email,
                    'visitor_ip' => $ip,
                    'audience_type' => $audienceType,
                    'marketing_consent' => $request->boolean('marketing_consent'),
                    // Propriétaire vérifié : même contrôle que les pages « mes tests » (12 h,
                    // navigateur, appareil encore actif), pas la seule adresse en session
                    // (revue de b655499)
                    'verified_owner' => $request->boolean('marketing_consent') && ($owner = $this->verifiedAddress()) !== null
                        && mb_strtolower($owner) === mb_strtolower($email),
                    'test_size' => min(config('mailsoar.default_test_size', 25), $accountCount),
                    // Identifiant déjà montré au visiteur, qui l'a inséré dans son email
                    'unique_id' => session('reserved_test_id'),
                    // Boîtes montrées sur la page, pour l'audience qu'elle utilise (T-063)
                    'account_ids' => $audienceType === 'mixed' ? $preview->reservedAccountIds() : [],
                ]);
                $preview->release();
                VerificationRateLimit::record('email', $normalizedEmail);
                VerificationRateLimit::record('ip', $ip);
                // La session qui crée le test en est propriétaire (annulation, adresse affichée)
                session()->push('owned_tests', $test->unique_id);
                Log::info('[TEST_CREATE] Test created successfully', ['test_id' => $test->unique_id]);

                $seedEmails = $test->emailAccounts->map(function ($account) {
                    return [
                        'email' => $account->email,
                        'provider' => $account->getRealProvider(),
                        'type' => $account->account_type ?? 'mixed',
                    ];
                })->toArray();

                return response()->json([
                    'success' => true,
                    'test_id' => $test->unique_id,
                    'seed_emails' => $seedEmails,
                    'timeout_minutes' => config('mailsoar.email_check_timeout_minutes', 30),
                    'message' => 'Test created successfully!',
                ]);
            } catch (NoAccountsAvailableException $e) {
                Log::error('[TEST_CREATE] No accounts available', ['audience' => $audienceType, 'reason' => $e->getMessage()]);

                return response()->json([
                    'success' => false,
                    'message' => 'No email accounts available for testing. Please contact support.',
                    'error_code' => 'NO_ACCOUNTS_AVAILABLE',
                ], 200);
            } catch (\Exception $e) {
                // Adresses masquées : un message peut citer la valeur insérée (revue r13). Une erreur SQL
                // cite toutes les valeurs liées, IP comprise, et Postgres les répète dans DETAIL : seuls
                // le SQLSTATE et la première ligne de l'erreur sont gardés (revue r14)
                $error = $e instanceof QueryException
                    // toute chaîne entre guillemets masquée (valeur refusée, quelle que soit sa place), sauf
                    // le nom qui suit column/constraint/relation/table/index/type (revues r15 à r17)
                    ? $e->getCode().' '.preg_replace('/(?<!column |constraint |relation |table |index |type )"[^"]*"/', '"…"',
                        (string) strtok((string) ($e->errorInfo[2] ?? ''), "\n"))
                    : $e->getMessage();
                Log::error('[TEST_CREATE] Test creation failed', [
                    'exception' => get_class($e),
                    'error' => preg_replace('/[^\s"\'(),<>]+@[^\s"\'(),<>]+/', '[email]', $error),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);

                // Le détail reste dans le journal : le visiteur anonyme n'en voit rien (T-030).
                return response()->json([
                    'success' => false,
                    'message' => 'The test could not be created. Please try again in a few minutes.',
                    'error_code' => 'TEST_CREATION_ERROR',
                ], 200);
            }
        }

        $test = Test::where('unique_id', $request->input('test_id'))->first();
        if (! $test) {
            return redirect()->route('test.create')->with('error', 'Test not found.');
        }

        return redirect()->route('test.results', $test->unique_id);
    }

    /**
     * Afficher les instructions du test
     */
    public function instructions(Request $request, $uniqueId)
    {
        // Gérer le changement de langue
        if ($request->has('lang')) {
            $language = in_array($request->lang, ['fr', 'en']) ? $request->lang : 'fr';
            session(['language' => $language]);
            app()->setLocale($language);
        } else {
            $language = session('language', $this->detectLanguage($request));
            app()->setLocale($language);
        }

        $test = Test::where('unique_id', $uniqueId)
            ->with(['emailAccounts'])
            ->firstOrFail();

        return view('test.instructions', compact('test'));
    }

    /**
     * Afficher les résultats du test
     */
    /**
     * Page de suivi d'un test, à son URL propre (/MS-XXXXXX).
     * Affiche l'attente tant que le test tourne, puis les résultats.
     * L'actualisation ne perd rien : tout est rendu côté serveur.
     */
    public function track(Request $request, $trackingId)
    {
        if ($request->has('lang')) {
            $language = in_array($request->lang, ['fr', 'en']) ? $request->lang : 'fr';
            session(['language' => $language]);
            app()->setLocale($language);
        } else {
            app()->setLocale(session('language', $this->detectLanguage($request)));
        }

        return $this->renderTrack($request, $trackingId, false);
    }

    /**
     * Même page de suivi, dans la version standalone intégrée en iframe :
     * attente puis résultats, sans rien autour.
     */
    public function trackStandalone(Request $request, $trackingId)
    {
        $language = in_array($request->query('lang'), ['fr', 'en'], true)
            ? $request->query('lang')
            : $this->detectLanguage($request);
        app()->setLocale($language);

        return $this->renderTrack($request, $trackingId, true);
    }

    private function renderTrack(Request $request, string $trackingId, bool $standalone)
    {
        $test = Test::where('unique_id', $trackingId)
            ->with(['emailAccounts.emailProvider', 'results' => fn ($q) => $q->publicColumns()])
            ->firstOrFail();

        $isFinished = $test->isFinished();

        // On attend que les résultats soient représentatifs (seuil de boîtes
        // ou délai depuis le lancement du test) avant de les afficher. Le
        // visiteur peut toutefois demander à voir les résultats partiels.
        $showResults = $test->resultsReady()
            || ($request->boolean('partial') && $test->results->isNotEmpty());

        return view('test.track', [
            'test' => $test,
            'isFinished' => $isFinished,
            'hasResults' => $showResults,
            'analysis' => $showResults ? app(ComplianceScoreService::class)->analyze($test) : null,
            // Diagnostic du domaine d'envoi, figé au moment du test
            'dns' => $test->domain_analysis ?? [],
            // Le diagnostic tourne en arrière-plan : tant qu'il n'a pas rendu
            // sa copie, les cartes s'affichent en attente plutôt qu'à vide.
            // Sans email reçu, le diagnostic n'a pas démarré : rien à attendre.
            'analysisPending' => $showResults && $test->results->isNotEmpty() && $test->domain_analyzed_at === null,
            'standalone' => $standalone,
            // Pré-remplissage Calendly : l'adresse n'est jamais rendue à un simple lecteur (T-027)
            'visitorEmail' => $this->ownsTest($test) ? $test->visitor_email : null,
        ]);
    }

    /**
     * État d'un test au format JSON, interrogé par la page publique pendant
     * l'attente. Renvoie l'analyse complète dès que le test est terminé.
     */
    public function status($uniqueId)
    {
        $test = Test::where('unique_id', $uniqueId)
            ->with(['emailAccounts.emailProvider', 'results' => fn ($q) => $q->publicColumns()])
            ->firstOrFail();

        $isFinished = $test->isFinished();
        $revealAt = $test->revealAt();

        $accounts = $test->emailAccounts->map(function ($account) use ($test) {
            $result = $test->results->firstWhere('email_account_id', $account->id);

            return [
                'email' => $account->email,
                'provider' => $account->getRealProvider(),
                'received' => $result !== null,
                // Relevé en échec : affichée « injoignable », sans le détail technique (T-044)
                'unavailable' => $result === null && ComplianceScoreService::isUnavailable($account),
                'placement' => $result?->placement,
                'folder' => $result?->folder_name,
            ];
        })->values();

        $payload = [
            'test_id' => $test->unique_id,
            'status' => $test->status,
            'is_finished' => $isFinished,
            'received' => $test->results->count(),
            'expected' => $test->emailAccounts->count(),
            'accounts' => $accounts,
            'seconds_left' => $test->timeout_at
                ? max(0, now()->diffInSeconds($test->timeout_at, false))
                : null,
            // Permet à la page de résultats de savoir quand le diagnostic DNS
            // est disponible, pour se recharger au bon moment.
            'domain_analyzed' => $test->domain_analyzed_at !== null,
            // Bascule vers les résultats : seuil de réponses ou délai écoulé
            'results_ready' => $test->resultsReady(),
            'reveal_threshold' => $test->revealThreshold(),
            'reveal_in' => max(0, (int) now()->diffInSeconds($revealAt, false)),
            'results_url' => route('test.results', $test->unique_id),
        ];

        if ($isFinished || $test->results->isNotEmpty()) {
            $payload['analysis'] = app(ComplianceScoreService::class)->analyze($test);
        }

        return response()->json($payload);
    }

    /**
     * Annule un test en attente ou en cours. Réservé au navigateur qui l'a créé ou à l'adresse
     * vérifiée qui le possède (ownsTest), et aux statuts pending / in_progress (T-027, T-028).
     */
    public function cancel(Request $request, $uniqueId)
    {
        $test = Test::where('unique_id', $uniqueId)->first();

        if (! $test) {
            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Test not found.',
                ], 404);
            }

            return redirect()->route('test.create')->with('error', 'Test not found.');
        }

        // Seule la session créatrice, ou « mes tests » vérifié pour cette adresse, peut annuler :
        // l'adresse est lisible par les destinataires du test et l'IP se partage (T-027).
        if (! $this->ownsTest($test)) {
            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized to cancel this test.',
                ], 403);
            }

            return redirect()->route('test.create')->with('error', 'Unauthorized.');
        }

        // Un test terminé garde son statut et ses résultats (T-028)
        if (! in_array($test->status, ['pending', 'in_progress'], true)) {
            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'This test is already finished.',
                ], 409);
            }

            return redirect()->route('test.track', $test->unique_id);
        }

        $test->status = 'cancelled';
        $test->save();

        if ($request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Test cancelled successfully.',
            ]);
        }

        return redirect()->route('test.create')->with('success', 'Test cancelled successfully.');
    }

    /**
     * Demander l'accès aux tests - Étape 1 : Email
     */
    public function requestAccess(Request $request)
    {
        $language = $this->getLanguage($request);
        app()->setLocale($language);

        // Vérifier si l'utilisateur est déjà authentifié
        if ($this->isAuthenticated()) {
            return redirect()->route('test.my-tests-authenticated');
        }

        if ($request->isMethod('post')) {
            $request->validate([
                'email' => 'required|email',
            ]);

            // Vérifier reCAPTCHA, s'il est configuré (même règle qu'à la création)
            if ($this->recaptchaRequired()) {
                $token = $request->input('g-recaptcha-response');
                $recaptchaResponse = is_string($token) && $token !== '' ? $this->verifyRecaptcha($token) : ['success' => false];
                if (! $recaptchaResponse['success']) {
                    return back()->withErrors(['recaptcha' => __('messages.verification.recaptcha_failed')]);
                }
            }

            $email = $request->input('email');
            $normalizedEmail = EmailHelper::normalize($email);
            $ip = $request->ip();

            // Vérifier si l'IP est bloquée
            if (EmailHelper::isIpBlocked($ip)) {
                return back()->withErrors(['error' => 'Accès refusé depuis cette adresse IP.']);
            }

            // Vérifier les limites avec l'email normalisé
            if ($refusal = VerificationRateLimit::codeRequestRefusal($normalizedEmail, $ip)) {
                return back()->withErrors(['rate_limit' => $refusal]);
            }

            // Domaine ou serveurs MX bloqués, après le quota : pas de résolution DNS avant (revue r19)
            if (EmailHelper::isBlocked($email)) {
                return back()->withErrors(['error' => 'Ce domaine email n\'est pas autorisé.']);
            }

            // Un seul code valable à la fois : les précédents expirent (revue de 433f0e9)
            EmailVerification::whereEmailIs($email)->whereNull('verified_at')
                ->where('expires_at', '>', now())->update(['expires_at' => now()]);

            // Générer et envoyer le code
            $code = EmailVerification::generateCode();
            $verification = EmailVerification::create([
                'email' => $email,
                'code' => $code,
                'ip_address' => $ip,
                'expires_at' => now()->addHour(),
            ]);

            // Incrémenter les compteurs avec l'email normalisé
            VerificationRateLimit::recordCodeRequest($normalizedEmail, $ip);
            // Un nouveau code lève le verrou de celui qui le demande (adresse + son IP) ; le compteur
            // de l'adresse sur 24 h n'est pas remis à zéro par une demande, faite par n'importe qui
            // (revue de 3c309c6, revue r21)
            RateLimiter::clear(self::codeAttemptKeys($email, $request->ip())[0]);

            // Envoyer l'email
            \Mail::to($email)->send(new VerificationCodeMail($code, $language));

            // Sauvegarder la préférence de langue
            // Sans casse : une préférence enregistrée pour Alice@ vaut pour alice@ (revue de 8a7ab69)
            (UserPreference::whereEmailIs($email)->first() ?? new UserPreference(['email' => mb_strtolower($email)]))
                ->fill(['language' => $language])->save();

            // Rediriger vers la page de vérification
            return redirect()->route('test.verify-code', ['email' => $email]);
        }

        return view('test.request-access', compact('language'));
    }

    /**
     * Vérifier le code - Étape 2
     */
    public function verifyCode(Request $request)
    {
        // L'email peut venir soit de l'URL query string, soit du formulaire POST
        $email = $request->input('email') ?? $request->query('email');
        if (! is_string($email) || $email === '') {
            return redirect()->route('test.request-access');
        }

        $language = $this->getLanguage($request);
        app()->setLocale($language);

        if ($request->isMethod('post')) {
            $request->validate([
                'code' => 'required|digits:6',
            ]);

            // 5 codes faux par adresse ET par IP et par quart d'heure : un tiers ne tient plus la
            // victime hors de « mes tests » depuis sa propre IP. Au-delà de 20 essais pour l'adresse,
            // toutes IP confondues, le code en attente est annulé : un code à 6 chiffres ne se
            // devine pas en multipliant les IP (T-008, T-062).
            [$attemptsKey, $addressKey] = self::codeAttemptKeys($email, $request->ip());
            if (RateLimiter::tooManyAttempts($attemptsKey, self::MAX_CODE_ATTEMPTS)) {
                return back()->withErrors(['code' => __('messages.verification.code_locked')]);
            }

            // Essai compté pour l'adresse AVANT la recherche, pour qu'une rafale parallèle depuis
            // plusieurs IP ne passe pas loin au-delà de 20 (revue r22). Le compteur du cache fichier
            // n'est pas atomique : quelques essais simultanés peuvent s'y perdre, la borne est donc
            // approximative (revue r23). Au-delà, le code en attente est annulé et le compteur repart :
            // environ 20 essais par code émis, 3 codes par jour et par adresse. Seuls comptent les
            // essais faits pendant qu'un code est en attente : sinon, 20 essais lancés d'avance
            // feraient annuler par le propriétaire son propre code (revue r23). Ce plafond ne
            // verrouille pas l'adresse ; un tiers peut encore annuler les codes du jour (revues r21, r22).
            // Au plafond, l'essai répond comme n'importe quel code faux (« code invalide », ou « code
            // bloqué » au 5e échec de l'IP, verrou par IP compris) : rien ne révèle un code en attente.
            // Le propriétaire qui tape ensuite son vrai code lit « code expiré » et en demande un autre
            // (revues r24 à r27).
            $codePending = EmailVerification::whereEmailIs($email)
                ->whereNull('verified_at')
                ->where('expires_at', '>', now())
                ->exists();
            if ($codePending && RateLimiter::hit($addressKey, 24 * 3600) > self::MAX_CODE_ATTEMPTS_PER_DAY) {
                EmailVerification::whereEmailIs($email)
                    ->whereNull('verified_at')
                    ->update(['expires_at' => now()]);
                RateLimiter::clear($addressKey);
                RateLimiter::hit($attemptsKey, 15 * 60);

                return back()->withErrors(['code' => __(RateLimiter::tooManyAttempts($attemptsKey, self::MAX_CODE_ATTEMPTS)
                    ? 'messages.verification.code_locked' : 'messages.verification.invalid_code')]);
            }

            // Jamais le code dans le journal (T-012)
            \Log::info('Code verification attempt', ['ip' => $request->ip()]);

            // La casse de l'adresse ne compte nulle part : ni pour le verrou, ni pour la recherche,
            // ni pour l'expiration (revue de b655499)
            $verification = EmailVerification::whereEmailIs($email)
                ->where('code', $request->input('code'))
                ->where('verified_at', null)
                ->latest()
                ->first();

            if (! $verification) {
                RateLimiter::hit($attemptsKey, 15 * 60);
                \Log::warning('Code verification failed', ['ip' => $request->ip()]);

                if (RateLimiter::tooManyAttempts($attemptsKey, self::MAX_CODE_ATTEMPTS)) {
                    return back()->withErrors(['code' => __('messages.verification.code_locked')]);
                }

                return back()->withErrors(['code' => __('messages.verification.invalid_code')]);
            }

            if ($verification->isExpired()) {
                return back()->withErrors(['code' => __('messages.verification.expired_code')]);
            }

            // Marquer comme vérifié et créer la session
            RateLimiter::clear($attemptsKey);
            RateLimiter::clear($addressKey);
            $verification->markAsVerified();

            // Créer une session sécurisée avec empreinte du navigateur, sous un nouvel identifiant
            session()->regenerate();
            session([
                'verified_email' => $email,
                'verified_token' => $verification->session_token,
                'verified_at' => now(),
                'verified_user_agent' => $request->userAgent(),
                'verified_ip' => $request->ip(),
            ]);

            // TOUJOURS créer un appareil de confiance avec une durée fixe de 30 jours
            try {
                // Détection du navigateur avec fallback
                $browser = 'Unknown';
                $platform = 'Unknown';

                try {
                    $agent = new Agent;
                    $agent->setUserAgent($request->userAgent());
                    $browser = $agent->browser() ?: 'Unknown';
                    $platform = $agent->platform() ?: 'Unknown';
                } catch (\Exception $e) {
                    // Fallback si Agent ne fonctionne pas
                    $userAgent = $request->userAgent();
                    if (stripos($userAgent, 'chrome') !== false) {
                        $browser = 'Chrome';
                    } elseif (stripos($userAgent, 'firefox') !== false) {
                        $browser = 'Firefox';
                    } elseif (stripos($userAgent, 'safari') !== false) {
                        $browser = 'Safari';
                    } elseif (stripos($userAgent, 'edge') !== false) {
                        $browser = 'Edge';
                    }

                    if (stripos($userAgent, 'windows') !== false) {
                        $platform = 'Windows';
                    } elseif (stripos($userAgent, 'mac') !== false) {
                        $platform = 'macOS';
                    } elseif (stripos($userAgent, 'linux') !== false) {
                        $platform = 'Linux';
                    } elseif (stripos($userAgent, 'android') !== false) {
                        $platform = 'Android';
                    } elseif (stripos($userAgent, 'iphone') !== false || stripos($userAgent, 'ipad') !== false) {
                        $platform = 'iOS';
                    }
                }

                // Durée fixe de 30 jours
                $expirationDays = 30;
                $expirationMinutes = 60 * 24 * 30; // 30 jours en minutes

                $trustedDevice = TrustedDevice::create([
                    'email' => $email,
                    'token' => TrustedDevice::generateToken(),
                    'device_name' => null, // Peut être défini plus tard par l'utilisateur
                    'browser' => $browser,
                    'platform' => $platform,
                    'ip_address' => $request->ip(),
                    'last_used_at' => now(),
                    'expires_at' => now()->addDays($expirationDays),
                ]);

                // La session ouverte par le code est liée à cet appareil : le révoquer la coupe aussi
                // (revue de 24f8dfa)
                session(['verified_token' => 'trusted_device_'.$trustedDevice->token]);

                // Créer le cookie sécurisé
                // Utiliser la même configuration que les sessions pour la cohérence
                $isSecure = config('session.secure', false);
                if (empty($isSecure) && str_starts_with(config('app.url'), 'https://')) {
                    $isSecure = true;
                }

                $cookie = cookie(
                    'trusted_device',
                    $trustedDevice->token,
                    $expirationMinutes, // 30 jours
                    null,
                    null,
                    $isSecure, // secure basé sur la config
                    true, // httpOnly
                    false, // raw
                    'lax' // sameSite
                );

                return redirect()->route('test.my-tests-authenticated')->withCookie($cookie);
            } catch (\Exception $e) {
                \Log::error('Erreur lors de la création du trusted device', [
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),

                ]);

                // Continuer sans le cookie en cas d'erreur
                return redirect()->route('test.my-tests-authenticated');
            }

            // Ne pas créer de cookie si erreur
            return redirect()->route('test.my-tests-authenticated');
        }

        return view('test.verify-code', compact('email', 'language'));
    }

    /**
     * Afficher les tests après vérification
     */
    public function myTestsAuthenticated(Request $request)
    {
        // Vérifier l'authentification complète (session + token en DB)
        if (! $this->isAuthenticated()) {
            return redirect()->route('test.request-access');
        }

        $email = session('verified_email');
        $language = $this->getLanguage($request);
        app()->setLocale($language);

        // Récupérer les limites
        // Quota sur l'adresse normalisée, comme à la création (T-035)
        $quotaIdentifier = EmailHelper::normalize($email);
        $emailRemaining = VerificationRateLimit::getRemaining('email', $quotaIdentifier);
        $emailLimit = config('mailsoar.rate_limit_per_email', 50);

        // Remise à zéro : celle de la fenêtre en cours, pas d'une ligne quelconque
        $resetTime = VerificationRateLimit::resetsAt('email', $quotaIdentifier);

        // Récupérer les tests
        // Fenêtre = rétention réelle des tests (tests:clean), annoncée telle quelle à l'écran (T-034)
        $retentionDays = (int) config('mailsoar.test_retention_days', 7);
        $historyLimit = 50;
        $tests = Test::whereEmailIs($email, 'visitor_email')
            ->where('created_at', '>=', now()->subDays($retentionDays))
            ->orderBy('created_at', 'desc')
            ->limit($historyLimit)
            ->get()
            ->map(function ($test) {
                $receivedCount = $test->receivedEmails()->count();
                $totalAccounts = $test->emailAccounts()->count();

                return [
                    'unique_id' => $test->unique_id,
                    'audience_type' => $test->audience_type,
                    'status' => $test->status,
                    'created_at' => $test->created_at,
                    'received_count' => $receivedCount,
                    'total_accounts' => $totalAccounts,
                    'completion_rate' => $totalAccounts > 0 ? round(($receivedCount / $totalAccounts) * 100, 1) : 0,
                    'inbox_count' => $test->getInboxCount(),
                    'spam_count' => $test->getSpamCount(),
                ];
            });

        // Lien de désinscription, si l'adresse est inscrite aux emails marketing (T-013)
        $unsubscribeUrl = MarketingConsent::isActiveFor($email) ? MarketingConsent::unsubscribeUrl($email, $language) : null;

        return view('test.my-tests', compact('tests', 'email', 'language', 'emailRemaining', 'emailLimit', 'resetTime', 'unsubscribeUrl', 'retentionDays', 'historyLimit'));
    }

    /**
     * Déconnecter l'utilisateur
     */
    public function logout(Request $request)
    {
        // Récupérer et supprimer l'appareil de confiance si présent
        $trustedToken = $request->cookie('trusted_device');
        if ($trustedToken) {
            TrustedDevice::where('token', $trustedToken)->delete();
        }

        // Effacer toutes les données de session liées à la vérification
        session()->forget(['verified_email', 'verified_token', 'verified_at', 'verified_user_agent', 'verified_ip']);

        // Supprimer le cookie d'appareil de confiance
        $cookie = cookie()->forget('trusted_device');

        // Rediriger vers la page d'accueil
        return redirect()->route('home')->withCookie($cookie)->with('success', __('messages.general.logged_out'));
    }

    /**
     * Obtenir la langue préférée
     */
    private function getLanguage(Request $request): string
    {
        // 1. Vérifier le paramètre de requête
        if ($request->has('lang') && in_array($request->query('lang'), ['fr', 'en'])) {
            $lang = $request->query('lang');
            // Une seule clé de session pour la langue, celle du reste du parcours (T-057)
            session(['language' => $lang]);

            return $lang;
        }

        // 2. Vérifier la session
        if (session()->has('language')) {
            return session('language');
        }

        // 3. Vérifier la préférence sauvegardée (si email disponible)
        $email = $request->input('email') ?? $request->query('email') ?? session('verified_email');
        // Une chaîne seulement : email[]=… finissait en TypeError (500) (revue de 56f2b80)
        if (is_string($email) && $email !== '') {
            $preference = UserPreference::whereEmailIs($email)->first();
            if ($preference) {
                return $preference->language;
            }
        }

        // 4. Détecter depuis le navigateur
        $browserLang = substr($request->server('HTTP_ACCEPT_LANGUAGE', 'fr'), 0, 2);

        return in_array($browserLang, ['fr', 'en']) ? $browserLang : 'fr';
    }

    /**
     * reCAPTCHA exigé dès qu'une clé est configurée. Les deux sont nécessaires : avec une seule,
     * la vérification échoue et la demande est refusée (revue de 433f0e9) ; sans aucune, rien à
     * vérifier.
     */
    private function recaptchaRequired(): bool
    {
        $secret = (bool) config('services.recaptcha.secret');
        $site = (bool) config('services.recaptcha.site_key');
        if ($secret !== $site) {
            // Une seule clé : configuration cassée, on refuse plutôt que de couper la protection
            // en silence (revue de 433f0e9)
            Log::error('reCAPTCHA half-configured: set both RECAPTCHA_SITE_KEY and RECAPTCHA_SECRET_KEY');
        }

        return $secret || $site;
    }

    /** Vérifie le jeton auprès de Google ; toute erreur vaut refus. */
    private function verifyRecaptcha($token): array
    {
        try {
            $response = \Http::asForm()->timeout(5)->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret' => config('services.recaptcha.secret'),
                'response' => $token,
            ]);

            return is_array($response->json()) ? $response->json() : ['success' => false];
        } catch (\Throwable $e) {
            Log::warning('[TEST_CREATE] reCAPTCHA verification unavailable', ['error' => $e->getMessage()]);

            return ['success' => false];
        }
    }

    /**
     * Le visiteur est-il propriétaire du test : session qui l'a créé, ou « mes tests » vérifié pour
     * son adresse.
     */
    private function ownsTest(Test $test): bool
    {
        if (in_array($test->unique_id, (array) session('owned_tests', []), true)) {
            return true;
        }

        return $this->isAuthenticated()
            && strcasecmp((string) session('verified_email'), (string) $test->visitor_email) === 0;
    }

    /**
     * L'adresse vérifiée de ce navigateur (appareil de confiance actif, sinon session « mes tests »
     * valide), sans restaurer ni régénérer la session : appelée pendant la création d'un test (AJAX),
     * où changer le jeton CSRF faisait finir le « réessayer » de la page en 419 (revue de be309b8).
     */
    private function verifiedAddress(): ?string
    {
        $trustedToken = request()->cookie('trusted_device');
        if ($trustedToken) {
            $device = TrustedDevice::where('token', $trustedToken)->active()->first();
            if ($device) {
                return $device->email;
            }
        }

        return $this->isAuthenticated() ? (string) session('verified_email') : null;
    }

    /**
     * Vérifier si l'utilisateur est authentifié
     */
    private function isAuthenticated()
    {
        // 1. D'abord vérifier le cookie d'appareil de confiance
        $trustedToken = request()->cookie('trusted_device');
        if ($trustedToken) {
            $trustedDevice = TrustedDevice::where('token', $trustedToken)
                ->active()
                ->first();

            if ($trustedDevice) {
                // Mettre à jour la dernière utilisation
                $trustedDevice->updateLastUsed();

                // Restaurer la session si elle n'existe pas : nouvelle session, nouvel identifiant,
                // et une fenêtre de 12 h qui part de maintenant (sinon le minuteur de la page,
                // calé sur une date ancienne, renvoyait aussitôt vers request-access) (T-026)
                if (! session()->has('verified_email')) {
                    session()->regenerate();
                    session([
                        'verified_email' => $trustedDevice->email,
                        'verified_token' => 'trusted_device_'.$trustedDevice->token, // Token spécial pour trusted device
                        'verified_at' => now(),
                        'verified_user_agent' => request()->userAgent(),
                        'verified_ip' => request()->ip(),
                    ]);
                }

                return true;
            }
        }

        // 2. Ensuite vérifier la session classique
        // Vérifier si la session contient les informations d'authentification
        if (! session()->has('verified_email') || ! session()->has('verified_token') || ! session()->has('verified_at')) {
            return false;
        }

        // Vérifier l'empreinte du navigateur (protection contre le vol de session)
        if (session()->has('verified_user_agent')) {
            $currentUserAgent = request()->userAgent();
            $sessionUserAgent = session('verified_user_agent');
            if ($currentUserAgent !== $sessionUserAgent) {
                // User-agent différent = session potentiellement volée
                session()->forget(['verified_email', 'verified_token', 'verified_at', 'verified_user_agent', 'verified_ip']);

                return false;
            }
        }

        // Session expirée après 12 heures. Sur une copie : addHours() modifiait la date gardée en
        // session, qui avançait de 12 h à chaque contrôle et n'expirait jamais (T-026).
        $verifiedAt = session('verified_at');
        $verifiedAt = $verifiedAt instanceof \DateTimeInterface
            ? Carbon::instance($verifiedAt)
            : (is_string($verifiedAt) ? Carbon::parse($verifiedAt) : null);
        if ($verifiedAt === null || $verifiedAt->copy()->addHours(12)->isPast()) {
            session()->forget(['verified_email', 'verified_token', 'verified_at']);

            return false;
        }

        // Vérifier que le token est valide
        $email = session('verified_email');
        $token = session('verified_token');

        // Jeton d'appareil de confiance : l'appareil doit exister encore, actif, pour cette adresse.
        // Révoquer un appareil coupe donc aussi la session qu'il a ouverte (T-026).
        if (str_starts_with($token, 'trusted_device_')) {
            $active = TrustedDevice::where('token', substr($token, strlen('trusted_device_')))
                ->whereEmailIs($email)
                ->active()
                ->exists();
            if (! $active) {
                session()->forget(['verified_email', 'verified_token', 'verified_at']);
            }

            return $active;
        }

        // Sinon, vérifier dans la base de données
        $verification = EmailVerification::whereEmailIs($email)
            ->where('session_token', $token)
            ->whereNotNull('verified_at')
            ->first();

        return $verification !== null;
    }

    /**
     * Détecter la langue depuis le navigateur
     */
    private function detectLanguage(Request $request)
    {
        $acceptLanguage = $request->header('Accept-Language');
        if ($acceptLanguage && str_contains(strtolower($acceptLanguage), 'fr')) {
            return 'fr';
        }

        return 'en';
    }

    /**
     * Afficher les appareils de confiance
     */
    public function trustedDevices(Request $request)
    {
        // Vérifier l'authentification
        if (! $this->isAuthenticated()) {
            return redirect()->route('test.request-access');
        }

        $email = session('verified_email');
        $language = $this->getLanguage($request);
        app()->setLocale($language);

        // Récupérer les appareils de confiance
        $devices = TrustedDevice::whereEmailIs($email)
            ->active()
            ->orderBy('last_used_at', 'desc')
            ->get();

        // Identifier l'appareil actuel
        $currentToken = $request->cookie('trusted_device');

        return view('test.trusted-devices', compact('devices', 'email', 'language', 'currentToken'));
    }

    /**
     * Supprimer un appareil de confiance
     */
    public function removeTrustedDevice(Request $request, $deviceId)
    {
        // Vérifier l'authentification
        if (! $this->isAuthenticated()) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $email = session('verified_email');

        // Récupérer l'appareil
        $device = TrustedDevice::whereEmailIs($email)
            ->where('id', $deviceId)
            ->first();

        if (! $device) {
            return response()->json(['error' => 'Device not found'], 404);
        }

        // Supprimer l'appareil
        $device->delete();

        // Si c'est l'appareil actuel, déconnecter l'utilisateur
        $currentToken = $request->cookie('trusted_device');
        if ($currentToken && $device->token === $currentToken) {
            session()->forget(['verified_email', 'verified_token', 'verified_at', 'verified_user_agent', 'verified_ip']);
            $cookie = cookie()->forget('trusted_device');

            return response()->json(['success' => true, 'logout' => true])->withCookie($cookie);
        }

        return response()->json(['success' => true]);
    }
}
