{{-- Session expirée : l'admin retourne à sa connexion, le visiteur à « mes tests » (T-057) --}}
@php($target = request()->is('admin', 'admin/*') ? route('admin.dashboard') : route('test.request-access').'?expired=1')
{{-- Le jeton CSRF échoue avant tout contrôleur : la langue est fixée ici, comme TestController le
     ferait (session, puis navigateur), sans quoi la page restait en anglais (revue r16) --}}
@php(app()->setLocale(in_array(session('language'), ['fr', 'en'], true) ? session('language')
    : (str_contains(strtolower((string) request()->header('Accept-Language')), 'fr') ? 'fr' : 'en')))
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta http-equiv="refresh" content="0; url={{ $target }}">
</head>
<body>
    <a href="{{ $target }}">{{ __('messages.redirecting') }}</a>
</body>
</html>
