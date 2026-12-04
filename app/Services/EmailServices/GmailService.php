<?php

namespace App\Services\EmailServices;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GmailService extends BaseEmailService
{
    private const CONNECT_TIMEOUT = 5;

    private const TIMEOUT = 15;

    /**
     * Cherche l'email de chaque test : un jeton, une requête de recherche par test.
     *
     * @return array<string, array> unique_id => email trouvé
     *
     * @throws MailboxUnavailableException jeton refusé, quota, panne de l'API (T-044)
     */
    public function searchForTests(iterable $tests): array
    {
        $labelQuery = $this->mappedLabelQuery();
        if ($labelQuery === null) {
            Log::warning('Gmail: aucun dossier mappé, recherche impossible', ['account_id' => $this->account->id]);

            return [];
        }

        $token = $this->accessToken();
        $found = [];
        foreach ($tests as $test) {
            $query = '(subject:'.$test->unique_id.' OR '.$test->unique_id.') '.$labelQuery;
            $list = $this->api($token, 'messages', ['q' => $query, 'maxResults' => 5]);

            foreach ($list['messages'] ?? [] as $message) {
                $full = $this->api($token, 'messages/'.$message['id']);
                if ($full === []) {
                    continue;
                }
                $email = $this->parseGmailMessage($full);
                $email['placement'] = $this->placementFromLabels($full['labelIds'] ?? []);
                $found[$test->unique_id] = $email;
                break;
            }
        }

        return $found;
    }

    /**
     * Search emails by unique ID ([] when nothing is found or the mailbox is unavailable)
     */
    public function searchByUniqueId(string $uniqueId, $test = null): array
    {
        try {
            $found = $this->searchForTests([$test ?? (object) ['unique_id' => $uniqueId]]);
        } catch (MailboxUnavailableException $e) {
            Log::warning('Gmail: boîte injoignable', ['account_id' => $this->account->id, 'error' => $e->getMessage()]);

            return [];
        }

        return isset($found[$uniqueId]) ? [$found[$uniqueId]] : [];
    }

    /** Requête de libellés des dossiers mappés, ou null sans mapping exploitable. */
    private function mappedLabelQuery(): ?string
    {
        $labels = [];
        $mappings = $this->account->folderMappings()
            ->whereIn('folder_type', ['inbox', 'spam', 'additional_inbox'])
            ->get();

        foreach ($mappings as $mapping) {
            $folderName = $mapping->folder_name;
            $label = $this->personalLabel($mapping);

            // Libellé personnel d'abord : un nom contenant « Social » ou « Spam » désigne ce libellé,
            // pas l'onglet ou le dossier du même mot (revue r22)
            if ($label !== null) {
                $labels[] = 'label:'.$label;

                continue;
            }

            if (stripos($folderName, 'SPAM') !== false) {
                $labels[] = 'in:spam';
            } elseif (stripos($folderName, 'Updates') !== false) {
                $labels[] = 'category:updates';
            } elseif (stripos($folderName, 'Promotions') !== false) {
                $labels[] = 'category:promotions';
            } elseif (stripos($folderName, 'Social') !== false) {
                $labels[] = 'category:social';
            } elseif (stripos($folderName, 'Forums') !== false) {
                $labels[] = 'category:forums';
            } elseif (stripos($folderName, 'Primary') !== false) {
                $labels[] = 'category:primary';
            } elseif (stripos($folderName, 'INBOX') !== false && ! str_contains($folderName, '(')) {
                $labels[] = 'in:inbox';
            }
        }

        return $labels === [] ? null : '('.implode(' OR ', array_unique($labels)).')';
    }

    /**
     * Libellé personnel d'une boîte additionnelle, au format de la recherche Gmail (minuscules, tout
     * caractère hors lettres, signes combinants, chiffres et _ en tiret) ; null pour un dossier système (TRASH, SENT,
     * [Gmail]/…) ou un autre type de dossier. Rien d'autre n'entre dans la requête (T-046, revue r21).
     */
    private function personalLabel($mapping): ?string
    {
        $name = trim((string) $mapping->folder_name);
        // Pseudo-dossiers « INBOX (…) » et noms nus d'onglet (« Promotions ») : traités par les mots-clés.
        // « Inbox Clients » reste un libellé personnel (revue r23)
        if ($mapping->folder_type !== 'additional_inbox' || str_starts_with($name, '[Gmail]') || preg_match('/^INBOX\s*\(/i', $name)
            || in_array(strtoupper($name), ['INBOX', 'TRASH', 'SENT', 'DRAFT', 'IMPORTANT', 'STARRED', 'UNREAD', 'SPAM', 'CHAT',
                'PRIMARY', 'PROMOTIONS', 'SOCIAL', 'UPDATES', 'FORUMS'], true)) {
            return null;
        }
        // Forme composée d'abord ; les signes combinants (devanagari, thaï, voyelles) restent (revue r22)
        $name = class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($name, \Normalizer::FORM_C) : $name;
        $label = trim((string) preg_replace('/[^\p{L}\p{M}\p{N}_]+/u', '-', mb_strtolower($name)), '-');

        return $label === '' ? null : $label;
    }

