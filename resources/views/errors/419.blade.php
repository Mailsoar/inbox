{{-- Session expirée : l'admin retourne à sa connexion, le visiteur à « mes tests » (T-057) --}}
@php($target = request()->is('admin', 'admin/*') ? route('admin.dashboard') : route('test.request-access').'?expired=1')
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta http-equiv="refresh" content="0; url={{ $target }}">
</head>
<body>
    <a href="{{ $target }}">{{ __('messages.redirecting') }}</a>
</body>
</html>
