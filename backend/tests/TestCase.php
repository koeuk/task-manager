<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Tests wipe and rebuild the database, so refuse to run on anything but the
     * throwaway in-memory one. A cached config (`php artisan config:cache`)
     * ignores phpunit.xml and would otherwise point them at the real database.
     * This runs before any migration.
     */
    public function createApplication()
    {
        $app = parent::createApplication();
        $default = $app['config']['database.default'];

        if ($default !== 'sqlite' || $app['config']["database.connections.{$default}.database"] !== ':memory:') {
            throw new RuntimeException('Refusing to run tests on a real database. Run `php artisan config:clear` first.');
        }

        return $app;
    }
}
