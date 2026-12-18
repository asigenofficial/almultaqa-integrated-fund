<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\FundController;
use App\Http\Controllers\ManagementController;
use App\Http\Controllers\PublicFundController;
use App\Http\Controllers\UploadController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->group(function (): void {
    Route::prefix('public')->middleware('throttle:fund-public')->group(function (): void {
        Route::get('fund', [PublicFundController::class, 'overview']);
        Route::get('news', [PublicFundController::class, 'news']);
        Route::get('news/{slug}', [PublicFundController::class, 'article']);
        Route::get('showcase/{section}', [PublicFundController::class, 'showcase'])->whereIn('section', ['achievements', 'library']);
        Route::post('donations', [PublicFundController::class, 'donation'])->middleware('throttle:fund-submission');
        Route::post('payments/checkout', [FinanceController::class, 'checkout'])->middleware('throttle:fund-submission');
        Route::get('payments/{id}', [FinanceController::class, 'receipt'])->middleware('throttle:fund-receipt');
        Route::post('payments/webhook', [FinanceController::class, 'webhook'])->middleware('throttle:fund-webhook');
    });
    Route::get('csrf', [AuthController::class, 'csrf']);
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:20,1');
    Route::post('session/bridge', [AuthController::class, 'bridge'])->middleware('throttle:10,1');
    Route::middleware(['shared.admin:any', 'throttle:fund-private'])->group(function (): void {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
    });
    Route::middleware(['shared.admin', 'throttle:fund-private'])->group(function (): void {
        Route::get('dashboard', DashboardController::class);
        Route::get('options', [ManagementController::class, 'options']);
        Route::get('finance/reports', [FinanceController::class, 'reports']);
        Route::get('finance/export', [FinanceController::class, 'export']);
        Route::get('finance/payments', [FinanceController::class, 'attempts']);
        Route::get('finance/settings', [FinanceController::class, 'settings']);
        Route::put('finance/settings', [FinanceController::class, 'updateSettings']);
        Route::post('finance/payments/{id}/sync', [FinanceController::class, 'syncAttempt'])->whereUuid('id');
        Route::get('donations/{id}/proof', [FinanceController::class, 'proof'])->whereNumber('id')->name('fund.proof');
        Route::post('donations/{id}/sync', [FinanceController::class, 'sync'])->whereNumber('id');
        Route::get('fund/about', [FundController::class, 'show']);
        Route::put('fund/about', [FundController::class, 'update']);
        Route::get('fund/sections', [FundController::class, 'sections']);
        Route::put('fund/sections', [FundController::class, 'updateSections']);
        Route::post('uploads', [UploadController::class, 'store']);
        Route::post('categories', [ManagementController::class, 'category']);
        Route::post('donations/{id}/status', [ManagementController::class, 'donationStatus'])->whereNumber('id');
        Route::get('{resource}', [ManagementController::class, 'index'])->whereIn('resource', array_keys(config('management')));
        Route::post('{resource}', [ManagementController::class, 'store'])->whereIn('resource', array_keys(config('management')));
        Route::get('{resource}/{id}', [ManagementController::class, 'show'])->whereIn('resource', array_keys(config('management')))->whereNumber('id');
        Route::put('{resource}/{id}', [ManagementController::class, 'update'])->whereIn('resource', array_keys(config('management')))->whereNumber('id');
        Route::delete('{resource}/{id}', [ManagementController::class, 'destroy'])->whereIn('resource', array_keys(config('management')))->whereNumber('id');
    });
});
Route::get('api/media/{filename}', [UploadController::class, 'publicImage'])->name('media.public');
Route::view('/{path?}', 'app')->where('path', '^(?!api/|media/|build/).*$')->name('management.app');
