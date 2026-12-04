<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

/**
 * Base test case. Refuses to run against any database but `inbox_testing`.
 *
 * The .env of this checkout points at the live dev database `inbox`, and several tests use
 * RefreshDatabase, which wipes the database it runs on. A cached configuration
 * (bootstrap/cache/config.php) makes Laravel ignore the values phpunit.xml sets, so the check
 * reads the connection actually resolved, not phpunit.xml.
 */
abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /** The only database a test may touch. */
    private const TEST_DATABASE = 'inbox_testing';

    protected function setUp(): void
    {
        parent::setUp();

        $database = config('database.connections.'.config('database.default').'.database');
        if ($database !== self::TEST_DATABASE) {
            throw new RuntimeException(sprintf(
                'Tests refused: the default connection points at "%s", not "%s". '
                .'Run "php artisan config:clear" (a cached config ignores phpunit.xml) and check phpunit.xml.',
                $database,
                self::TEST_DATABASE,
            ));
        }
    }
}
