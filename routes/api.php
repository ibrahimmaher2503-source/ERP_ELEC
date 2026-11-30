<?php

use App\Modules\Attendance\Presentation\Api\EnsureMobileAttendanceAuth;
use App\Modules\Attendance\Presentation\Api\MobileAttendanceController;
use App\Modules\Attendance\Presentation\Api\MobileAuthController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    // Compatibility auth aliases under /api/v1/auth/*
    Route::post('auth/login', [MobileAuthController::class, 'login'])->middleware('throttle:attendance-login');
    Route::post('auth/logout', [MobileAuthController::class, 'logout'])
        ->middleware([EnsureMobileAttendanceAuth::class, 'throttle:attendance-write']);

    // Canonical versioned attendance endpoints under /api/v1/attendance/*
    Route::prefix('attendance')->group(function (): void {
        Route::post('auth/login', [MobileAuthController::class, 'login'])->middleware('throttle:attendance-login');

        Route::middleware([EnsureMobileAttendanceAuth::class])->group(function (): void {
            Route::post('auth/logout', [MobileAuthController::class, 'logout'])->middleware('throttle:attendance-write');
            Route::get('auth/me', [MobileAuthController::class, 'me'])->middleware('throttle:attendance-read');
            Route::get('devices', [MobileAuthController::class, 'devices'])->middleware('throttle:attendance-read');
            Route::delete('devices/{device}', [MobileAuthController::class, 'revokeDevice'])
                ->whereNumber('device')
                ->middleware('throttle:attendance-write');

            Route::get('today', [MobileAttendanceController::class, 'today'])->middleware('throttle:attendance-read');
            Route::get('locations', [MobileAttendanceController::class, 'locations'])->middleware('throttle:attendance-read');
            Route::post('check-in', [MobileAttendanceController::class, 'checkIn'])->middleware('throttle:attendance-write');
            Route::post('check-out', [MobileAttendanceController::class, 'checkOut'])->middleware('throttle:attendance-write');
            Route::get('history', [MobileAttendanceController::class, 'history'])->middleware('throttle:attendance-read');
            Route::get('summary', [MobileAttendanceController::class, 'summary'])->middleware('throttle:attendance-read');
            Route::get('exceptions', [MobileAttendanceController::class, 'exceptions'])->middleware('throttle:attendance-read');
            Route::post('exception', [MobileAttendanceController::class, 'submitException'])->middleware('throttle:attendance-write');
        });
    });
});
