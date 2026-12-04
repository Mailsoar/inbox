@extends('layouts.public')

@section('title', __('messages.unsubscribe.title') . ' - Inbox by MailSoar')

@section('meta')
<meta name="robots" content="noindex, nofollow">
@endsection

@section('content')
<div class="max-w-md mx-auto px-4 py-12 sm:py-20">
    <div class="card p-6 sm:p-8 shadow-sm text-center">
        <h1 class="text-xl font-semibold mb-4">{{ __('messages.unsubscribe.title') }}</h1>
        @if ($done)
            <p>{{ __('messages.unsubscribe.done', ['email' => $email]) }}</p>
        @else
            <p class="mb-6">{{ __('messages.unsubscribe.confirm', ['email' => $email]) }}</p>
            <form method="POST" action="{{ request()->fullUrl() }}">
                @csrf
                <button type="submit" class="btn btn-primary">{{ __('messages.unsubscribe.button') }}</button>
            </form>
        @endif
    </div>
</div>
@endsection
