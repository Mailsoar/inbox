<?php

namespace App\Services\EmailServices;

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

        $auth = $e instanceof AuthFailedException || $e->getPrevious() instanceof AuthFailedException;

        return new self(($auth ? 'Authentification refusée : ' : 'Boîte injoignable : ').$e->getMessage(), $auth, $e);
    }
}
