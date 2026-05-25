<?php

namespace Firevel\Includes;

use Illuminate\Support\ServiceProvider as BaseServiceProvider;

/**
 * Service provider for the Includes package.
 *
 * Merges and publishes the package config and binds IncludesParser so that
 * resolving it from the container (app(IncludesParser::class)) yields an
 * instance pre-configured from config/includes.php.
 *
 * @package Firevel\Includes
 */
class ServiceProvider extends BaseServiceProvider
{
    /**
     * Register package services.
     *
     * @return void
     */
    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/includes.php', 'includes');

        // Bound (not singleton): the parser holds per-request state, so each
        // resolution must return a fresh instance.
        $this->app->bind(IncludesParser::class, function ($app) {
            $config = $app['config'];

            return new IncludesParser(
                (int) $config->get('includes.max_depth', 5),
                (string) $config->get('includes.on_disallowed', 'ignore'),
            );
        });
    }

    /**
     * Bootstrap package services.
     *
     * @return void
     */
    public function boot()
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/includes.php' => $this->app->configPath('includes.php'),
            ], 'includes-config');
        }
    }
}
