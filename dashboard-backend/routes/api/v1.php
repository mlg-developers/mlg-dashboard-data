<?php

use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Controllers\Api\V1\DashboardController;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ReportsController;
use App\Http\Controllers\Api\V1\SmsController;
use App\Http\Controllers\Api\V1\TvControlController;
use App\Http\Controllers\Api\V1\TvDashboardController;

/*
|--------------------------------------------------------------------------
| V1 API Routes
|--------------------------------------------------------------------------
*/

// Public Auth Routes
Route::post('/login', [AuthController::class, 'login']);

// Public Dashboard Routes (No Authentication Required)
Route::prefix('dashboard')->controller(DashboardController::class)->group(function () {
    Route::get('/stats', 'getStats');
    Route::get('/snapshot', 'getSnapshot');
    Route::get('/clinics', 'getClinicBreakdown');
    Route::get('/detailed-clinics', 'getDetailedClinicVisits');
    Route::get('/gaps', 'getGaps');
    Route::get('/pie-stats', 'getPieStats');
    Route::get('/chart-stats', 'getComparisonStats');
    Route::get('/check-updates', 'checkUpdates');
    Route::get('/service-trends', 'getServiceTrends');
    Route::get('/referral-stats', 'getReferralStats');
    Route::get('/gender-radar', 'getGenderRadarStats');
    Route::get('/pending-patients', 'getPendingPatients');
    Route::get('/total-opd', 'getTotalOpd');
    Route::get('/duplicated-data', 'getDuplicateVisits');
    Route::get('/top-diseases', 'getTopDiseases');
});

// Public TV display data (aggregated waiting-patient counts only, no patient records)
Route::get('/tv/clinics-today', [TvDashboardController::class, 'clinicsToday'])->middleware('throttle:120,1');

// SMS Delivery Callback (called by Kilakona — no auth)
Route::post('/sms/delivery-callback/{campaignId}', [SmsController::class, 'deliveryCallback']);

// Reports Routes
Route::prefix('dashboard/reports')->controller(ReportsController::class)->group(function () {
    Route::get('/pending', 'pending');
});

// Public Sync Routes (No Authentication Required)
Route::prefix('sync')->controller(SyncController::class)->group(function () {
    Route::get('/range', 'syncRange');
    Route::get('/enqueue/range', 'enqueueSyncRange');
    Route::get('/batch/{id}', 'batchStatus');
    Route::get('/reaggregate/range', 'reaggregateRange');
    Route::post('/repair-gaps', 'repairGaps');
    Route::post('/cancel-batch/{id}', 'cancelBatch');
    Route::post('/reset-state', 'resetSyncState');
    Route::get('/heal-data', 'healData');
    Route::get('/trigger/{date?}', 'triggerSync');
    Route::get('/{date?}', 'sync');
});

// Protected Routes (Authentication Required)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Authenticated exports
    Route::prefix('dashboard')->controller(DashboardController::class)->group(function () {
        Route::get('/pending-patients/export', 'exportPendingPatients');
    });

    // TV dashboard controls for accountants (roles checked in the controller)
    Route::prefix('tv/control')->controller(TvControlController::class)->group(function () {
        Route::get('/overview', 'overview');
        Route::put('/doctor', 'doctor');
        Route::put('/rule', 'rule');
        Route::put('/move', 'move');
    });

    // SMS Management Routes
    Route::prefix('sms')->controller(SmsController::class)->group(function () {
        Route::post('/send', 'send');
        Route::get('/campaigns', 'campaigns');
        Route::get('/duplicates', 'duplicates');
        Route::get('/campaigns/{id}/logs', 'campaignLogs');
        Route::get('/campaigns/{id}/status', 'status');
        Route::get('/balance', 'balance');
    });

    // Profile Routes
    Route::prefix('profile')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\ProfileController::class, 'show']);
        Route::put('/', [\App\Http\Controllers\Api\V1\ProfileController::class, 'update']);
    });
});
