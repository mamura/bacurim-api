<?php

use App\Modules\Reporting\Interfaces\Http\ReportsController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/organizations/{organization}/reports')->middleware(['api', 'auth:sanctum', 'auth.session.valid', 'tenant.context'])->group(function (): void {
    Route::get('financial-result', [ReportsController::class, 'result']);
    Route::get('financial-result/sources', [ReportsController::class, 'resultSources']);
    Route::get('cash-flow', [ReportsController::class, 'cashFlow']);
    Route::get('cash-flow/sources', [ReportsController::class, 'cashSources']);
});
