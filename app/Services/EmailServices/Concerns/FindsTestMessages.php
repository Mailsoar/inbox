<?php

namespace App\Services\EmailServices\Concerns;

use App\Models\Test;
use App\Services\EmailServices\MailboxUnavailableException;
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

    /** Le message du test sous la forme rendue par le service. */
    abstract protected function parseFoundMessage($message): array;

    /**
     * Cherche l'email de chaque test en une seule session IMAP (T-047).
     *
     * @param  iterable<Test>  $tests
     * @return array<string, array> unique_id => email trouvé
     *
     * @throws MailboxUnavailableException connexion ou authentification impossible, erreur en cours de relevé
     */
    public function searchForTests(iterable $tests): array
    {
        $folders = $this->mappedFolders() ?: $this->defaultFolders();
        if ($folders === []) {
            Log::warning('IMAP: aucun dossier mappé, recherche impossible', ['account_id' => $this->account->id]);

            return [];
        }

        try {
            $this->connect();

            $found = [];
            foreach ($tests as $test) {
                $since = $this->searchSince($test);
                foreach ($folders as $folderName => $placement) {
                    $folder = $this->client->getFolder($folderName);
                    $message = $folder ? $this->findTestMessage($folder, $test->unique_id, $since) : null;
                    if ($message) {
                        $email = $this->parseFoundMessage($message);
                        $email['placement'] = $placement;
                        $email['folder'] = $folderName;
                        $found[$test->unique_id] = $email;
                        break;
                    }
                }
            }

            return $found;
        } catch (\Throwable $e) {
            throw MailboxUnavailableException::from($e);
        } finally {
            try {
                $this->disconnect();
            } catch (\Throwable) {
                // La session est déjà perdue
            }
        }
    }

    /** Recherche d'un seul test, sans exception : [] si rien n'est trouvé ou si la boîte est injoignable. */
    public function searchByUniqueId(string $uniqueId, $test = null): array
    {
        $test ??= Test::where('unique_id', $uniqueId)->first() ?? new Test(['unique_id' => $uniqueId]);

        try {
            $found = $this->searchForTests([$test]);
        } catch (MailboxUnavailableException $e) {
            Log::warning('IMAP: boîte injoignable', ['account_id' => $this->account->id, 'error' => $e->getMessage()]);

            return [];
        }

        return isset($found[$uniqueId]) ? [$found[$uniqueId]] : [];
    }

    /** Dossiers cherchés quand le compte n'a aucun mapping : aucun, sauf fournisseur aux noms connus. */
    protected function defaultFolders(): array
    {
        return [];
    }

    /** Début de la fenêtre de recherche : une heure avant la création du test, sept jours au plus. */
    protected function searchSince($test): Carbon
    {
        if (! $test || ! $test->created_at) {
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
