{{-- La version standalone (iframe sur mailsoar.com) ne garde que l'attente et les résultats --}}
@extends(($standalone ?? false) ? 'layouts.standalone' : 'layouts.public')

@section('title', ($hasResults ? __('messages.results.title') : __('messages.results.test_progress')) . ' — ' . $test->unique_id)

@section('meta')
<meta name="robots" content="noindex, nofollow">
@endsection

@section('content')
@php
    $standalone = $standalone ?? false;
    // En standalone, le suivi reste dans l'iframe et garde la langue choisie
    // par la page hôte (pas de session de langue).
    $trackUrl = $standalone
        ? route('standalone.track', $test->unique_id) . '?lang=' . app()->getLocale() . '&'
        : route('test.track', $test->unique_id) . '?';
@endphp
<div class="max-w-3xl mx-auto px-4 {{ $standalone ? 'py-4' : 'py-10 sm:py-16' }}">

    @if (! $hasResults)
        {{-- ══════════ ATTENTE ══════════ --}}
        @unless ($standalone)
        <div class="flex justify-center mb-8">
            @include('partials.logo', ['class' => 'h-10 w-auto'])
        </div>
        @endunless

        <div class="flex flex-col items-center w-full">

            {{-- Anneau de décompte --}}
            <div class="relative w-64 h-64">
                <svg class="w-full h-full -rotate-90" viewBox="0 0 260 260" aria-hidden="true">
                    <circle cx="130" cy="130" r="110" stroke="hsl(var(--muted))" stroke-width="10" fill="none"/>
                    <circle data-ring cx="130" cy="130" r="110" stroke="hsl(var(--primary))" stroke-width="10"
                            fill="none" stroke-linecap="round"
                            stroke-dasharray="691.15" stroke-dashoffset="691.15"
                            style="transition: stroke-dashoffset .5s linear"/>
                </svg>
                <div class="absolute inset-0 flex flex-col items-center justify-center">
                    <div data-countdown class="text-5xl font-bold tabular-nums font-heading">--:--</div>
                    <div data-ring-label class="text-sm text-muted-foreground mt-2">{{ $test->results->isNotEmpty() ? __('messages.test.ring_reveal') : __('messages.test.ring_waiting') }}</div>
                </div>
            </div>

            <p data-status class="mt-10 text-lg font-medium text-center max-w-md transition-opacity duration-300"></p>

            <div class="mt-3 text-sm text-muted-foreground">
                {{ __('messages.test.unique_id') }} :
                <span data-tracking-id class="font-semibold text-foreground font-mono">{{ $test->unique_id }}</span>
            </div>

            {{-- Rattrapage : récupérer à nouveau l'identifiant ou la liste d'adresses --}}
            <div class="mt-5 flex flex-wrap items-center justify-center gap-2">
                <button type="button" class="btn-outline btn-sm gap-2" data-copy="tracking">
                    <span data-copy-idle class="inline-flex items-center gap-2">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3"/>
                        </svg>
                        {{ __('messages.test.copy_id') }}
                    </span>
                    <span data-copy-done class="hidden items-center gap-2">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>
                        </svg>
                        {{ __('messages.test.copied') }}
                    </span>
                </button>

                <button type="button" class="btn-outline btn-sm gap-2" data-copy="seeds">
                    <span data-copy-idle class="inline-flex items-center gap-2">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3"/>
                        </svg>
                        {{ __('messages.test.copy_seed_list') }}
                    </span>
                    <span data-copy-done class="hidden items-center gap-2">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>
                        </svg>
                        {{ __('messages.test.copied_clipboard') }}
                    </span>
                </button>

                <button type="button" data-download-csv
                        class="text-xs text-muted-foreground hover:text-foreground underline underline-offset-2 inline-flex items-center gap-1">
                    <svg class="w-3 h-3" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/>
                    </svg>
                    <span data-dl-idle>{{ __('messages.test.download_csv_instead') }}</span>
                    <span data-dl-done class="hidden">{{ __('messages.test.downloaded') }}</span>
                </button>
            </div>

            {{-- Flux des arrivées --}}
            <div class="mt-8 w-full max-w-sm border border-border rounded-xl bg-card overflow-hidden">
                <div class="flex items-center justify-between px-4 py-3 border-b border-border bg-muted/30">
                    <span class="text-sm font-medium flex items-center gap-2">
                        <span data-feed-dot class="w-2 h-2 rounded-full bg-muted-foreground"></span>
                        {{ __('messages.test.delivery_feed') }}
                    </span>
                    <span data-feed-count class="text-xs text-muted-foreground tabular-nums">
                        {{ $test->results->count() }}/{{ $test->emailAccounts->count() }} {{ __('messages.test.received_count') }}
                    </span>
                </div>
                <div data-feed class="px-4 py-3 space-y-2 min-h-[80px]"></div>
                <div data-feed-pending class="hidden px-4 py-2 border-t border-border text-xs text-muted-foreground"></div>
            </div>

            <a data-partial href="{{ $trackUrl }}partial=1"
               class="{{ $test->results->isNotEmpty() ? '' : 'hidden' }} mt-4 text-xs text-muted-foreground hover:text-foreground underline underline-offset-2">
                {{ __('messages.test.see_partial_now') }}
            </a>

            {{-- Rappel : la page peut être quittée puis rouverte. Pas en
                 standalone : recharger la page hôte relance un nouveau test. --}}
            @unless ($standalone)
            <p class="mt-6 text-xs text-muted-foreground text-center max-w-sm">
                {{ __('messages.test.bookmark_hint') }}
            </p>
            @endunless
        </div>
    @else
        {{-- ══════════ RÉSULTATS ══════════ --}}
        <div class="flex items-start justify-between flex-wrap gap-4 mb-6">
            <div>
                <h1 class="text-2xl sm:text-3xl font-bold font-heading">{{ __('messages.results.title') }}</h1>
                <p class="text-sm text-muted-foreground mt-2">
                    @if ($test->sending_domain)
                        {{ __('messages.results.sending_domain') }} :
                        <span class="font-semibold text-foreground">{{ $test->sending_domain }}</span>
                        <span class="mx-2 text-border">·</span>
                    @endif
                    {{ __('messages.test.unique_id') }} :
                    <span class="font-mono text-foreground">{{ $test->unique_id }}</span>
                </p>
            </div>
            {{-- Sobre en haut : l'action principale de cette page, ce sont les résultats --}}
            @unless ($standalone)
            <a href="{{ route('home') }}" class="btn-outline btn-md gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                </svg>
                {{ __('messages.home.create_test') }}
            </a>
            @endunless
        </div>

        @if (! $isFinished)
            {{-- Résultats partiels : d'autres réponses peuvent encore arriver --}}
            <div class="rounded-xl border border-border bg-card px-4 py-3 mb-6 flex items-center gap-3 text-sm">
                <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse shrink-0"></span>
                <span class="flex-1">
                    {{ __('messages.test.partial_results', [
                        'received' => $test->results->count(),
                        'total' => $test->emailAccounts->count(),
                    ]) }}
                </span>
                {{-- Les boîtes restent surveillées jusqu'à l'expiration du test --}}
                <span class="text-xs text-muted-foreground shrink-0 text-right" title="{{ __('messages.test.watching_hint', ['minutes' => config('mailsoar.email_check_timeout_minutes', 30)]) }}">
                    <span data-refresh-note></span>
                    <span data-watch>
                        {{ __('messages.test.watching_for') }}
                        <span data-watch-clock class="font-mono tabular-nums">--:--</span>
                    </span>
                </span>
            </div>
        @endif

        <div class="space-y-6">
            @include('test.partials.results-body', ['test' => $test, 'analysis' => $analysis, 'isFinished' => $isFinished, 'standalone' => $standalone])
        </div>

        {{-- Relancer un test : l'action qui suit naturellement la lecture --}}
        @unless ($standalone)
        <div class="flex justify-center mt-10">
            <a href="{{ route('home') }}" class="btn-primary btn-lg gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                </svg>
                {{ __('messages.results.run_another_test') }}
            </a>
        </div>
        @endunless
    @endif
</div>
@endsection

{{-- Le diagnostic DNS tourne en arrière-plan : on recharge dès qu'il a fini --}}
@if ($analysisPending ?? false)
@push('scripts')
<script>
(function () {
    const statusUrl = @json(route('test.status', $test->unique_id));

    // L'analyse prend quelques secondes ; on interroge sans précipitation.
    const timer = setInterval(async function () {
        try {
            const response = await fetch(statusUrl, { headers: { 'Accept': 'application/json' } });
            const data = await response.json();

            if (data.domain_analyzed) {
                clearInterval(timer);
                window.location.reload();
            }
        } catch (e) {
            // On retentera au prochain tour.
        }
    }, 4000);
})();
</script>
@endpush
@endif

{{-- Standalone : la page hôte est prévenue de l'affichage des résultats --}}
@if ($hasResults && ($standalone ?? false))
@push('scripts')
<script>
    if (window.InboxStandalone) {
        window.InboxStandalone.notify({ type: 'inbox:results_shown', testId: @json($test->unique_id) });
    }
</script>
@endpush
@endif

{{-- Popup Calendly : chargée uniquement quand les résultats sont affichés, hors standalone --}}
@if ($hasResults && ! ($standalone ?? false))
@push('head')
<link rel="stylesheet" href="https://assets.calendly.com/assets/external/widget.css">
<style>
    /* Fige la page derrière la popup, sans décalage dû à la scrollbar */
    body.calendly-popup-active {
        position: fixed;
        width: 100%;
        overflow: hidden;
    }
</style>
@endpush

@push('scripts')
<script src="https://assets.calendly.com/assets/external/widget.js" async></script>
<script>
(function () {
    'use strict';

    const trigger = document.querySelector('[data-calendly]');
    if (!trigger) return;

    const url = @json(config('mailsoar.expert_booking_url'));
    const visitorEmail = @json($visitorEmail ?? null);
    const resultsUrl = @json(route('test.track', $test->unique_id));

    trigger.addEventListener('click', function (event) {
        // Sans le widget, on laisse le lien s'ouvrir normalement.
        if (typeof Calendly === 'undefined') return;

        event.preventDefault();

        const scrollY = window.scrollY;
        const scrollbar = window.innerWidth - document.documentElement.clientWidth;
        const basePadding = parseInt(window.getComputedStyle(document.body).paddingRight || '0', 10);

        document.body.style.paddingRight = (basePadding + scrollbar) + 'px';
        document.body.style.top = '-' + scrollY + 'px';
        document.body.classList.add('calendly-popup-active');

        Calendly.initPopupWidget({
            url: url,
            branding: false,
            prefill: {
                email: visitorEmail || '',
                customAnswers: {
                    // Champ « overview of the issue » : on y met le lien du test
                    a3: 'Test result: ' + resultsUrl,
                },
            },
            parentElement: document.body,
            utm: {},
        });

        // Restaure le défilement à la fermeture de la popup
        const watcher = setInterval(function () {
            if (document.querySelector('.calendly-overlay')) return;
            clearInterval(watcher);
            document.body.classList.remove('calendly-popup-active');
            document.body.style.top = '';
            document.body.style.paddingRight = '';
            window.scrollTo(0, scrollY);
        }, 300);
    });
})();
</script>
@endpush
@endif

@if (! $isFinished)
@push('head')
<style>
    @keyframes feed-in { from { opacity: 0; transform: translateY(-4px); } to { opacity: 1; transform: none; } }
    .animate-feed-in { animation: feed-in .4s ease-out; }
    /* Message d'attente : s'efface puis réapparaît en boucle */
    @keyframes waiting-blink { 0%, 100% { opacity: 1; } 50% { opacity: .15; } }
    .animate-waiting { animation: waiting-blink 2.4s ease-in-out infinite; }
</style>
@endpush

@push('scripts')
@php
    $jsLabels = [
        'inbox' => __('messages.results.inbox'),
        'spam' => __('messages.results.spam'),
        'promotions' => __('messages.results.promotions'),
        'updates' => __('messages.results.updates'),
        'social' => __('messages.results.social'),
        'forums' => __('messages.results.forums'),
        'otherFolder' => __('messages.results.other_folder'),
        'unavailable' => __('messages.results.box_unavailable'),
        'received' => __('messages.test.received_count'),
        'waitingEmails' => __('messages.test.waiting_emails'),
        'ringWaiting' => __('messages.test.ring_waiting'),
        'ringAnalyzing' => __('messages.test.analyzing'),
        'ringReveal' => __('messages.test.ring_reveal'),
        'pendingCount' => __('messages.test.pending_count'),
        'liveMissing' => __('messages.test.live_missing'),
        'liveDomainRunning' => __('messages.test.detail_domain_running'),
        'liveDomainDone' => __('messages.test.live_domain_done'),
        'revealNow' => __('messages.test.reveal_now'),
        'refreshing' => __('messages.test.refreshing'),
        'statuses' => [
            __('messages.test.status_1'),
            __('messages.test.status_2'),
            __('messages.test.status_3'),
            __('messages.test.status_4'),
        ],
    ];

    $jsConfig = [
        'inboxPlacements' => \App\Models\Test::INBOX_PLACEMENTS,
        'statusUrl' => route('test.status', $test->unique_id),
        'knownResults' => $test->results->count(),
        // Secondes avant l'expiration du test, qui clôt la surveillance des boîtes
        'timeoutLeft' => $test->timeout_at ? max(0, (int) now()->diffInSeconds($test->timeout_at, false)) : 0,
        'threshold' => $test->revealThreshold(),
        'revealDelay' => (int) config('mailsoar.results_reveal_delay_seconds', 120),
        'revealIn' => max(0, (int) now()->diffInSeconds($test->revealAt(), false)),
        'showingResults' => $hasResults,
        // Adresses rattachées à ce test, pour la copie et l'export
        'seeds' => $test->emailAccounts->map(fn ($a) => [
            'email' => $a->email,
            'provider' => $a->getRealProvider(),
        ])->values(),
    ];
@endphp
<script>
(function () {
    'use strict';

    const T = @json($jsLabels);
    const CFG = @json($jsConfig);

    function esc(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /* ══════════ Résultats partiels : on recharge à chaque nouvelle réponse ══════════ */

    if (CFG.showingResults) {
        const note = document.querySelector('[data-refresh-note]');
        const watch = document.querySelector('[data-watch]');
        const watchClock = document.querySelector('[data-watch-clock]');
        let watchLeft = CFG.timeoutLeft;

        function watchTick() {
            if (!watchClock) return;
            const s = Math.max(0, watchLeft);
            watchClock.textContent = Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
            if (watchLeft > 0) watchLeft -= 1;
        }
        watchTick();
        setInterval(watchTick, 1000);

        setInterval(async function () {
            let data;
            try {
                const response = await fetch(CFG.statusUrl, { headers: { 'Accept': 'application/json' } });
                data = await response.json();
            } catch (e) {
                return;
            }

            if (data.seconds_left !== null) watchLeft = data.seconds_left;

            // Une réponse de plus, ou le test qui se clôt : on réaffiche
            if (data.received > CFG.knownResults || data.is_finished) {
                if (watch) watch.classList.add('hidden');
                if (note) note.textContent = T.refreshing;
                window.location.reload();
            }
        }, 5000);
        return;
    }

    /* ══════════ Attente : aucun résultat pour l'instant ══════════ */

    const RING = 2 * Math.PI * 110;
    const ring      = document.querySelector('[data-ring]');
    const ringLabel = document.querySelector('[data-ring-label]');
    const clock     = document.querySelector('[data-countdown]');
    const status    = document.querySelector('[data-status]');
    const feed      = document.querySelector('[data-feed]');
    const feedDot   = document.querySelector('[data-feed-dot]');
    const feedCnt   = document.querySelector('[data-feed-count]');

    let revealLeft = CFG.revealIn; // secondes avant l'affichage des résultats
    let live = null;               // dernier état connu, pour le message du moment
    let shownStatus = null;

    /** Remplace le message sous l'anneau en fondu, seulement s'il change. */
    function say(text) {
        if (text === shownStatus) return;
        shownStatus = text;
        status.style.opacity = '0';
        setTimeout(function () {
            status.textContent = text;
            status.style.opacity = '1';
        }, 150);
    }

    function fill(template, values) {
        return template.replace(/:(\w+)/g, function (m, key) {
            return key in values ? values[key] : m;
        });
    }

    function tick() {
        // Le compteur montre le temps d'attente maximal : 2 minutes décomptées
        // dès le lancement du test.
        const total = CFG.revealDelay;
        const remaining = Math.max(0, revealLeft);

        clock.textContent = Math.floor(remaining / 60) + ':' + String(remaining % 60).padStart(2, '0');
        const elapsed = (total - remaining) / total;
        ring.style.strokeDashoffset = RING * (1 - Math.min(1, Math.max(0, elapsed)));

        if (!live || live.received === 0) {
            // Rien reçu pour l'instant ; à zéro, la page bascule quand même
            // sur les résultats.
            say(T.statuses[0]);
        } else if (live) {
            // Les messages du moment défilent : boîtes manquantes, diagnostic…
            const missing = Math.max(0, CFG.threshold - live.received);
            const messages = [
                remaining > 0 ? fill(T.liveMissing, { missing: missing }) : T.revealNow,
                live.domain_analyzed ? T.liveDomainDone : T.liveDomainRunning,
            ];
            say(messages[Math.floor(Date.now() / 4000) % messages.length]);
        }

        if (revealLeft > 0) revealLeft -= 1;
    }
    tick();
    setInterval(tick, 1000);

    function placementLabel(placement) {
        switch (placement) {
            case 'inbox':      return [T.inbox, 'text-emerald-500', 'bg-emerald-50', 'text-emerald-600'];
            case 'promotions': return [T.promotions, 'text-blue-500', 'bg-blue-50', 'text-blue-600'];
            case 'updates':    return [T.updates, 'text-blue-500', 'bg-blue-50', 'text-blue-600'];
            case 'social':     return [T.social, 'text-blue-500', 'bg-blue-50', 'text-blue-600'];
            case 'forums':     return [T.forums, 'text-blue-500', 'bg-blue-50', 'text-blue-600'];
            // Ni boîte ni onglet ni spam : son propre libellé, pas « Promotions » (revue r13)
            case 'other':      return [T.otherFolder, 'text-slate-500', 'bg-slate-50', 'text-slate-600'];
            default:           return [T.spam, 'text-amber-500', 'bg-amber-50', 'text-amber-600'];
        }
    }

    const shown = new Set();
    const feedPending = document.querySelector('[data-feed-pending]');

    function renderFeed(accounts) {
        const arrived = (accounts || []).filter(function (a) { return a.received; });
        const waiting = (accounts || []).filter(function (a) { return !a.received; });

        feedPending.classList.toggle('hidden', !arrived.length || !waiting.length);
        feedPending.textContent = fill(T.pendingCount, {
            count: waiting.length,
            list: waiting.map(function (a) { return a.unavailable ? a.provider + ' (' + T.unavailable + ')' : a.provider; }).join(', '),
        });

        feedDot.className = 'w-2 h-2 rounded-full ' +
            (arrived.length ? 'bg-emerald-500 animate-pulse' : 'bg-muted-foreground');

        if (!arrived.length) {
            // Déjà affiché : on ne le réécrit pas, sinon l'animation repartirait
            // de zéro à chaque interrogation du serveur.
            if (!feed.querySelector('[data-waiting]')) {
                feed.innerHTML = '<p data-waiting class="text-sm text-muted-foreground py-4 text-center animate-waiting">' + esc(T.waitingEmails) + '</p>';
            }
            return;
        }

        feed.innerHTML = arrived.map(function (a) {
            // Onglets comptés en boîte, comme le titre et la note (revue r13)
            const isInbox = CFG.inboxPlacements.indexOf(a.placement) !== -1;
            const tone = placementLabel(a.placement);
            const icon = isInbox
                ? '<path stroke-linecap="round" stroke-linejoin="round" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4"/>'
                : '<path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01M5.07 19h13.86a2 2 0 001.74-2.99l-6.93-12a2 2 0 00-3.48 0l-6.93 12A2 2 0 005.07 19z"/>';

            // Seules les nouvelles arrivées s'animent
            const fresh = !shown.has(a.email);
            shown.add(a.email);

            return '<div class="flex items-center gap-2.5 text-sm' + (fresh ? ' animate-feed-in' : '') + '">' +
                '<svg class="w-4 h-4 shrink-0 ' + tone[1] + '" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">' + icon + '</svg>' +
                '<svg class="w-3.5 h-3.5 text-emerald-500 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">' +
                    '<path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>' +
                '<span class="font-medium truncate flex-1">' + esc(a.provider) + '</span>' +
                '<span class="text-xs px-1.5 py-0.5 rounded shrink-0 ' + tone[2] + ' ' + tone[3] + '">' + esc(tone[0]) + '</span>' +
            '</div>';
        }).join('');
    }

    let switching = false;

    async function poll() {
        if (switching) return;

        let data;
        try {
            const response = await fetch(CFG.statusUrl, { headers: { 'Accept': 'application/json' } });
            data = await response.json();
        } catch (e) {
            return; // nouvelle tentative au prochain tour
        }

        live = data;
        revealLeft = data.reveal_in;

        feedCnt.textContent = data.received + '/' + data.expected + ' ' + T.received;
        renderFeed(data.accounts);

        if (data.received > 0) {
            ringLabel.textContent = T.ringReveal;
            document.querySelector('[data-partial]').classList.remove('hidden');
        }

        // Assez de boîtes ont répondu, ou le délai est écoulé : on affiche
        // les résultats.
        if (data.results_ready || data.is_finished) {
            switching = true;
            ringLabel.textContent = T.ringAnalyzing;
            setTimeout(function () { window.location.reload(); }, 1200);
        }
    }

    poll();
    setInterval(poll, 4000);

    /* ── rattrapage : recopier l'ID ou la liste d'adresses ── */

    /** Bascule « copier » → « copié », puis retour au bout de 2 s. */
    function flash(button) {
        const idle = button.querySelector('[data-copy-idle]');
        const done = button.querySelector('[data-copy-done]');
        idle.classList.replace('inline-flex', 'hidden');
        done.classList.replace('hidden', 'inline-flex');
        setTimeout(function () {
            idle.classList.replace('hidden', 'inline-flex');
            done.classList.replace('inline-flex', 'hidden');
        }, 2000);
    }

    function downloadCsv() {
        const rows = ['Email Address,Provider'].concat((CFG.seeds || []).map(function (s) {
            return s.email + ',' + (s.provider || '');
        }));
        const blob = new Blob([rows.join('\n')], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = 'inbox-placement-seed-list.csv';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
    }

    document.querySelectorAll('[data-copy]').forEach(function (button) {
        button.addEventListener('click', async function () {
            const text = button.dataset.copy === 'tracking'
                ? document.querySelector('[data-tracking-id]').textContent.trim()
                : (CFG.seeds || []).map(function (s) { return s.email; }).join('\n');
            try {
                await navigator.clipboard.writeText(text);
                flash(button);
            } catch (e) {
                // Presse-papier refusé : on bascule sur le téléchargement
                if (button.dataset.copy === 'seeds') downloadCsv();
            }
        });
    });

    document.querySelector('[data-download-csv]').addEventListener('click', function () {
        downloadCsv();
        this.querySelector('[data-dl-idle]').classList.add('hidden');
        this.querySelector('[data-dl-done]').classList.remove('hidden');
    });
})();
</script>
@endpush
@endif
