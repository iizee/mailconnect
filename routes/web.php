<?php

use App\Http\Controllers\AuthenticatedSessionController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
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

Route::get('/ui-preview', function (Request $request): Response|RedirectResponse {
    abort_unless(app()->isLocal(), 404);

    if ($request->user() === null) {
        return redirect()->guest(route('login'));
    }

    Gate::authorize('active-admin');

    return response()->view('auth.ui-preview')->header('Cache-Control', 'no-store');
})->name('ui.preview');
