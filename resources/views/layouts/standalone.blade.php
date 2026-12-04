{{--
    Version standalone, affichée en iframe sur mailsoar.com.
    Rien autour du test : ni GTM (le consentement et la mesure sont gérés par
    la page hôte), ni en-tête, ni pied de page, ni balises SEO.
--}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', 'Inbox by MailSoar')</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <link rel="stylesheet" href="/css/mailsoar/inbox-tailwind-override.css?v={{ filemtime(public_path('css/mailsoar/inbox-tailwind-override.css')) }}">

    @stack('head')
</head>
<body>
    <main>
        @yield('content')
    </main>

    @php
        // La page hôte ne reçoit nos messages que si son origine est autorisée
        // postMessage n'accepte qu'une origine exacte : une origine joker (https://*.exemple.com) ne
        // peut pas servir de cible, on ne garde que les origines exactes (T-030). Un / final est
        // retiré : « https://site.fr/ » désigne la même origine (T-062)
        $standaloneParents = array_values(array_filter(
            array_map(fn ($origin) => rtrim($origin, '/'),
                preg_split('/\s+/', trim((string) config('mailsoar.standalone.frame_ancestors')), -1, PREG_SPLIT_NO_EMPTY)),
            fn ($origin) => ! str_contains($origin, '*') && preg_match('#^https?://[^/]+$#', $origin)
        ));
    @endphp
    <script>
    /**
     * Messages vers la page hôte :
     *   { type: 'inbox:height', height }          à chaque changement de hauteur
     *   { type: 'inbox:test_created', testId }    au lancement du test
     *   { type: 'inbox:results_shown', testId }   à l'affichage des résultats
     */
    window.InboxStandalone = (function () {
        'use strict';

        const parents = @json($standaloneParents);

        function notify(message) {
            if (window.parent === window) return;
            // Un message adressé à une autre origine que celle de la page
            // hôte est ignoré par le navigateur : on vise chaque origine permise.
            parents.forEach(function (origin) {
                try { window.parent.postMessage(message, origin); } catch (e) {}
            });
        }

        let lastHeight = 0;
        function sendHeight() {
            const height = Math.ceil(document.body.getBoundingClientRect().height);
            if (height === lastHeight) return;
            lastHeight = height;
            notify({ type: 'inbox:height', height: height });
        }

        if ('ResizeObserver' in window) {
            new ResizeObserver(sendHeight).observe(document.body);
        }
        window.addEventListener('load', sendHeight);
        sendHeight();

        return { notify: notify };
    })();
    </script>

    @stack('scripts')
</body>
</html>
