<?php

namespace App\Services;

use App\Models\EmailAccount;
use App\Services\EmailServices\EmailServiceInterface;
use App\Services\EmailServices\GenericImapService;
use App\Services\EmailServices\GmailService;
use App\Services\EmailServices\OutlookService;
use App\Services\EmailServices\YahooService;

class EmailServiceFactory
{
    /** Remplace la création des services dans les tests : aucune connexion réelle. */
    private static ?\Closure $resolver = null;

    public static function resolveUsing(?\Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * Create an email service instance based on the provider
     */
    public static function make(EmailAccount $account): EmailServiceInterface
    {
        if (self::$resolver) {
            return (self::$resolver)($account);
        }

        switch ($account->provider) {
            case 'gmail':
                // Use API for Gmail (IMAP OAuth2 is complex)
                // But the service only searches in mapped folders
                return new GmailService($account);

            case 'outlook':
                return self::makeOutlookService($account);

            case 'yahoo':
                return new YahooService($account);

            case 'imap':
            case 'generic_imap':  // Backward compatibility
                return new GenericImapService($account);

            default:
                throw new \Exception("Unknown email provider: {$account->provider}");
        }
    }

    /**
     * Determine which Outlook service to use based on the account domain
     */
    private static function makeOutlookService(EmailAccount $account): EmailServiceInterface
    {
        // Always use IMAP for Outlook (Graph API has delays)
        return new OutlookService($account);
    }
}
