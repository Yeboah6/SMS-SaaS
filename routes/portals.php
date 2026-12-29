<?php

use App\Http\Controllers\Communication\AccountController;
use App\Http\Controllers\Communication\InboxController;
use App\Http\Controllers\Communication\NotificationController;
use App\Http\Controllers\Portal\ChildController;
use App\Http\Controllers\Portal\MyRecordController;
use App\Http\Controllers\Portal\PortalHomeController;
use App\Http\Controllers\Portal\PortalPaymentController;
use App\Http\Controllers\Portal\TeachingController;
use Illuminate\Support\Facades\Route;

/*
| Phase 12: the teacher, parent and student portals (route group: tenant.school, auth, account.active, school.member).
| Every page needs portal.access and then reads only the member's own records in this school: a teacher's classes
| through TeacherScope, a parent's children through the guardian link, a student's own record. A record that is not the
| member's own is "not found", whatever the URL says.
*/
Route::middleware('can:portal.access')->group(function () {
    Route::get('/', PortalHomeController::class)->name('home');

    Route::prefix('teaching')->name('teaching.')->group(function () {
        Route::get('/', [TeachingController::class, 'classes'])->name('classes');
        Route::get('/classes/{class}', [TeachingController::class, 'show'])->whereNumber('class')->name('classes.show');
        Route::get('/timetable', [TeachingController::class, 'timetable'])->name('timetable');
    });

    Route::prefix('children/{student}')->name('children.')->group(function () {
        Route::get('/', [ChildController::class, 'show'])->name('show');
        Route::get('/report-cards/{card}', [ChildController::class, 'reportCard'])->middleware('throttle:30,1')->name('report-cards.pdf');
        Route::get('/receipts/{payment}', [ChildController::class, 'receipt'])->middleware('throttle:30,1')->name('receipts.pdf');
        Route::get('/invoices/{invoice}', [ChildController::class, 'invoice'])->middleware('throttle:30,1')->name('invoices.pdf');
        Route::post('/payments', [PortalPaymentController::class, 'store'])->middleware('throttle:payment-checkout')->name('payments.store');
    });

    Route::prefix('payments/{checkout}')->name('payments.')->group(function () {
        Route::get('/', [PortalPaymentController::class, 'show'])->name('show');
        Route::get('/return', [PortalPaymentController::class, 'return'])->middleware(['no.prefetch', 'throttle:30,1'])->name('return');
        Route::post('/refresh', [PortalPaymentController::class, 'refresh'])->middleware('throttle:30,1')->name('refresh');
    });

    Route::prefix('my')->name('my.')->group(function () {
        Route::get('/', [MyRecordController::class, 'show'])->name('show');
        Route::get('/report-cards/{card}', [MyRecordController::class, 'reportCard'])->middleware('throttle:30,1')->name('report-cards.pdf');
        Route::get('/receipts/{payment}', [MyRecordController::class, 'receipt'])->middleware('throttle:30,1')->name('receipts.pdf');
        Route::get('/invoices/{invoice}', [MyRecordController::class, 'invoice'])->middleware('throttle:30,1')->name('invoices.pdf');
    });

    Route::get('/announcements', [InboxController::class, 'index'])->name('inbox.index');
    Route::get('/announcements/{announcement}', [InboxController::class, 'show'])->middleware('no.prefetch')->name('inbox.show');

    Route::prefix('notifications')->name('notifications.')->group(function () {
        Route::get('/', [NotificationController::class, 'index'])->name('index');
        Route::post('/read-all', [NotificationController::class, 'readAll'])->name('read-all');
        Route::post('/{notification}/read', [NotificationController::class, 'read'])->name('read');
    });

    Route::prefix('account')->name('account.')->group(function () {
        Route::get('/', [AccountController::class, 'show'])->name('show');
        Route::put('/profile', [AccountController::class, 'updateProfile'])->name('profile');
        Route::put('/password', [AccountController::class, 'updatePassword'])->middleware('throttle:6,1')->name('password');
        Route::put('/preferences', [AccountController::class, 'updatePreferences'])->name('preferences');
        Route::put('/contact', [AccountController::class, 'updateContact'])->name('contact');
    });
});
