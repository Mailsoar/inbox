<?php

namespace App\Services\EmailServices\Concerns;

use App\Models\Test;
use App\Services\EmailServices\MailboxUnavailableException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Webklex\PHPIMAP\Exceptions\AuthFailedException;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;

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
    /** En-têtes relus quand la recherche serveur ne donne rien. */
    protected int $scanLimit = 100;

    /** Corps chargés au plus par dossier et par relevé pour chercher l'ID hors du sujet. */
    protected int $bodyLimit = 20;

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
     * Cherche l'email de chaque test en une seule session IMAP (T-047), dossier par dossier : un
     * dossier n'est ouvert et relu qu'une fois pour tous les tests en attente. Une erreur sur un
     * dossier ou sur un test n'arrête pas les autres ; seule une session perdue, ou aucun dossier
     * lisible, rend la boîte injoignable (revue r11).
     *
     * @param  iterable<Test>  $tests
     * @return array<string, array> unique_id => email trouvé
     *
     * @throws MailboxUnavailableException connexion ou authentification impossible, session perdue
     */
    public function searchForTests(iterable $tests): array
    {
        $folders = $this->mappedFolders() ?: $this->defaultFolders();
        if ($folders === []) {
            Log::warning('IMAP: aucun dossier mappé, recherche impossible', ['account_id' => $this->account->id]);

            return [];
        }

        $tests = is_array($tests) ? $tests : iterator_to_array($tests, false);

        try {
            $this->connect();

            $found = [];
            $unreadable = 0;
            foreach ($folders as $folderName => $placement) {
                $remaining = array_filter($tests, fn ($test) => ! isset($found[$test->unique_id]));
                if ($remaining === []) {
                    break;
                }

                try {
                    $folder = $this->client->getFolder($folderName);
                } catch (\Throwable $e) {
                    $this->rethrowIfSessionLost($e);
                    $unreadable++;
                    Log::warning('IMAP: dossier illisible', ['account_id' => $this->account->id, 'folder' => $folderName, 'error' => $e->getMessage()]);

                    continue;
                }
                if (! $folder) {
                    $unreadable++;

                    continue;
                }

                $scan = ['since' => min(array_map(fn ($test) => $this->searchSince($test), $remaining))];
                foreach ($remaining as $test) {
                    try {
                        $message = $this->findTestMessage($folder, $test, $scan);
                    } catch (\Throwable $e) {
                        $this->rethrowIfSessionLost($e);
                        Log::warning('IMAP: recherche en échec pour un test', [
                            'account_id' => $this->account->id, 'folder' => $folderName, 'error' => $e->getMessage(),
                        ]);

                        continue;
                    }

                    if ($message) {
                        $email = $this->parseFoundMessage($message);
                        $email['placement'] = $placement;
                        $email['folder'] = $folderName;
                        $found[$test->unique_id] = $email;
                    }
                }
            }

            if ($found === [] && $unreadable === count($folders)) {
                throw new MailboxUnavailableException('Aucun dossier mappé n\'est lisible');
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

    /** Connexion coupée ou authentification refusée : la session entière est perdue. */
    private function rethrowIfSessionLost(\Throwable $e): void
    {
        if ($e instanceof ConnectionFailedException || $e instanceof AuthFailedException || $e instanceof MailboxUnavailableException) {
            throw $e;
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

    /**
     * Le message du test dans ce dossier, ou null. `$scan` est partagé par les tests du dossier :
     * les en-têtes récents ne sont lus qu'une fois, les corps déjà chargés ne le sont pas deux fois.
     */
    protected function findTestMessage($folder, $test, array &$scan)
    {
        $uniqueId = $test->unique_id;

        try {
            $hit = $folder->query()->since($this->searchSince($test))->text($uniqueId)->setFetchOrderDesc()->limit(1)->get()->first();
            if ($hit) {
                return $hit;
            }
        } catch (\Throwable $e) {
            $this->rethrowIfSessionLost($e);
            Log::debug('IMAP: recherche serveur refusée, relecture des messages récents', [
                'account_id' => $this->account->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Le serveur n'a rien trouvé (index en retard, corps non indexés) : en-têtes des messages
        // les plus récents, une seule fois par dossier
        $scan['headers'] ??= $folder->query()->since($scan['since'])->setFetchOrderDesc()
            ->limit($this->scanLimit)->setFetchBody(false)->get()->all();

        foreach ($scan['headers'] as $message) {
            if ($this->mentionsTestId($message, $uniqueId, withBody: false)) {
                return $this->fullMessage($folder, $message, $scan) ?? $message;
            }
        }

        // L'ID est souvent dans le corps : corps des messages arrivés depuis la création du test,
        // en nombre borné
        $arrivedFrom = $test->created_at ? Carbon::parse($test->created_at)->subMinutes(10) : null;
        foreach ($scan['headers'] as $message) {
            $date = $this->messageDate($message);
            if ($arrivedFrom && $date && $date->lt($arrivedFrom)) {
                continue;
            }

            $full = $this->fullMessage($folder, $message, $scan);
            if ($full === false) {
                break; // plafond de corps atteint pour ce dossier
            }
            if ($full && $this->mentionsTestId($full, $uniqueId)) {
                return $full;
            }
        }

        return null;
    }

    /**
     * Le message complet (corps compris), mis en cache pour le dossier ; null s'il a disparu
     * entre-temps, false quand le plafond de corps chargés est atteint.
     */
    private function fullMessage($folder, $message, array &$scan)
    {
        $uid = $message->getUid();
        if (array_key_exists($uid, $scan['bodies'] ?? [])) {
            return $scan['bodies'][$uid];
        }
        if (count($scan['bodies'] ?? []) >= $this->bodyLimit) {
            return false;
        }

        try {
            return $scan['bodies'][$uid] = $folder->query()->getMessageByUid($uid);
        } catch (\Throwable $e) {
            $this->rethrowIfSessionLost($e);

            return $scan['bodies'][$uid] = null;
        }
    }

    private function messageDate($message): ?Carbon
    {
        try {
            $date = $message->getDate();

            return is_object($date) && method_exists($date, 'toDate') ? $date->toDate() : Carbon::parse((string) $date);
        } catch (\Throwable) {
            return null;
        }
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
