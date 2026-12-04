<?php

namespace App\Services\EmailServices;

use App\Models\Test;
use App\Services\EmailServices\Concerns\FindsTestMessages;
use Illuminate\Support\Facades\Log;
use Webklex\PHPIMAP\ClientManager;

class YahooService extends BaseEmailService
{
    use FindsTestMessages;

    private $client;

    /**
     * Test the connection to Yahoo
     */
    public function testConnection(): array
    {
        try {
            $this->connect();

            // Test getting folders
            $folders = $this->client->getFolders();

            $this->disconnect();

            return [
                'success' => true,
                'details' => [
                    'folders_count' => count($folders),
                    'folders' => array_map(fn ($f) => $f->name, $folders->toArray()),
                ],
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Search for emails by unique ID
     */
    public function searchByUniqueId(string $uniqueId, $test = null): array
    {
        try {
            $this->connect();

            $results = [];

            $folders = $this->mappedFolders();
            if ($folders === []) {
                // Noms standard de Yahoo quand le compte n'a pas encore de mapping
                $folders = ['Inbox' => 'inbox', 'Bulk' => 'spam'];
            }

            $since = $this->searchSince($test ?? Test::where('unique_id', $uniqueId)->first());
            foreach ($folders as $folderName => $placement) {
                $folderResults = $this->searchInFolder($folderName, $uniqueId, $placement, $since);
                if (! empty($folderResults)) {
                    $results = $folderResults;
                    break;
                }
            }

            $this->disconnect();

            return $results;

        } catch (\Exception $e) {
            \Log::error('Yahoo searchByUniqueId error: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Get email details
     */
    public function getEmail(string $messageId): ?array
    {
        try {
            $this->connect();

            $inboxFolder = $this->account->getInboxFolder() ?? 'Inbox';

            try {
                $folder = $this->client->getFolder($inboxFolder);
                if ($folder) {
                    $message = $folder->messages()->getMessageByUid($messageId);

                    if ($message) {
                        $email = $this->parseMessage($message);
                        $this->disconnect();

                        return $email;
                    }
                }
            } catch (\Exception $e) {
                \Log::debug("Yahoo: Could not get email from {$inboxFolder}: ".$e->getMessage());
            }

            $this->disconnect();

            return null;
        } catch (\Exception $e) {
            \Log::error('Yahoo getEmail error: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Get raw headers
     */
    public function getRawHeaders(string $messageId, ?string $folderName = null): ?string
    {
        try {
            $this->connect();

            // If folder is specified, try that first
            if ($folderName) {
                try {
                    $folder = $this->client->getFolder($folderName);
                    if ($folder) {
                        $message = $folder->messages()->getMessageByUid($messageId);
                        if ($message) {
                            $headers = $message->getHeader()->raw;
                            $this->disconnect();

                            return $headers;
                        }
                    }
                } catch (\Exception $e) {
                    // Continue to search in other folders
                }
            }

            // Try all available folders
            $allFolders = $this->client->getFolders();

            foreach ($allFolders as $folder) {
                try {
                    $message = $folder->messages()->getMessageByUid($messageId);
                    if ($message) {
                        $headers = $message->getHeader()->raw;
                        $this->disconnect();

                        return $headers;
                    }
                } catch (\Exception $e) {
                    // Continue to next folder
                }
            }

            $this->disconnect();

            return null;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Get recent emails from inbox
     */
    public function getRecentEmails(int $limit = 10): array
    {
        try {
            $this->connect();

            $emails = [];

            // Try different folder names for inbox (Yahoo uses "Inbox")
            $inboxNames = ['Inbox', 'INBOX', 'inbox'];
            $folder = null;

            foreach ($inboxNames as $folderName) {
                try {
                    $folder = $this->client->getFolder($folderName);
                    if ($folder) {
                        break;
                    }
                } catch (\Exception $e) {
                    continue;
                }
            }

            if (! $folder) {
                // If no standard inbox found, get first folder
                $folders = $this->client->getFolders();
                if ($folders && count($folders) > 0) {
                    $folder = $folders->first();
                }
            }

            if ($folder) {
                // Get recent messages
                $messages = $folder->messages()
                    ->all()
                    ->limit($limit)
                    ->get();

                foreach ($messages as $message) {
                    try {
                        $date = $message->getDate();
                        if ($date) {
                            if (is_string($date)) {
                                $dateStr = $date;
                            } elseif ($date instanceof \DateTime || $date instanceof \DateTimeInterface) {
                                $dateStr = $date->format('Y-m-d H:i:s');
                            } else {
                                // Si c'est un objet Attribute de PHPIMAP
                                $dateStr = (string) $date;
                            }
                        } else {
                            $dateStr = null;
                        }

                        $emails[] = [
                            'id' => $message->getUid(),
                            'subject' => (string) $message->getSubject(),
                            'date' => $dateStr,
                            'from' => $message->getFrom()[0]->mail ?? '',
                        ];
                    } catch (\Exception $e) {
                        // Skip this message if there's an error
                        continue;
                    }
                }
            }

            $this->disconnect();

            return $emails;
        } catch (\Exception $e) {
            \Log::error('Error getting recent emails: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Get emails from specific folder
     */

    /**
     * Connect to Yahoo IMAP
     */
    private function connect(): void
    {
        if ($this->client) {
            return;
        }

        $config = [
            'host' => 'imap.mail.yahoo.com',
            'port' => 993,
            'encryption' => 'ssl',
            'validate_cert' => true,
            'username' => $this->account->email,
            'password' => $this->getPassword(),
            'protocol' => 'imap',
            'authentication' => 'NORMAL',
        ];

        $cm = new ClientManager;
        $this->client = $cm->make($config);
        $this->client->connect();
    }

    /**
     * Disconnect from IMAP
     */
    private function disconnect(): void
    {
        if ($this->client) {
            $this->client->disconnect();
            $this->client = null;
        }
    }

    /**
     * Parse IMAP message to array
     */
    private function parseMessage($message): array
    {
        // Handle date formatting
        $date = $message->getDate();
        $dateStr = null;

        if ($date) {
            if (is_string($date)) {
                $dateStr = $date;
            } elseif ($date instanceof \DateTime || $date instanceof \DateTimeInterface) {
                $dateStr = $date->format('Y-m-d H:i:s');
            } else {
                // For PHPIMAP Attribute objects, convert to string
                $dateStr = (string) $date;
            }
        }

        // Get subject safely
        $subject = '';
        try {
            $subjectObj = $message->getSubject();
            if (is_string($subjectObj)) {
                $subject = $subjectObj;
            } else {
                $subject = (string) $subjectObj;
            }
        } catch (\Exception $e) {
            $subject = '';
        }

        // Get from safely
        $from = '';
        try {
            $fromArray = $message->getFrom();
            if ($fromArray && is_array($fromArray) && count($fromArray) > 0) {
                $from = $fromArray[0]->mail ?? '';
            }
        } catch (\Exception $e) {
            $from = '';
        }

        // Get headers safely
        $headers = '';
        try {
            $headerObj = $message->getHeader();
            if ($headerObj && property_exists($headerObj, 'raw')) {
                $headers = $headerObj->raw;
            }
        } catch (\Exception $e) {
            $headers = '';
        }

        return [
            'uid' => $message->getUid(),
            'subject' => $subject,
            'from' => $from,
            'date' => $dateStr,
            'placement' => 'inbox',
            'headers' => $headers,
            'body' => $message->getTextBody() ?: '',
            'html_body' => $message->getHTMLBody() ?: '',
        ];
    }

    /**
     * Liste brute des dossiers avec leurs attributs IMAP (\Junk, \Sent…),
     * utilisée pour détecter automatiquement le dossier spam.
     *
     * @return array<string, array{delimiter: string, flags: array}>
     */
    public function listFoldersWithFlags(): array
    {
        $this->connect();
        try {
            return $this->client->getConnection()->folders('', '*')->validatedData();
        } finally {
            $this->disconnect();
        }
    }

    /**
     * Get available folders
     */
    public function getFolders(): array
    {
        try {
            $this->connect();

            $folders = [];
            $imapFolders = $this->client->getFolders();

            foreach ($imapFolders as $folder) {
                $folders[] = [
                    'name' => $folder->name,
                    'full_name' => $folder->full_name,
                    'messages' => $folder->messages()->all()->count(),
                ];
            }

            $this->disconnect();

            return $folders;
        } catch (\Exception $e) {
            Log::error('Yahoo getFolders error: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Get emails from specific folder
     */
    public function getEmailsFromFolder(string $folderName, int $limit = 10): array
    {
        try {
            $this->connect();

            $emails = [];

            // Map common folder names to Yahoo folder names
            $folderMap = [
                'SPAM' => 'Bulk',
                'JUNK' => 'Bulk',
                'SENT' => 'Sent',
                'DRAFT' => 'Draft',
                'TRASH' => 'Trash',
                'INBOX' => 'Inbox',  // Yahoo uses "Inbox" not "INBOX"
            ];

            $actualFolderName = $folderMap[strtoupper($folderName)] ?? $folderName;

            try {
                $folder = $this->client->getFolder($actualFolderName);
                if ($folder) {
                    $messages = $folder->messages()
                        ->all()
                        ->limit($limit)
                        ->get();

                    foreach ($messages as $message) {
                        $email = $this->parseMessage($message);
                        $email['id'] = $message->getUid();
                        $email['folder'] = $folderName;

                        // Set placement based on folder
                        if (in_array($actualFolderName, ['Bulk', 'Spam', 'Junk'])) {
                            $email['placement'] = 'spam';
                        }

                        $emails[] = $email;
                    }
                }
            } catch (\Exception $e) {
                Log::debug("Error accessing Yahoo folder {$actualFolderName}: ".$e->getMessage());
            }

            $this->disconnect();

            return $emails;

        } catch (\Exception $e) {
            Log::error('Yahoo getEmailsFromFolder error: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Search for emails in a specific folder with optimized strategy
     */
    private function searchInFolder(string $folderName, string $uniqueId, string $placement, \DateTimeInterface $since): array
    {
        try {
            $folder = $this->client->getFolder($folderName);
            if (! $folder) {
                return [];
            }

            $message = $this->findTestMessage($folder, $uniqueId, $since);
            if (! $message) {
                return [];
            }

            $email = $this->parseMessage($message);
            $email['placement'] = $placement;
            $email['folder'] = $folderName;

            return [$email];
        } catch (\Exception $e) {
            \Log::debug("Yahoo: erreur de recherche dans {$folderName}: ".$e->getMessage());

            return [];
        }
    }
}
