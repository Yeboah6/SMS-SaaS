<?php

use App\Http\Controllers\HealthCheckController;
use App\Http\Controllers\InvitationAcceptanceController;
use App\Http\Controllers\Onboarding\RegistrationController;
use App\Http\Middleware\ResolveSchoolTenant;
use App\Services\Onboarding\PublicRegistrationService;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');
Route::get('/health', HealthCheckController::class)->name('health')->withoutMiddleware(ResolveSchoolTenant::class);

// Invitation links open on the invited school's own domain; the token is looked up inside that school only.
Route::middleware('tenant.school')->group(function () {
    Route::get('/invitations/{token}', [InvitationAcceptanceController::class, 'show'])->name('invitations.show');
    Route::post('/invitations/{token}/accept', [InvitationAcceptanceController::class, 'accept'])->middleware('throttle:10,1')->name('invitations.accept');
});

// Public school registration (Phase 8), on the central platform hosts only. Nothing is created until the emailed link
// is opened; the same response is given whether or not the address already has an account.
Route::middleware('tenant.platform')->prefix('register')->name('register.')->group(function () {
    Route::get('/', [RegistrationController::class, 'show'])->name('show');
    Route::post('/steps/{step}', [RegistrationController::class, 'validateStep'])->whereIn('step', PublicRegistrationService::STEPS)
        ->middleware('throttle:registration-steps')->name('steps');
    Route::get('/subdomain', [RegistrationController::class, 'subdomain'])->middleware('throttle:registration-steps')->name('subdomain');
    Route::post('/', [RegistrationController::class, 'store'])->middleware('throttle:school-registration')->name('store');
    Route::get('/sent', [RegistrationController::class, 'sent'])->name('sent');
    Route::get('/confirm/{token}', [RegistrationController::class, 'confirmShow'])->name('confirm.show');
    Route::post('/confirm/{token}', [RegistrationController::class, 'confirm'])->middleware('throttle:10,1')->name('confirm');
    Route::get('/welcome', [RegistrationController::class, 'welcome'])->middleware(['auth', 'account.active'])->name('welcome');
});

// Authentication routes (login, logout, password reset) are registered by Laravel Fortify.
// Platform, school and portal routes are loaded from their own files in bootstrap/app.php.
