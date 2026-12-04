<?php

namespace App\Http\Controllers;

use App\Jobs\WithdrawMarketingConsentJob;
use App\Models\MarketingConsent;
use Illuminate\Http\Request;

/**
 * Désinscription des emails marketing par lien signé (T-013). Le GET n'affiche qu'une
 * confirmation : un scanner de liens qui ouvre l'URL ne désinscrit personne ; le POST retire le
 * consentement ici, puis dans HubSpot par un job en file.
 */
class MarketingConsentController extends Controller
{
    public function unsubscribe(Request $request)
    {
        $email = mb_strtolower(trim((string) $request->query('email')));
        $language = in_array($request->query('lang'), ['fr', 'en'], true)
            ? $request->query('lang')
            : (session('locale') ?? session('language') ?? 'fr');
        app()->setLocale($language);

        if ($request->isMethod('get')) {
            return view('marketing.unsubscribe', ['email' => $email, 'done' => false]);
        }

        MarketingConsent::where('email', $email)->active()->update(['withdrawn_at' => now()]);

        // HubSpot en file, avec réessais (revue de f9c3644)
        WithdrawMarketingConsentJob::dispatch($email);

        return view('marketing.unsubscribe', ['email' => $email, 'done' => true]);
    }
}
