<?php

use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PlaceholderController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->name('login.attempt');
});

Route::get('/two-factor', [TwoFactorController::class, 'show'])->name('two-factor.show');
Route::post('/two-factor', [TwoFactorController::class, 'verify'])
    ->middleware('throttle:10,1')
    ->name('two-factor.verify');

Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth')->name('logout');

Route::middleware(['auth', '2fa'])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/szolgaltatasok', [ServiceController::class, 'index'])->name('services.index');
    Route::post('/szolgaltatasok/{name}/{action}', [ServiceController::class, 'action'])
        ->whereIn('action', ['start', 'stop', 'restart', 'reload'])
        ->name('services.action');

    Route::get('/naplo', [AuditLogController::class, 'index'])->name('audit.index');

    Route::get('/beallitasok', [SettingsController::class, 'index'])->name('settings.index');
    Route::post('/beallitasok/jelszo', [SettingsController::class, 'updatePassword'])->name('settings.password');
    Route::post('/beallitasok/email', [SettingsController::class, 'updateEmail'])->name('settings.email');
    Route::post('/beallitasok/2fa/init', [SettingsController::class, 'totpInit'])->name('settings.totp.init');
    Route::post('/beallitasok/2fa/cancel', [SettingsController::class, 'totpCancel'])->name('settings.totp.cancel');
    Route::post('/beallitasok/2fa/enable', [SettingsController::class, 'totpEnable'])->name('settings.totp.enable');
    Route::post('/beallitasok/2fa/disable', [SettingsController::class, 'totpDisable'])->name('settings.totp.disable');
    Route::post('/beallitasok/2fa/recovery', [SettingsController::class, 'recoveryCodes'])->name('settings.totp.recovery');

    Route::get('/modul/{slug}', [PlaceholderController::class, 'show'])->name('module');
});
