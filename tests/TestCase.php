<?php

namespace Tests;

use App\Models\FilterRule;
use App\Services\EmailServices\ImapConnections;
use App\Services\SendingServerInspector;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

/**
 * Base test case. Refuses to run against any database but `inbox_testing`.
 *
 * The .env of this checkout points at the live dev database `inbox`, and several tests use
 * RefreshDatabase, which wipes the database it runs on. A cached configuration
 * (bootstrap/cache/config.php) makes Laravel ignore the values phpunit.xml sets, so the check
 * reads the connection actually resolved, not phpunit.xml.
 *
 * The check runs in createApplication(), right after the kernel boots: Laravel creates the
 * application BEFORE setUpTraits() runs RefreshDatabase. A check in setUp() after parent::setUp()
 * came too late — the database was already wiped when it threw (audit 2026-12-04, CRITICAL).
 */
abstract class TestCase extends BaseTestCase
{
    use CreatesApplication {
        createApplication as bootApplication;
    }

    /** The only database a test may touch. */
    private const TEST_DATABASE = 'inbox_testing';

    public function createApplication(): Application
    {
        $app = $this->bootApplication();

        $config = $app['config'];
        $connection = 'database.connections.'.$config->get('database.default');
        $database = $config->get($connection.'.database');
        // Une URL (DATABASE_URL) l'emporte sur la clé database à la connexion : la garde ne peut
        // pas la croire sur parole, elle refuse (revue de 6149d3a).
        if (filled($config->get($connection.'.url'))) {
            throw new RuntimeException('Tests refused: the default connection has a URL (DATABASE_URL), '
                .'which overrides "database". Unset it for the test run.');
        }
        if ($database !== self::TEST_DATABASE) {
            throw new RuntimeException(sprintf(
                'Tests refused: the default connection points at "%s", not "%s". '
                .'Run "php artisan config:clear" (a cached config ignores phpunit.xml) and check phpunit.xml.',
                $database,
                self::TEST_DATABASE,
            ));
        }

        return $app;
    }

    /** Aucune session IMAP réelle pendant les tests : un faux client doit être injecté (revue r12). */
    protected function setUp(): void
    {
        parent::setUp();
        ImapConnections::resolveUsing(fn () => throw new RuntimeException('Connexion IMAP réelle interdite pendant les tests'));
        ImapConnections::guardSocketsUsing(fn () => throw new RuntimeException('Connexion réelle interdite pendant les tests'));
        // Règles MX : pas de résolution DNS réelle, aucun MX sauf ce qu'un test déclare (T-064)
        FilterRule::$mxResolver = fn () => [];
        // DNS inverse du serveur d'envoi : requête « en échec », jamais le réseau (T-054)
        SendingServerInspector::$resolver = fn () => false;
    }

    protected function tearDown(): void
    {
        ImapConnections::resolveUsing(null);
        ImapConnections::guardSocketsUsing(null);
        FilterRule::$mxResolver = null;
        SendingServerInspector::$resolver = null;
        parent::tearDown();
    }
}
