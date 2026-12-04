<?php

namespace App\Services\EmailServices\Concerns;

use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Recherche de l'email d'un test dans les dossiers IMAP mappés d'un compte (T-042, T-043).
 *
 * Le serveur cherche d'abord l'ID (TEXT couvre en-têtes et corps, HTML compris, sans tenir compte
 * de la casse). S'il refuse ou ne trouve rien, les messages les plus RÉCENTS de la fenêtre sont
 * relus : webklex les rend par défaut du plus ancien au plus récent, et une limite sur cet ordre
 * ne voyait jamais l'email d'un test arrivé après les N premiers de la journée.
 */
trait FindsTestMessages
{
    /** Messages relus quand la recherche serveur ne donne rien. */
    protected int $scanLimit = 100;

    /**
     * Dossiers à chercher et placement de chacun : Inbox mappée, boîtes additionnelles, spam.
     * Une boîte additionnelle s'ajoute à l'Inbox, elle ne la remplace pas.
     *
     * @return array<string, string> nom du dossier => placement
     */
    protected function mappedFolders(): array
    {
        $folders = [];

        if ($inbox = $this->account->getInboxFolder()) {
            $folders[$inbox] = 'inbox';
        }
        foreach ($this->account->getAdditionalInboxes() as $additional) {
            $folders[$additional->folder_name] ??= 'inbox';
        }
        if ($spam = $this->account->getSpamFolder()) {
            $folders[$spam] ??= 'spam';
        }

        return $folders;
    }

    /** Début de la fenêtre de recherche : une heure avant la création du test, sept jours au plus. */
    protected function searchSince($test): Carbon
    {
        if (! $test) {
            return now()->subDays(3);
        }

        return max($test->created_at->copy()->subHour(), now()->subDays(7));
    }

    /** Le message du test dans ce dossier, ou null. */
    protected function findTestMessage($folder, string $uniqueId, \DateTimeInterface $since)
    {
        try {
            $hit = $folder->query()->since($since)->text($uniqueId)->setFetchOrderDesc()->limit(1)->get()->first();
            if ($hit) {
                return $hit;
            }
        } catch (\Throwable $e) {
            Log::debug('IMAP: recherche serveur refusée, relecture des messages récents', [
                'account_id' => $this->account->id,
                'error' => $e->getMessage(),
            ]);
        }

        $recent = $folder->query()->since($since)->setFetchOrderDesc()->limit($this->scanLimit)->get();
        foreach ($recent as $message) {
            if ($this->mentionsTestId($message, $uniqueId)) {
                return $message;
            }
        }

        return null;
    }

    /** L'ID apparaît dans le sujet, le texte ou le HTML, quelle que soit la casse. */
    protected function mentionsTestId($message, string $uniqueId): bool
    {
        try {
            foreach ([$message->getSubject(), $message->getTextBody(), $message->getHTMLBody()] as $part) {
                if (stripos((string) $part, $uniqueId) !== false) {
                    return true;
                }
            }
        } catch (\Throwable) {
            // Un message illisible n'est pas celui du test
        }

        return false;
    }
}
