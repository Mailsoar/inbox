<?php

namespace App\Services\EmailServices\Concerns;

use App\Models\Test;
use App\Services\EmailServices\MailboxUnavailableException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Recherche de l'email d'un test dans les dossiers IMAP mappés d'un compte (T-042, T-043).
 *
 * Le serveur cherche d'abord l'ID (TEXT : en-têtes et corps, selon ce que le serveur indexe).
 * S'il ne trouve rien, les sujets des messages les plus RÉCENTS de la fenêtre sont relus sans les
 * corps (l'index de certains serveurs, Outlook, prend du retard) ; s'il refuse la recherche, ces
 * messages sont relus en entier. webklex les rend par défaut du plus ancien au plus récent, et une
 * limite sur cet ordre ne voyait jamais l'email d'un test arrivé après les N premiers du jour.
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

    /**
     * Début de la fenêtre : la veille de la création du test, sept jours au plus. SINCE d'IMAP ne
     * compare que des dates, et le serveur peut dater en UTC : une heure de marge ne suffisait pas
     * autour de minuit.
     */
    protected function searchSince($test): Carbon
    {
        if (! $test || ! $test->created_at) {
            return now()->subDays(3)->startOfDay();
        }

        return max($test->created_at->copy()->subDay()->startOfDay(), now()->subDays(7)->startOfDay());
    }

    /** Le message du test dans ce dossier, ou null. */
    protected function findTestMessage($folder, string $uniqueId, \DateTimeInterface $since)
    {
        $searched = false;
        try {
            $hit = $folder->query()->since($since)->text($uniqueId)->setFetchOrderDesc()->limit(1)->get()->first();
            if ($hit) {
                return $hit;
            }
            $searched = true;
        } catch (\Throwable $e) {
            Log::debug('IMAP: recherche serveur refusée, relecture des messages récents', [
                'account_id' => $this->account->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Le cas normal d'un test en attente : le serveur n'a rien trouvé. Seuls les en-têtes sont
        // relus, puis le message retrouvé par son sujet est chargé en entier.
        $recent = $folder->query()->since($since)->setFetchOrderDesc()->limit($this->scanLimit)
            ->setFetchBody(! $searched)->get();
        foreach ($recent as $message) {
            if ($this->mentionsTestId($message, $uniqueId, withBody: ! $searched)) {
                return $searched ? $folder->query()->getMessageByUid($message->getUid()) : $message;
            }
        }

        return null;
    }

    /** L'ID apparaît dans le sujet (et le texte ou le HTML si chargés), quelle que soit la casse. */
    protected function mentionsTestId($message, string $uniqueId, bool $withBody = true): bool
    {
        try {
            $parts = $withBody ? [$message->getSubject(), $message->getTextBody(), $message->getHTMLBody()] : [$message->getSubject()];
            foreach ($parts as $part) {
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
