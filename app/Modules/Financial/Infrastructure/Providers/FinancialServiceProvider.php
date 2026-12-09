<?php

namespace App\Modules\Financial\Infrastructure\Providers;

use App\Modules\Financial\Application\Contracts\FinancialCalendar;
use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\Contracts\FinancialIds;
use App\Modules\Financial\Application\Contracts\FinancialTransaction;
use App\Modules\Financial\Application\Contracts\Persistence\EconomicRecordRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialAccountLedger;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialAccountRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialCategoryRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialCommitmentRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialCorrectionWriter;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialFactStore;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialLifecycleWriter;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialMovementRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialRealizationRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialTransferRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FutureCommitmentStore;
use App\Modules\Financial\Application\Contracts\Persistence\ImportSourceStore;
use App\Modules\Financial\Application\Contracts\Persistence\OwnerDistributionStore;
use App\Modules\Financial\Application\Contracts\PublicApi\FinancialImportGateway;
use App\Modules\Financial\Application\Contracts\PublicApi\FinancialReadModel;
use App\Modules\Financial\Application\FinancialImportService;
use App\Modules\Financial\Application\FinancialReadService;
use App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories\EloquentEconomicRecordRepository;
use App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories\EloquentFinancialAccountLedger;
use App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories\EloquentFinancialAccountRepository;
use App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories\EloquentFinancialCategoryRepository;
use App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories\EloquentFinancialCommitmentRepository;
use App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories\EloquentFinancialCorrectionWriter;
use App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories\EloquentFinancialFactStore;
use App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories\EloquentFinancialLifecycleWriter;
use App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories\EloquentFinancialMovementRepository;
use App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories\EloquentFinancialRealizationRepository;
use App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories\EloquentFinancialTransferRepository;
use App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories\EloquentFutureCommitmentStore;
use App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories\EloquentImportSourceStore;
use App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories\EloquentOwnerDistributionStore;
use App\Modules\Financial\Infrastructure\Services\AuthorizedFinancialTransaction;
use App\Modules\Financial\Infrastructure\Services\ConfiguredFinancialCalendar;
use App\Modules\Financial\Infrastructure\Services\SystemFinancialClock;
use App\Modules\Financial\Infrastructure\Services\UuidFinancialIds;
use Illuminate\Support\ServiceProvider;

final class FinancialServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(FinancialTransaction::class, AuthorizedFinancialTransaction::class);
        $this->app->bind(FinancialRealizationRepository::class, EloquentFinancialRealizationRepository::class);
        $this->app->bind(FinancialMovementRepository::class, EloquentFinancialMovementRepository::class);
        $this->app->bind(FinancialLifecycleWriter::class, EloquentFinancialLifecycleWriter::class);
        $this->app->bind(FinancialCorrectionWriter::class, EloquentFinancialCorrectionWriter::class);
        $this->app->bind(FinancialCalendar::class, ConfiguredFinancialCalendar::class);
        $this->app->bind(FinancialTransferRepository::class, EloquentFinancialTransferRepository::class);
        $this->app->bind(FinancialAccountLedger::class, EloquentFinancialAccountLedger::class);
        $this->app->bind(FutureCommitmentStore::class, EloquentFutureCommitmentStore::class);
        $this->app->bind(FinancialImportGateway::class, FinancialImportService::class);
        $this->app->bind(ImportSourceStore::class, EloquentImportSourceStore::class);
        $this->app->bind(FinancialReadModel::class, FinancialReadService::class);
        $this->app->bind(FinancialFactStore::class, EloquentFinancialFactStore::class);
        $this->app->bind(OwnerDistributionStore::class, EloquentOwnerDistributionStore::class);
        $this->app->bind(FinancialClock::class, SystemFinancialClock::class);
        $this->app->bind(FinancialIds::class, UuidFinancialIds::class);
        $this->app->bind(FinancialCategoryRepository::class, EloquentFinancialCategoryRepository::class);
        $this->app->bind(EconomicRecordRepository::class, EloquentEconomicRecordRepository::class);
        $this->app->bind(FinancialCommitmentRepository::class, EloquentFinancialCommitmentRepository::class);
        $this->app->bind(FinancialAccountRepository::class, EloquentFinancialAccountRepository::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../../Interfaces/Http/routes.php');
    }
}
