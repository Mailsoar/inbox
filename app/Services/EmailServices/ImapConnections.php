<?php

namespace App\Services\EmailServices;

use App\Models\EmailAccount;
use Closure;
use Webklex\PHPIMAP\ClientManager;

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

    /** Client IMAP : celui du point d'injection, sinon un vrai client webklex (T-065). */
    public static function make(EmailAccount $account, array $config): object
    {
        return self::resolve($account) ?? (new ClientManager)->make($config);
    }

    private static ?Closure $socketGuard = null;

    /** @param Closure(string): void|null $guard appelé avant chaque socket ; les tests y lèvent une exception */
    public static function guardSocketsUsing(?Closure $guard): void
    {
        self::$socketGuard = $guard;
    }

    /**
     * Socket vers un serveur IMAP ou SMTP (test d'un fournisseur dans l'admin), soumise à la même
     * garde que les clients : aucune connexion réelle pendant les tests (T-065).
     *
     * @return resource|false
     */
    public static function openSocket(string $address, ?int &$errno, ?string &$errstr, int $timeout, $context = null)
    {
        if (self::$socketGuard) {
            (self::$socketGuard)($address);
        }

        return @stream_socket_client($address, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context ?? stream_context_create());
    }
}
