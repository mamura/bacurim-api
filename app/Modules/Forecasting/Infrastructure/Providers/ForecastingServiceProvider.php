<?php

namespace App\Modules\Forecasting\Infrastructure\Providers;

use Illuminate\Support\ServiceProvider;

final class ForecastingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../../Interfaces/Http/routes.php');
    }
}
