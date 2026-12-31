<?php

namespace PeterSowah\Heimdall\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use PeterSowah\Heimdall\Heimdall;
use PeterSowah\Heimdall\HeimdallServiceProvider;
use PeterSowah\Heimdall\Support\HostGuard;

abstract class TestCase extends OrchestraTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Heimdall::auth(fn () => true);
        HostGuard::resolveUsing(fn () => ['93.184.216.34']);
    }

    protected function tearDown(): void
    {
        HostGuard::resolveUsing(null);
        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [HeimdallServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('heimdall.domain', 'localhost');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        $app->afterResolving('migrator', function ($migrator) {
            $migrator->path(realpath(__DIR__.'/../vendor/orchestra/testbench-core/laravel/migrations'));
            $migrator->path(__DIR__.'/../database/migrations');
        });
    }
}
