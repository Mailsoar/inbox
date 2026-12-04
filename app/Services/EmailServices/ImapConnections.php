<?php

namespace App\Services\EmailServices;

use App\Models\EmailAccount;
use Closure;

/**
 * Point d'injection des connexions IMAP des services : les tests y branchent un faux client, et la
 * classe de base des tests y refuse toute connexion réelle. Sans lui, un second relevé après le
 * disconnect() d'un premier rouvrait une vraie session vers le fournisseur (revue r12).
 */
final class ImapConnections
{
    private static ?Closure $resolver = null;

    /** @param Closure(EmailAccount): object|null $resolver null rétablit les connexions réelles */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /** Le client fourni par le point d'injection, ou null pour une connexion réelle. */
    public static function resolve(EmailAccount $account): ?object
    {
        return self::$resolver ? (self::$resolver)($account) : null;
    }
}
