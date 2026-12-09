<?php

use App\Http\Controllers\OperationsController;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json(['status' => 'ok']);
})->name('api.v1.health');

Route::get('/operations/{operation}', OperationsController::class)->where('operation', 'ready|metrics')->name('api.v1.operations');