    private function placementFromLabels(array $labels): string
    {
        return match (true) {
            in_array('SPAM', $labels) => 'spam',
            in_array('CATEGORY_PROMOTIONS', $labels) => 'promotions',
            in_array('CATEGORY_UPDATES', $labels) => 'updates',
            in_array('CATEGORY_FORUMS', $labels) => 'forums',
            in_array('CATEGORY_SOCIAL', $labels) => 'social',
            default => 'inbox',
        };
    }

    /**
     * Jeton d'accès valide (le jeton stocké peut être le JSON complet de Google ou le jeton seul).
     *
     * @throws MailboxUnavailableException
     */
    private function accessToken(): string
    {
        $this->ensureValidToken();

        $stored = $this->getAccessToken();
        $decoded = is_string($stored) ? json_decode($stored, true) : null;
        $token = is_array($decoded) ? ($decoded['access_token'] ?? null) : $stored;

        if (! is_string($token) || $token === '') {
            throw new MailboxUnavailableException('Aucun jeton Gmail', authFailure: true);
        }

        return $token;
    }

    /**
     * Appel GET de l'API Gmail, borné dans le temps (T-046).
     *
     * @throws MailboxUnavailableException jeton refusé (401, 403 hors quota), quota (429), panne
     */
    private function api(string $token, string $path, array $query = []): array
    {
        try {
            $response = Http::withToken($token)->acceptJson()
                ->connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::TIMEOUT)
                ->get('https://gmail.googleapis.com/gmail/v1/users/me/'.$path, $query);
        } catch (ConnectionException $e) {
            throw new MailboxUnavailableException('API Gmail injoignable : '.$e->getMessage(), previous: $e);
        }

        if ($response->successful()) {
            return $response->json() ?? [];
        }

        // Message supprimé entre la liste et sa lecture : absent, pas une panne de la boîte
        if ($response->status() === 404) {
            return [];
        }

        $reason = strtolower((string) $response->json('error.errors.0.reason', ''));
        $quota = str_contains($reason, 'ratelimit') || str_contains($reason, 'limitexceeded') || str_contains($reason, 'quota');
        $auth = $response->status() === 401 || ($response->status() === 403 && ! $quota);

