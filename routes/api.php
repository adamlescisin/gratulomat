<?php

use App\Http\Controllers\Api\StripeWebhookController;
use App\Http\Controllers\Api\WorkerApiController;
use App\Http\Controllers\Site\WizardController;
use App\Http\Middleware\WorkerToken;
use Illuminate\Support\Facades\Route;

// Bez relací a CSRF (prefix /api).
Route::get('/slug-check', [WizardController::class, 'slugCheck'])->middleware('throttle:60,1,slug');
Route::post('/quote', [WizardController::class, 'quote'])->middleware('throttle:120,1,quote');
Route::post('/stripe/webhook', StripeWebhookController::class);

Route::middleware(WorkerToken::class)->prefix('worker')->group(function () {
    Route::get('/ping', [WorkerApiController::class, 'ping']);
    Route::get('/jobs', [WorkerApiController::class, 'jobs']);
    Route::get('/jobs/{job}/source', [WorkerApiController::class, 'source']);
    Route::get('/jobs/{job}/package', [WorkerApiController::class, 'package']);
    Route::get('/backup/database', [WorkerApiController::class, 'backupDatabase']);
    Route::get('/backup/manifest', [WorkerApiController::class, 'backupManifest']);
    Route::get('/backup/file', [WorkerApiController::class, 'backupFile']);
    Route::post('/backup/report', [WorkerApiController::class, 'backupReport']);
    Route::post('/jobs/{job}/chunk', [WorkerApiController::class, 'chunk']);
    Route::post('/jobs/{job}/done', [WorkerApiController::class, 'done']);
    Route::post('/jobs/{job}/failed', [WorkerApiController::class, 'failed']);
});
