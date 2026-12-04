<?php

namespace App\Services\EmailServices;

use App\Services\MailboxConnectionGate;
use RuntimeException;
use Throwable;
use Webklex\PHPIMAP\Exceptions\AuthFailedException;

/**
 * La boîte n'a pas pu être relevée : panne, jeton refusé, quota du fournisseur. Ce n'est pas
 * « email non reçu » (T-044) : le job l'enregistre comme une erreur et réessaie au relevé suivant.
 */
class MailboxUnavailableException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $authFailure = false, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function from(Throwable $e): self
    {
        if ($e instanceof self) {
            return $e;
        }

        // Un refus IMAP (« NO [AUTHENTICATIONFAILED] … ») n'est pas rangé en AuthFailedException par
        // webklex : reconnu au texte, il est marqué refus d'authentification partout (revue r35)
        $auth = $e instanceof AuthFailedException || $e->getPrevious() instanceof AuthFailedException
            || MailboxConnectionGate::isAuthRefusal($e->getMessage());

        return new self(($auth ? 'Authentification refusée : ' : 'Boîte injoignable : ').$e->getMessage(), $auth, $e);
    }
}
