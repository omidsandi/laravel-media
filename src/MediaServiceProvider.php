<?php

namespace Omidsandi\Media;

use Illuminate\Support\ServiceProvider;

class MediaServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (config('omid-media.routes', false)) {
            $this->loadRoutesFrom(__DIR__.'/../routes.php');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config.php' => config_path('omid-media.php'),
                __DIR__.'/../database' => database_path('migrations'),
            ], 'omid-media');
        }
    }
}
