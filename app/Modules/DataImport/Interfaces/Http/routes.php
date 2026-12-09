<?php

use App\Modules\DataImport\Interfaces\Http\ImportsController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/organizations/{organization}/imports')->middleware(['api', 'auth:sanctum', 'auth.session.valid', 'tenant.context'])->group(function (): void {
    Route::post('/', [ImportsController::class, 'upload']);
    Route::get('{batch}', [ImportsController::class, 'show'])->whereUuid('batch');
    Route::get('{batch}/rows', [ImportsController::class, 'rows'])->whereUuid('batch');
    Route::post('{batch}/mapping', [ImportsController::class, 'map'])->whereUuid('batch');
    Route::patch('{batch}/rows/{row}', [ImportsController::class, 'review'])->whereUuid(['batch', 'row']);
    Route::post('{batch}/confirmation', [ImportsController::class, 'confirm'])->whereUuid('batch');
});
