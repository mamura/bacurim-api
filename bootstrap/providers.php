<?php

use App\Modules\DataImport\Infrastructure\Providers\DataImportServiceProvider;
use App\Modules\Financial\Infrastructure\Providers\FinancialServiceProvider;
use App\Modules\IdentityAccess\Infrastructure\Providers\IdentityAccessServiceProvider;
use App\Modules\Organizations\Infrastructure\Providers\OrganizationsServiceProvider;
use App\Modules\Reporting\Infrastructure\Providers\ReportingServiceProvider;
use App\Providers\AppServiceProvider;

return [
    ReportingServiceProvider::class,
    DataImportServiceProvider::class,
    FinancialServiceProvider::class,
    IdentityAccessServiceProvider::class,
    AppServiceProvider::class,
    OrganizationsServiceProvider::class,
];
