<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MarketingConsent;
use App\Models\Test;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NewsletterSubscriberController extends Controller
{
    public function index(Request $request)
    {
        $subscribers = $this->subscribersQuery($request->get('search'))
            ->paginate(50)
            ->withQueryString();

        return view('admin.newsletter.index', compact('subscribers'));
    }

    public function export()
    {
        $filename = 'mailsoar-newsletter-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Email', 'Consent date', 'Last test', 'Tests', 'Language']);

            $this->subscribersQuery()->cursor()->each(function ($subscriber) use ($out) {
                // Une cellule qui commence par = + - @ serait lue comme formule par un tableur (T-030)
                fputcsv($out, array_map(
                    fn ($value) => is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value,
                    [
                        $subscriber->email,
                        $subscriber->consent_at,
                        $subscriber->last_test_at,
                        $subscriber->test_count,
                        $subscriber->language,
                    ],
                ));
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Les consentements actifs, tirés de marketing_consents : ils survivent à la purge des tests
     * et disparaissent à la désinscription (T-013). Derniers tests : ceux encore en base.
     */
    private function subscribersQuery(?string $search = null)
    {
        $tests = fn () => Test::query()->whereColumn(DB::raw('LOWER(tests.visitor_email)'), 'marketing_consents.email');

        return MarketingConsent::active()
            ->when($search, fn ($q) => $q->where('email', 'ilike', '%'.$search.'%'))
            ->select('email', 'consented_at as consent_at', 'language')
            ->selectSub($tests()->selectRaw('MAX(created_at)'), 'last_test_at')
            ->selectSub($tests()->selectRaw('COUNT(*)'), 'test_count')
            ->orderByDesc('consented_at');
    }
}
