<?php

namespace App\Services\EmailServices;

use App\Models\EmailAccount;
use App\Models\Test;
use App\Services\OAuthTokenService;

abstract class BaseEmailService implements EmailServiceInterface
{
    protected EmailAccount $account;

    protected ?OAuthTokenService $tokenService = null;

    public function __construct(EmailAccount $account)
    {
        $this->account = $account;
        $this->tokenService = new OAuthTokenService;
    }

    /**
     * Ensure the OAuth token is valid before making requests
     */
    protected function ensureValidToken(): void
    {
        if (! in_array($this->account->provider, ['gmail', 'outlook'])) {
            return;
        }

        if ($this->account->provider === 'outlook') {
            // For Microsoft accounts, use the comprehensive test and repair system
            $valid = $this->tokenService->testAndRepairConnection($this->account);
            $this->account->refresh();
        } else {
            $valid = $this->tokenService->ensureValidToken($this->account);
        }

        // Un jeton non renouvelable n'est pas « aucun email » : l'appelant le sait (T-044)
        if (! $valid) {
            throw new MailboxUnavailableException('Jeton OAuth invalide ou non renouvelable', authFailure: true);
        }
    }

    /**
     * Get the access token
     */
    protected function getAccessToken(): ?string
    {
        if (! $this->account->oauth_token) {
            return null;
        }

        try {
            return decrypt($this->account->oauth_token);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Get the password
     */
    protected function getPassword(): ?string
    {
        if (! $this->account->password) {
            return null;
        }

        try {
            return decrypt($this->account->password);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Cherche l'email de chaque test, une recherche par test.
     *
     * @param  iterable<Test>  $tests
     * @return array<string, array> unique_id => email trouvé
     */
    public function searchForTests(iterable $tests): array
    {
        $found = [];
        foreach ($tests as $test) {
            $results = $this->searchByUniqueId($test->unique_id, $test);
            if (! empty($results)) {
                $found[$test->unique_id] = $results[0];
            }
        }

        return $found;
    }

    /**
     * Default implementation for getRecentEmails
     */
    public function getRecentEmails(int $limit = 10): array
    {
        // Default implementation - should be overridden by child classes
        return [];
    }

    /**
     * Default implementation for getEmailsFromFolder
     */
    public function getEmailsFromFolder(string $folderName, int $limit = 10): array
    {
        // Default implementation - should be overridden by child classes
        return [];
    }
}
