<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Tests refresh the database, so refuse to run against anything that is not a dedicated testing database.
     */
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        if ($connection === 'mysql' && ! str_ends_with($database, '_testing')) {
            throw new RuntimeException("Refusing to run tests against database [{$database}]. Test databases must end with \"_testing\".");
        }
    }
}
