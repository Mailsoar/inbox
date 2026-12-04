<?php

namespace App\Services\EmailServices\Concerns;

use App\Models\Test;
use App\Services\EmailServices\MailboxUnavailableException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Webklex\PHPIMAP\Exceptions\AuthFailedException;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;
use Webklex\PHPIMAP\Exceptions\RuntimeException as ImapRuntimeException;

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

    /**
     * Corps NOUVEAUX chargés au plus par dossier et par relevé pour chercher l'ID hors du sujet. Les
     * ID trouvés dans un corps sont gardés en cache : un message n'est lu qu'une fois, et le plafond
     * avance relevé après relevé au lieu de buter sur les 20 mêmes messages (revue r12).
     */
    protected int $bodyLimit = 20;

    /** Durée de vie des ID lus dans un corps (secondes) : au-delà de la fenêtre d'un test. */
    protected int $bodyIdsTtl = 6 * 3600;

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

    /**
     * Placement d'un dossier lu hors relevé (analyse de dossier dans l'admin) : la même table que
     * le relevé, puis un nom de dossier indésirable connu ; une seule règle au lieu d'une copie par
     * service (T-015).
     */
    protected function placementOfFolder(string $folder): string
    {
        return $this->mappedFolders()[$folder]
            ?? (in_array(strtolower($folder), ['junk', 'junk email', 'spam', 'bulk'], true) ? 'spam' : 'inbox');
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

                $scan = ['folder' => $folderName, 'since' => min(array_map(fn ($test) => $this->searchSince($test), $remaining))];
                $failed = 0;
                foreach ($remaining as $test) {
                    try {
                        $message = $this->findTestMessage($folder, $test, $scan);
                    } catch (\Throwable $e) {
                        $this->rethrowIfSessionLost($e);
                        $failed++;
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

                // Toutes les recherches du dossier ont échoué : il n'a pas été lu (revue r12)
                if ($failed === count($remaining)) {
                    $unreadable++;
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

    /** Messages de la RuntimeException webklex qui disent la connexion tombée. */
    private const LOST_SESSION_MESSAGES = ['empty response', 'failed to write', 'failed to send', 'connection closed', 'connection lost', 'broken pipe'];

    /**
     * Connexion coupée ou authentification refusée : la session entière est perdue. webklex signale
     * une connexion tombée par sa propre RuntimeException (« empty response », « failed to write »,
     * revue r12), mais la lève aussi pour un dossier absent : seuls ses messages de connexion, ou un
     * client déconnecté, perdent la session (revue r13).
     */
    private function rethrowIfSessionLost(\Throwable $e): void
    {
        if ($e instanceof ConnectionFailedException || $e instanceof AuthFailedException
            || $e instanceof MailboxUnavailableException) {
            throw $e;
        }
        if ($e instanceof ImapRuntimeException
            && collect(self::LOST_SESSION_MESSAGES)->contains(fn ($m) => str_contains(strtolower($e->getMessage()), $m))) {
            throw $e;
        }
        if ($this->client && method_exists($this->client, 'isConnected') && ! $this->client->isConnected()) {
            throw new MailboxUnavailableException('Session IMAP perdue : '.$e->getMessage(), previous: $e);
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
                // Message trouvé : chargé hors plafond, l'en-tête seul s'il a disparu (revue r12)
                return $this->fullMessage($folder, $message, $scan) ?: $message;
            }
        }

        // L'ID est souvent dans le corps : ID lus dans les corps des messages arrivés depuis la
        // création du test, chaque corps une seule fois (cache), au plus $bodyLimit nouveaux par relevé
        $arrivedFrom = $test->created_at ? Carbon::parse($test->created_at)->subMinutes(10) : null;
        foreach ($scan['headers'] as $message) {
            $date = $this->messageDate($message);
            if ($arrivedFrom && $date && $date->lt($arrivedFrom)) {
                continue;
            }

            $ids = $this->idsInBody($folder, $message, $scan);
            if ($ids !== null && in_array(strtoupper($uniqueId), $ids, true)) {
                return $this->fullMessage($folder, $message, $scan) ?: $message;
            }
        }

        return null;
    }

    /**
     * ID de test (MS-XXXXXX) cités par un message, sujet et corps ; null si le corps n'est pas encore
     * lu et que le plafond de ce relevé est atteint : il le sera à un relevé suivant.
     *
     * @return list<string>|null
     */
    private function idsInBody($folder, $message, array &$scan): ?array
    {
        $uid = $message->getUid();
        $key = 'imap-body-ids:'.$this->account->id.':'.md5((string) ($scan['folder'] ?? '')).':'.$uid;
        if (isset($scan['ids'][$uid])) {
            return $scan['ids'][$uid];
        }
        if (($cached = Cache::get($key)) !== null) {
            return $scan['ids'][$uid] = $cached;
        }
        if (($scan['fetched'] ?? 0) >= $this->bodyLimit) {
            return null;
        }

        $scan['fetched'] = ($scan['fetched'] ?? 0) + 1;
        $full = $this->fullMessage($folder, $message, $scan);
        if (! $full) {
            // Lecture échouée : rien en cache, le passage suivant réessaie (revue r13)
            return $scan['ids'][$uid] = [];
        }
        // Chaque partie lue à part : une partie texte illisible ne masque plus l'ID de la partie HTML
        // (revue r15). Rien de lisible du tout : marqueur d'échec ci-dessous.
        $parts = [];
        $unreadable = false;
        foreach (['getSubject', 'getTextBody', 'getHTMLBody'] as $part) {
            try {
                $parts[] = (string) $full->{$part}();
            } catch (\Throwable) {
                $unreadable = true;
            }
        }
        try {
            if ($parts === []) {
                throw new \RuntimeException('Aucune partie lisible');
            }
            preg_match_all('/MS-[A-Z0-9]{6}/i', implode(' ', $parts), $m);
            $ids = array_values(array_unique(array_map('strtoupper', $m[0])));
        } catch (\Throwable) {
            // Corps illisible : le même échec se répéterait à chaque passage et userait le plafond de
            // lectures ; gardé 15 min, puis réessayé (revue r14). Un message disparu (null) n'est pas gardé.
            Cache::put($key, [], min($this->bodyIdsTtl, 900));

            return $scan['ids'][$uid] = [];
        }
        // Une partie illisible : gardé 15 min comme un échec, puis relu (revue r14)
        Cache::put($key, $ids, $unreadable ? min($this->bodyIdsTtl, 900) : $this->bodyIdsTtl);

        return $scan['ids'][$uid] = $ids;
    }

    /** Le message complet (corps compris), gardé pour le dossier ; null s'il a disparu entre-temps. */
    private function fullMessage($folder, $message, array &$scan)
    {
        $uid = $message->getUid();
        if (array_key_exists($uid, $scan['bodies'] ?? [])) {
            return $scan['bodies'][$uid];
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
        // Partie par partie : une partie illisible ne cache plus l'ID d'une autre (revue r15)
        foreach ($withBody ? ['getSubject', 'getTextBody', 'getHTMLBody'] : ['getSubject'] as $part) {
            if (stripos($this->messagePart($message, $part), $uniqueId) !== false) {
                return true;
            }
        }

        return false;
    }

    /** Une partie du message (sujet, texte, HTML), vide si webklex ne sait pas la décoder. */
    protected function messagePart($message, string $getter): string
    {
        try {
            return (string) $message->{$getter}();
        } catch (\Throwable) {
            return '';
        }
    }
}
