@extends('layouts.admin')

@section('title', 'Test '.$test->unique_id)

@section('content')
@php
    $admin = auth('admin')->user();
    $open = in_array($test->status, \App\Models\Test::OPEN_STATUSES, true);
    $statusClass = ['pending' => 'secondary', 'in_progress' => 'primary', 'completed' => 'success', 'cancelled' => 'dark', 'timeout' => 'warning'][$test->status] ?? 'secondary';
    $placementClass = fn (?string $p) => $p === 'spam' ? 'danger' : (in_array($p, \App\Models\Test::INBOX_PLACEMENTS, true) ? 'success' : 'secondary');
@endphp
<div class="container-fluid">
    <nav aria-label="breadcrumb" class="mb-4">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}">Dashboard</a></li>
            <li class="breadcrumb-item"><a href="{{ route('admin.tests.index') }}">Tests</a></li>
            <li class="breadcrumb-item active" aria-current="page">{{ $test->unique_id }}</li>
        </ol>
    </nav>

    @if (session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-4">
        <div>
            <h1 class="h3 mb-1">Test {{ $test->unique_id }} <span class="badge bg-{{ $statusClass }} align-middle">{{ $test->status }}</span></h1>
            <div class="text-muted small">
                {{ $test->visitor_email }} · audience {{ $test->audience_type ?? '—' }} · langue {{ $test->language ?? '—' }}
                · créé le {{ $test->created_at?->format('d/m/Y H:i') }}
                @if ($test->timeout_at) · fin prévue {{ $test->timeout_at->format('d/m/Y H:i') }} @endif
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('test.track', ['trackingId' => $test->unique_id]) }}" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm">Page publique</a>
            @if ($admin?->hasPermission('manage_tests'))
                <form action="{{ route('admin.tests.force-recheck', $test->id) }}" method="POST"
                      onsubmit="return confirm('Re-vérifier le test {{ $test->unique_id }} ? Les emails manquants seront recherchés.')">
                    @csrf @method('PATCH')
                    <button class="btn btn-outline-primary btn-sm">Re-vérifier</button>
                </form>
                @if ($open)
                    <form action="{{ route('admin.tests.cancel', $test->id) }}" method="POST"
                          onsubmit="return confirm('Annuler le test {{ $test->unique_id }} ?')">
                        @csrf @method('PATCH')
                        <button class="btn btn-outline-warning btn-sm">Annuler</button>
                    </form>
                @endif
            @endif
            @if ($admin?->hasPermission('delete_data'))
                <form action="{{ route('admin.tests.destroy', $test->id) }}" method="POST"
                      onsubmit="return confirm('Supprimer le test {{ $test->unique_id }} ? Cette action est irréversible.')">
                    @csrf @method('DELETE')
                    <button class="btn btn-outline-danger btn-sm">Supprimer</button>
                </form>
            @endif
        </div>
    </div>

    <div class="row g-3 mb-4">
        @foreach ([
            ['Boîtes', $stats['total_accounts'], 'secondary'],
            ['Reçus', $stats['received_count'], 'primary'],
            ['Inbox (onglets compris)', $stats['inbox'], 'success'],
            ['Spam', $stats['spam'].' ('.round($stats['spam_rate']).' %)', 'danger'],
            ['Injoignables', $stats['unavailable_count'], 'warning'],
            ['En attente', $stats['pending_count'], 'secondary'],
        ] as [$label, $value, $color])
            <div class="col-6 col-md-4 col-xl-2">
                <div class="card border-{{ $color }} h-100">
                    <div class="card-body py-3">
                        <div class="small text-muted">{{ $label }}</div>
                        <div class="h4 mb-0">{{ $value }}</div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="row g-3 mb-4">
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header">Par fournisseur</div>
                <div class="card-body p-0">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Fournisseur</th><th class="text-end">Boîtes</th><th class="text-end">Inbox</th><th class="text-end">Spam</th></tr></thead>
                        <tbody>
                            @forelse ($providerStats as $provider => $row)
                                <tr><td>{{ $provider }}</td><td class="text-end">{{ $row['total'] }}</td><td class="text-end">{{ $row['inbox'] }}</td><td class="text-end">{{ $row['spam'] }}</td></tr>
                            @empty
                                <tr><td colspan="4" class="text-muted">Aucune boîte.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header">Authentification (emails reçus)</div>
                <div class="card-body">
                    @foreach ($authStats as $check => $counts)
                        <div class="mb-2">
                            <strong class="text-uppercase me-2">{{ $check }}</strong>
                            @forelse ($counts as $result => $count)
                                <span class="badge bg-{{ $result === 'pass' ? 'success' : ($result === 'none' ? 'secondary' : 'danger') }}">{{ $result }} : {{ $count }}</span>
                            @empty
                                <span class="text-muted">—</span>
                            @endforelse
                        </div>
                    @endforeach
                    @if ($test->sending_domain)
                        <div class="small text-muted mt-3">Domaine d'envoi analysé : {{ $test->sending_domain }}</div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">Boîtes du test</div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0 align-middle">
                    <thead>
                        <tr><th>Boîte</th><th>Fournisseur</th><th>Placement</th><th>Dossier</th><th>Expéditeur</th><th>Reçu</th><th>Erreur de relevé</th></tr>
                    </thead>
                    <tbody>
                        @forelse ($test->emailAccounts as $account)
                            @php($result = $results->get($account->id))
                            <tr>
                                <td>{{ $account->email }} @if ($account->trashed())<span class="badge bg-secondary">supprimée</span>@endif</td>
                                <td>{{ $account->getRealProvider() }} <span class="text-muted small">{{ $account->account_type }}</span></td>
                                <td>
                                    @if ($result)
                                        <span class="badge bg-{{ $placementClass($result->placement) }}">{{ $result->placement }}</span>
                                    @elseif (\App\Services\ComplianceScoreService::isUnavailable($account))
                                        <span class="badge bg-warning text-dark">injoignable</span>
                                    @else
                                        <span class="badge bg-light text-dark">non reçu</span>
                                    @endif
                                </td>
                                <td class="small">{{ $result?->folder_name }}</td>
                                <td class="small">{{ $result?->from_email }}</td>
                                <td class="small">{{ $result?->created_at?->format('d/m H:i:s') }}</td>
                                <td class="small text-danger">{{ $result ? '' : $account->pivot->check_error }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-muted">Aucune boîte rattachée.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
