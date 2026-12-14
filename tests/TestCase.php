<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        if (config('database.default') === 'pgsql' && ! str_ends_with((string) $app->make('db')->connection()->getDatabaseName(), '_test')) {
            throw new \RuntimeException('PostgreSQL tests require a dedicated database ending in _test.');
        }

        return $app;
    }
}
