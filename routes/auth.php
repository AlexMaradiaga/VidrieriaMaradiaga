<?php

use App\Modules\Access\UI\Http\Controllers\AuthenticatedSessionController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    Route::post('/i', [AuthenticatedSessionController::class, 'store']);

    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->name('login.store');
});

Route::post('/s', [AuthenticatedSessionController::class, 'destroy'])->middleware('auth');

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

Route::match(['get', 'post'], '/session/activity', fn (Request $request) =>
    response()->json($request->attributes->get('idleSession'))
        ->header('Cache-Control', 'no-store'))
    ->middleware(['auth', 'active'])
    ->name('session.activity');
