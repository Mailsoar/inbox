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
     *
     * @throws MailboxUnavailableException when the token cannot be validated or refreshed
     */
    protected function ensureValidToken(): void
    {
        if (! in_array($this->account->provider, ['gmail', 'outlook'])) {
            return;
        }

        $this->tokenService->lastFailureTransient = false;
        if ($this->account->provider === 'outlook') {
            // For Microsoft accounts, use the comprehensive test and repair system
            $valid = $this->tokenService->testAndRepairConnection($this->account);
            $this->account->refresh();
        } else {
            $valid = $this->tokenService->ensureValidToken($this->account);
        }

        // Un jeton non renouvelable n'est pas « aucun email » : l'appelant le sait (T-044). Un échec
        // passager (réseau, 5xx du fournisseur) n'est pas un refus : pas de pause de la boîte (T-046)
        if (! $valid) {
            $transient = $this->tokenService->lastFailureTransient;
            throw new MailboxUnavailableException($transient
                ? 'Renouvellement du jeton OAuth impossible pour l\'instant : '.$this->tokenService->lastError
                : 'Jeton OAuth invalide ou non renouvelable', authFailure: ! $transient);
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
