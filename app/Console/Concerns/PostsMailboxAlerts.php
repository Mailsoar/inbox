<?php

namespace App\Console\Concerns;

use App\Models\EmailAccount;
use Illuminate\Support\Facades\Http;

/**
 * Alertes Slack du canal technique : commandes de contrôle des boîtes, échec définitif d'un retrait
 * de consentement HubSpot.
 * La classe qui l'utilise fournit `$this->logger` (LoggerService).
 */
trait PostsMailboxAlerts
{
    private function providerName(EmailAccount $account): string
    {
        return ['gmail' => 'Gmail', 'outlook' => 'Outlook'][$account->provider] ?? ucfirst((string) $account->provider);
    }

    /** Échappement imposé par Slack pour le texte mrkdwn. */
    private function escapeSlack(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /**
     * Publie dans le canal technique, au format des autres outils
     * (« [AEDA] … »). Un échec Slack ne doit pas interrompre la vérification.
     */
    private function notifySlack(string $text): bool
    {
        $token = config('services.slack_feedback.bot_token');
        $channel = config('services.slack_feedback.alerts_channel_id');

        if (! $token || ! $channel) {
            $this->logger->warning('Slack alert skipped: bot token or alerts channel not configured');

            return false;
        }

        try {
            $response = Http::withToken($token)
                ->timeout(10)
                ->post('https://slack.com/api/chat.postMessage', [
                    'channel' => $channel,
                    'text' => '[Inbox] '.$text,
                    'unfurl_links' => false,
                ]);

            if ($response->json('ok')) {
                return true;
            }

            $this->logger->error('Slack alert failed', ['error' => $response->json('error', 'HTTP '.$response->status())]);
        } catch (\Throwable $e) {
            $this->logger->error('Slack alert failed', ['error' => $e->getMessage()]);
        }

        return false;
    }
}
