<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\ServiceProvider;

class ConvertrooServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/convertroo.php', 'convertroo');

        $this->app->singleton(ConvertrooClient::class, function ($app) {
            $config = (array) $app['config']->get('convertroo', []);
            $track = (array) ($config['track'] ?? []);

            return new ConvertrooClient(
                $app->make(Factory::class),
                $config,
                empty($track['enabled']) ? null : new ContactTracker(
                    $app['db'],
                    $track['connection'] ?? null,
                    (string) ($track['table'] ?? 'convertroo_contacts'),
                    (int) ($track['resend_after_days'] ?? 0),
                    sha1(($config['url'] ?? '') . '|' . ($config['key'] ?? '')),
                ),
                $app->bound('cache.store') ? $app['cache.store'] : null,
                $app->bound('events') ? $app['events'] : null,
                match (true) {
                    empty($config['log']['enabled']) || ! $app->bound('log') => null,
                    empty($config['log']['channel']) => $app['log'],
                    default => $app['log']->channel($config['log']['channel']),
                },
            );
        });

        $this->app->alias(ConvertrooClient::class, 'convertroo');
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        if ($this->app['config']->get('convertroo.track.enabled')) {
            $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        }

        $this->publishes([
            __DIR__ . '/../config/convertroo.php' => config_path('convertroo.php'),
        ], 'convertroo-config');

        $this->publishes([
            __DIR__ . '/../database/migrations' => database_path('migrations'),
        ], 'convertroo-migrations');
    }
}
