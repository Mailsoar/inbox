<?php

namespace App\Http\Controllers;

use App\Models\MarketingConsent;
use App\Services\HubSpotLeadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Désinscription des emails marketing par lien signé (T-013). Le GET n'affiche qu'une
 * confirmation : un scanner de liens qui ouvre l'URL ne désinscrit personne ; le POST retire le
 * consentement, ici et dans HubSpot.
 */
class MarketingConsentController extends Controller
{
    public function unsubscribe(Request $request, HubSpotLeadService $hubspot)
    {
        $email = mb_strtolower(trim((string) $request->query('email')));
        $language = in_array($request->query('lang'), ['fr', 'en'], true)
            ? $request->query('lang')
            : session('language', 'fr');
        app()->setLocale($language);

        if ($request->isMethod('get')) {
            return view('marketing.unsubscribe', ['email' => $email, 'done' => false]);
        }

        MarketingConsent::where('email', $email)->active()->update(['withdrawn_at' => now()]);

        // HubSpot après la réponse : une panne de l'API ne bloque pas la désinscription locale
        app()->terminating(function () use ($email, $hubspot) {
            try {
                $hubspot->withdrawMarketingConsent($email);
            } catch (\Throwable $e) {
                Log::warning('HubSpot consent withdrawal failed', ['error' => $e->getMessage()]);
            }
        });

        return view('marketing.unsubscribe', ['email' => $email, 'done' => true]);
    }
}
