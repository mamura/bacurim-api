<?php

namespace App\Modules\DataImport\Infrastructure\Providers;

use App\Modules\DataImport\Application\Contracts\ImportFileReader;
use App\Modules\DataImport\Application\Contracts\ImportStore;
use App\Modules\DataImport\Infrastructure\Files\DelimitedSpreadsheetReader;
use App\Modules\DataImport\Infrastructure\Persistence\EloquentImportStore;
use Illuminate\Support\ServiceProvider;

final class DataImportServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ImportFileReader::class, DelimitedSpreadsheetReader::class);
        $this->app->bind(ImportStore::class, EloquentImportStore::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../../Interfaces/Http/routes.php');
    }
}
