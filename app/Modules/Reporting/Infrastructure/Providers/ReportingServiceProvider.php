<?php

namespace App\Modules\Reporting\Infrastructure\Providers;

use Illuminate\Support\ServiceProvider;

final class ReportingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../../Interfaces/Http/routes.php');
    }
}
