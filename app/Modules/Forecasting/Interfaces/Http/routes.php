<?php

use App\Modules\Forecasting\Interfaces\Http\ForecastController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/organizations/{organization}/forecast')->middleware(['api', 'auth:sanctum', 'auth.session.valid', 'tenant.context'])->group(function (): void {
    Route::get('/', [ForecastController::class, 'show']);
    Route::get('{month}/sources', [ForecastController::class, 'sources'])->where('month', '[1-9][0-9]{3}-(0[1-9]|1[0-2])');
});
