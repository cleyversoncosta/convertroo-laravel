<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo\Tests;

use Cleyverson\Convertroo\ConvertrooServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [ConvertrooServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('convertroo.url', 'https://convertroo.test/');
        $app['config']->set('convertroo.key', 'test-key');
        $app['config']->set('convertroo.list', null);
        $app['config']->set('convertroo.tags', []);
        $app['config']->set('convertroo.confirmed', false);
        $app['config']->set('convertroo.retries', 2);
        $app['config']->set('convertroo.retry_delay_ms', 0);
    }
}
