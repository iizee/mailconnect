<?php

use App\Http\Controllers\AdminPreviewController;
use App\Http\Controllers\AuthenticatedSessionController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::get('/', [AuthenticatedSessionController::class, 'create']);
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:admin-login')->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    Route::get('/dashboard', [AuthenticatedSessionController::class, 'dashboard'])->name('dashboard');
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
});

Route::get('/ui-preview', [AdminPreviewController::class, 'show'])->name('ui.preview');
Route::post('/ui-preview/tools/{tool}', [AdminPreviewController::class, 'call'])->name('ui.preview.tool');