        throw new MailboxUnavailableException("API Gmail : HTTP {$response->status()}".($reason ? " ({$reason})" : ''), $auth);
    }

    /**
     * Get email details
     */
    public function getEmail(string $messageId): ?array
    {
        try {
            return $this->parseGmailMessage($this->api($this->accessToken(), 'messages/'.$messageId));
        } catch (MailboxUnavailableException) {
            return null;
        }
    }

    /**
     * Get raw headers
     */
    public function getRawHeaders(string $messageId): ?string
    {
        try {
            $message = $this->api($this->accessToken(), 'messages/'.$messageId, ['format' => 'raw']);
        } catch (MailboxUnavailableException) {
            return null;
        }

        $rawData = base64_decode(str_replace(['-', '_'], ['+', '/'], $message['raw'] ?? ''));
        $headerEnd = strpos($rawData, "\r\n\r\n");

        return $headerEnd !== false ? substr($rawData, 0, $headerEnd) : $rawData;
    }

    /**
     * Parse Gmail message to array
     */
    private function parseGmailMessage(array $message): array
    {
        $headers = $message['payload']['headers'] ?? [];
        $subject = '';
        $from = '';
        $date = '';
        $messageId = '';

        foreach ($headers as $header) {
            switch (strtolower($header['name'])) {
                case 'subject':
                    $subject = $header['value'];
                    break;
                case 'from':
                    $from = $header['value'];
                    break;
                case 'date':
                    $date = $header['value'];
                    break;
                case 'message-id':
                    $messageId = $header['value'];
                    break;
            }
        }

        // Get body
        $body = $this->extractBody($message['payload'] ?? []);

        // Get raw headers
        $rawHeaders = $this->extractRawHeaders($headers);

        return [
            'message_id' => $messageId,
            'subject' => $subject,
            'from' => $from,
            'date' => $date,
            'body' => $body['text'] ?? '',
            'html_body' => $body['html'] ?? '',
            'headers' => $rawHeaders,
            'folder' => 'INBOX',
            'has_attachments' => $this->hasAttachments($message['payload'] ?? []),
        ];
    }

    /**
     * Extract body from payload
     */
    private function extractBody(array $payload): array
    {
        $text = '';
        $html = '';

        if (isset($payload['parts'])) {
            foreach ($payload['parts'] as $part) {
                if ($part['mimeType'] === 'text/plain' && isset($part['body']['data'])) {
                    $text = base64_decode(str_replace(['-', '_'], ['+', '/'], $part['body']['data']));
                } elseif ($part['mimeType'] === 'text/html' && isset($part['body']['data'])) {
                    $html = base64_decode(str_replace(['-', '_'], ['+', '/'], $part['body']['data']));
                }
            }
        } elseif (isset($payload['body']['data'])) {
            $content = base64_decode(str_replace(['-', '_'], ['+', '/'], $payload['body']['data']));
            if ($payload['mimeType'] === 'text/html') {
                $html = $content;
            } else {
                $text = $content;
            }
        }

        return ['text' => $text, 'html' => $html];
    }

    /**
     * Extract raw headers string
     */
    private function extractRawHeaders(array $headers): string
    {
        $rawHeaders = '';
        foreach ($headers as $header) {
            $rawHeaders .= $header['name'].': '.$header['value']."\r\n";
        }

        return $rawHeaders;
    }

    /**
     * Check if message has attachments
     */
    private function hasAttachments(array $payload): bool
    {
        if (isset($payload['parts'])) {
            foreach ($payload['parts'] as $part) {
                if (isset($part['filename']) && ! empty($part['filename'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Test the connection
     */
    public function testConnection(): array
    {
        try {
            $profile = $this->api($this->accessToken(), 'profile');
        } catch (MailboxUnavailableException $e) {
            return ['status' => false, 'message' => $e->getMessage()];
        }

        return [
            'status' => true,
            'message' => 'Connected to Gmail',
            'details' => [
                'email' => $profile['emailAddress'] ?? '',
                'messages' => $profile['messagesTotal'] ?? 0,
            ],
        ];
    }

    /**
     * Get emails from a specific folder/label
     */
    public function getEmailsFromFolder(string $folderName, int $limit = 10): array
    {
        try {
            $accessToken = $this->accessToken();

            // Map folder names to Gmail labels
            $labelMap = [
                'INBOX' => 'INBOX',
                'INBOX (Primary)' => 'CATEGORY_PERSONAL',
                'INBOX (Promotions)' => 'CATEGORY_PROMOTIONS',
                'INBOX (Social)' => 'CATEGORY_SOCIAL',
                'INBOX (Updates)' => 'CATEGORY_UPDATES',
                'INBOX (Forums)' => 'CATEGORY_FORUMS',
                'SPAM' => 'SPAM',
                'TRASH' => 'TRASH',
                'SENT' => 'SENT',
                'DRAFT' => 'DRAFT',
                'IMPORTANT' => 'IMPORTANT',
                'STARRED' => 'STARRED',
                'UNREAD' => 'UNREAD',
            ];

            $label = $labelMap[$folderName] ?? $folderName;

            // Build query based on label
            $query = '';
            if ($label === 'INBOX') {
                $query = 'in:inbox';
            } elseif ($label === 'SPAM') {
                $query = 'in:spam';
            } elseif ($label === 'TRASH') {
                $query = 'in:trash';
            } elseif ($label === 'SENT') {
                $query = 'in:sent';
            } elseif ($label === 'DRAFT') {
                $query = 'in:drafts';
            } elseif (strpos($label, 'CATEGORY_') === 0) {
                $query = 'category:'.strtolower(str_replace('CATEGORY_', '', $label));
            } else {
                $query = 'label:'.$label;
            }

            $data = $this->api($accessToken, 'messages', ['q' => $query, 'maxResults' => $limit]);
            $emails = [];

            foreach ($data['messages'] ?? [] as $msg) {
                $message = $this->api($accessToken, 'messages/'.$msg['id']);
                $parsed = $this->parseGmailMessage($message);
                $parsed['id'] = $msg['id'];
                $parsed['uid'] = $msg['id'];
                $parsed['folder'] = $folderName;
                $parsed['headers'] = $this->extractHeadersFromGmailMessage($message);
                $emails[] = $parsed;
            }

            return $emails;

        } catch (\Exception $e) {
            Log::error('Gmail: Error in getEmailsFromFolder', [
                'folder' => $folderName,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Extract headers from Gmail message
     */
    private function extractHeadersFromGmailMessage(array $message): string
    {
        $headers = [];
        $payload = $message['payload'] ?? [];
        $messageHeaders = $payload['headers'] ?? [];

        foreach ($messageHeaders as $header) {
            $name = $header['name'] ?? '';
            $value = $header['value'] ?? '';
            if ($name) {
                $headers[] = "{$name}: {$value}";
            }
        }

        return implode("\r\n", $headers);
    }
}
