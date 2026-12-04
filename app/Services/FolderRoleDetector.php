<?php

namespace App\Services;

use App\Models\EmailAccount;
use App\Models\EmailFolderMapping;
use App\Models\EmailProvider;
use Illuminate\Support\Facades\Log;

/**
 * Détecte automatiquement les dossiers "Boîte de réception" et "Spam" d'un
 * compte IMAP, sans demander à l'utilisateur de les choisir.
 *
 * 1. Attribut RFC 6154 (SPECIAL-USE) \Junk renvoyé par le serveur dans LIST :
 *    fiable quelle que soit la langue (Outlook, Yahoo, GMX, iCloud…).
 * 2. À défaut, noms de dossiers connus, toutes langues confondues.
 */
class FolderRoleDetector
{
    /** Noms de dossiers spam connus (en minuscules), par ordre de préférence. */
    private const SPAM_NAMES = [
        'junk', 'junk email', 'junk e-mail', 'spam', 'bulk mail', 'bulk',
        'courrier indésirable', 'courriers indésirables', 'indésirables', 'pourriel', 'pourriels',
        'spamverdacht', 'unerwünscht', 'junk-e-mail',
        'correo no deseado', 'posta indesiderata', 'ongewenste e-mail',
        '[gmail]/spam',
    ];

    /**
     * @param  array<string, array{delimiter?: string, flags?: array}>  $list
     *                                                                         Résultat brut d'un LIST IMAP : [chemin => ['delimiter' => '/', 'flags' => [...]]]
     * @return array{inbox: ?string, spam: ?string}
     */
    public static function detect(array $list): array
    {
        $inbox = null;
        $spamByFlag = null;
        $spamByName = null;
        $spamNameRank = PHP_INT_MAX;

        foreach ($list as $path => $info) {
            $flags = array_map('strtolower', (array) ($info['flags'] ?? []));
            if (in_array('\\noselect', $flags, true) || in_array('\\nonexistent', $flags, true)) {
                continue;
            }

            $delimiter = $info['delimiter'] ?? '/';
            $fullName = self::decode((string) $path);
            // Webklex résout par chemin si le nom contient "/", sinon par nom
            // court : avec un autre séparateur ("INBOX.Spam"), on garde le nom court.
            $name = ($delimiter && $delimiter !== '/' && str_contains($fullName, $delimiter))
                ? substr($fullName, strrpos($fullName, $delimiter) + strlen($delimiter))
                : $fullName;
            $lower = mb_strtolower($fullName);

            if ($inbox === null && $lower === 'inbox') {
                $inbox = $name;
            }

            if ($spamByFlag === null && in_array('\\junk', $flags, true)) {
                $spamByFlag = $name;
            }

            // Comparer aussi le dernier segment (ex. "INBOX.Spam", "[Gmail]/Spam")
            $leaf = $delimiter !== '' && $delimiter !== null && str_contains($lower, $delimiter)
                ? substr($lower, strrpos($lower, $delimiter) + strlen($delimiter))
                : $lower;

            foreach ([$lower, $leaf] as $candidate) {
                $rank = array_search($candidate, self::SPAM_NAMES, true);
                if ($rank !== false && $rank < $spamNameRank) {
                    $spamByName = $name;
                    $spamNameRank = $rank;
                }
            }
        }

        return [
            'inbox' => $inbox ?? 'INBOX',
            'spam' => $spamByFlag ?? $spamByName,
        ];
    }

    /**
     * Interroge le serveur du compte et renvoie les dossiers détectés,
     * ou null si le service ne sait pas lister les dossiers.
     *
     * @return array{inbox: ?string, spam: ?string}|null
     */
    public static function detectForAccount(EmailAccount $account): ?array
    {
        $service = EmailServiceFactory::make($account);
        if (! method_exists($service, 'listFoldersWithFlags')) {
            return null;
        }

        return self::detect($service->listFoldersWithFlags());
    }

    /**
     * Crée les mappings Boîte de réception / Spam du compte s'il n'en a pas
     * encore. Ne lève jamais d'exception : en cas d'échec, l'utilisateur
     * pourra toujours configurer les dossiers à la main.
     *
     * @return bool true si les deux dossiers ont été configurés
     */
    public static function autoConfigure(EmailAccount $account): bool
    {
        if ($account->provider === 'gmail' || $account->folderMappings()->exists()) {
            return $account->folderMappings()->where('folder_type', 'spam')->exists();
        }

        try {
            $roles = self::detectForAccount($account);
        } catch (\Throwable $e) {
            Log::warning('Folder auto-detection failed', [
                'account_id' => $account->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        if (! $roles || ! $roles['spam']) {
            Log::info('Folder auto-detection: spam folder not found', [
                'account_id' => $account->id,
                'roles' => $roles,
            ]);

            return false;
        }

        $providerId = EmailProvider::where('name', $account->provider)->value('id');

        EmailFolderMapping::create([
            'email_account_id' => $account->id,
            'email_provider_id' => $providerId,
            'folder_type' => 'inbox',
            'folder_name' => $roles['inbox'],
            'display_name' => 'Boîte de réception',
            'is_additional_inbox' => false,
            'sort_order' => 0,
        ]);
        EmailFolderMapping::create([
            'email_account_id' => $account->id,
            'email_provider_id' => $providerId,
            'folder_type' => 'spam',
            'folder_name' => $roles['spam'],
            'display_name' => 'Spam/Indésirables',
            'is_additional_inbox' => false,
            'sort_order' => 1,
        ]);

        Log::info('Folders auto-configured', [
            'account_id' => $account->id,
            'inbox' => $roles['inbox'],
            'spam' => $roles['spam'],
        ]);

        return true;
    }

    /** Les noms de dossiers IMAP sont encodés en UTF-7 modifié. */
    private static function decode(string $name): string
    {
        if (! str_contains($name, '&')) {
            return $name;
        }
        $decoded = @mb_convert_encoding($name, 'UTF-8', 'UTF7-IMAP');

        return $decoded !== false && $decoded !== '' ? $decoded : $name;
    }
}
