<?php

use App\Enums\Onboarding\OnboardingStep;
use App\Enums\People\StaffCategory;
use App\Http\Controllers\School\Academic\ClassController;
use App\Http\Controllers\School\Academic\SubjectController;
use App\Http\Controllers\School\AccessController;
use App\Http\Controllers\School\BillingController;
use App\Http\Controllers\School\DashboardController;
use App\Http\Controllers\School\InvitationController;
use App\Http\Controllers\School\MemberController;
use App\Http\Controllers\School\OnboardingController;
use App\Http\Controllers\School\People\AdmissionController;
use App\Http\Controllers\School\People\GuardianController;
use App\Http\Controllers\School\People\StaffController;
use App\Http\Controllers\School\People\StudentController;
use App\Http\Controllers\School\People\StudentImportController;
use App\Http\Controllers\School\People\StudentRecordController;
use App\Http\Controllers\School\RoleController;
use App\Http\Controllers\School\Settings\AcademicYearController;
use App\Http\Controllers\School\Settings\GradingSystemController;
use App\Http\Controllers\School\Settings\PeopleSettingsController;
use App\Http\Controllers\School\Settings\SettingsController;
use App\Http\Controllers\School\SubscriptionController;
use App\Services\Configuration\SchoolConfigurationService;
use Illuminate\Support\Facades\Route;

Route::get('/', DashboardController::class)->middleware('can:school.dashboard.view')->name('dashboard');

Route::middleware('can:users.manage')->group(function () {
    Route::get('/access', AccessController::class)->name('access.index');
    Route::post('/invitations', [InvitationController::class, 'store'])->name('invitations.store');
    Route::delete('/invitations/{invitation}', [InvitationController::class, 'destroy'])->name('invitations.destroy');
    Route::post('/members/{membership}/suspend', [MemberController::class, 'suspend'])->name('members.suspend');
    Route::post('/members/{membership}/reinstate', [MemberController::class, 'reinstate'])->name('members.reinstate');
    Route::post('/members/{membership}/revoke', [MemberController::class, 'revoke'])->name('members.revoke');
});

Route::middleware('can:roles.manage')->group(function () {
    Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
    Route::put('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');
    Route::post('/members/{membership}/roles', [MemberController::class, 'assignRole'])->name('members.roles.assign');
    Route::delete('/members/{membership}/roles/{role}', [MemberController::class, 'removeRole'])->name('members.roles.remove');
});

// The school's own subscription (Phase 6). The school is always the tenant of the request.
Route::get('/subscription', [SubscriptionController::class, 'show'])->middleware('can:subscription.view')->name('subscription.show');
Route::middleware(['can:subscription.manage', 'throttle:30,1'])->prefix('subscription')->name('subscription.')->group(function () {
    Route::post('/trial', [SubscriptionController::class, 'startTrial'])->name('trial');
    Route::post('/', [SubscriptionController::class, 'subscribe'])->name('subscribe');
    Route::post('/upgrade', [SubscriptionController::class, 'upgrade'])->name('upgrade');
    Route::post('/downgrade', [SubscriptionController::class, 'downgrade'])->name('downgrade');
    Route::post('/changes/{change}/cancel', [SubscriptionController::class, 'cancelChange'])->name('changes.cancel');
    Route::post('/cancel', [SubscriptionController::class, 'cancel'])->name('cancel');
    Route::post('/addons', [SubscriptionController::class, 'purchaseAddon'])->name('addons.purchase');
});

// Billing (Phase 7): invoices, provider-hosted checkout, payment status and receipts. Amounts come from the invoice;
// nothing here can mark a payment as paid without the provider confirming it.
Route::middleware('can:subscription.view')->prefix('billing')->name('billing.')->group(function () {
    Route::get('/', [BillingController::class, 'index'])->name('index');
    Route::get('/invoices/{invoice}', [BillingController::class, 'invoice'])->name('invoices.show');
    Route::get('/invoices/{invoice}/pdf', [BillingController::class, 'invoicePdf'])->name('invoices.pdf');
    Route::get('/receipts/{receipt}/pdf', [BillingController::class, 'receiptPdf'])->name('receipts.pdf');
    Route::get('/payments/{payment}', [BillingController::class, 'show'])->name('payments.show');
    Route::get('/payments/{payment}/return', [BillingController::class, 'return'])->middleware('throttle:30,1')->name('payments.return');
    Route::post('/payments/{payment}/refresh', [BillingController::class, 'refresh'])->middleware('throttle:30,1')->name('payments.refresh');
});
Route::post('/billing/invoices/{invoice}/pay', [BillingController::class, 'pay'])
    ->middleware(['can:subscription.pay', 'throttle:payment-checkout'])->name('billing.invoices.pay');

// Onboarding and school configuration (Phase 8). Everything needs school.settings.manage; the services check it again,
// and choosing a plan additionally needs subscription.manage (checked by the subscription service).
$steps = array_map(fn (OnboardingStep $step) => $step->value, OnboardingStep::cases());

Route::middleware('can:school.settings.manage')->group(function () use ($steps) {
    Route::prefix('onboarding')->name('onboarding.')->group(function () use ($steps) {
        Route::get('/', [OnboardingController::class, 'index'])->name('index');
        Route::post('/plan', [OnboardingController::class, 'plan'])->middleware('throttle:30,1')->name('plan');
        Route::post('/complete', [OnboardingController::class, 'complete'])->name('complete');
        Route::get('/{step}', [OnboardingController::class, 'show'])->whereIn('step', $steps)->name('show');
        Route::put('/{step}', [OnboardingController::class, 'update'])->whereIn('step', $steps)->middleware('throttle:30,1')->name('update');
        Route::post('/{step}/skip', [OnboardingController::class, 'skip'])->whereIn('step', $steps)->name('skip');
    });

    Route::prefix('settings')->name('settings.')->group(function () {
        Route::get('/', [SettingsController::class, 'index'])->name('index');
        Route::get('/profile', [SettingsController::class, 'profile'])->name('profile');
        Route::put('/profile', [SettingsController::class, 'updateProfile'])->name('profile.update');
        Route::get('/branding', [SettingsController::class, 'branding'])->name('branding');
        Route::put('/branding', [SettingsController::class, 'updateBranding'])->name('branding.update');
        Route::post('/branding/logo', [SettingsController::class, 'uploadLogo'])->middleware('throttle:10,1')->name('branding.logo');
        Route::delete('/branding/logo', [SettingsController::class, 'removeLogo'])->name('branding.logo.remove');
        Route::get('/domain', [SettingsController::class, 'domain'])->name('domain');
        Route::put('/domain', [SettingsController::class, 'updateDomain'])->middleware('throttle:10,60')->name('domain.update');

        Route::resource('academic-years', AcademicYearController::class)->except('destroy')->parameters(['academic-years' => 'year'])->whereNumber('year');
        Route::post('/academic-years/{year}/activate', [AcademicYearController::class, 'activate'])->whereNumber('year')->name('academic-years.activate');
        Route::post('/academic-years/{year}/close', [AcademicYearController::class, 'close'])->whereNumber('year')->name('academic-years.close');
        Route::post('/academic-terms/{term}/activate', [AcademicYearController::class, 'activateTerm'])->whereNumber('term')->name('academic-terms.activate');
        Route::post('/academic-terms/{term}/close', [AcademicYearController::class, 'closeTerm'])->whereNumber('term')->name('academic-terms.close');

        Route::resource('grading', GradingSystemController::class)->except('destroy')->parameters(['grading' => 'system']);
        Route::post('/grading/{system}/default', [GradingSystemController::class, 'makeDefault'])->name('grading.default');

        Route::get('/people', [PeopleSettingsController::class, 'edit'])->name('people');
        Route::put('/people', [PeopleSettingsController::class, 'update'])->name('people.update');

        Route::get('/{category}', [SettingsController::class, 'preferences'])->whereIn('category', SchoolConfigurationService::CATEGORIES)->name('preferences');
        Route::put('/{category}', [SettingsController::class, 'updatePreferences'])->whereIn('category', SchoolConfigurationService::CATEGORIES)->name('preferences.update');
    });
});

/*
| Core school administration (Phase 9). Every route below runs in the resolved school context: records are looked up
| through school-scoped models by their public ULID, so an id from another school is simply not found. The services
| check the same permissions again.
*/
Route::prefix('students')->name('students.')->group(function () {
    Route::get('/', [StudentController::class, 'index'])->middleware('can:students.view')->name('index');
    Route::get('/create', [StudentController::class, 'create'])->middleware('can:students.create')->name('create');
    Route::post('/', [StudentController::class, 'store'])->middleware(['can:students.create', 'throttle:60,1'])->name('store');
    Route::get('/export', [StudentController::class, 'export'])->middleware(['can:students.export', 'throttle:10,1'])->name('export');

    Route::middleware('can:students.import')->prefix('imports')->name('imports.')->group(function () {
        Route::get('/', [StudentImportController::class, 'index'])->name('index');
        Route::get('/template', [StudentImportController::class, 'template'])->name('template');
        Route::post('/', [StudentImportController::class, 'store'])->middleware('throttle:10,1')->name('store');
        Route::get('/{import}', [StudentImportController::class, 'show'])->name('show');
        Route::post('/{import}/confirm', [StudentImportController::class, 'confirm'])->middleware('throttle:10,1')->name('confirm');
        Route::post('/{import}/cancel', [StudentImportController::class, 'cancel'])->name('cancel');
        Route::get('/{import}/failed', [StudentImportController::class, 'failed'])->name('failed');
    });

    Route::get('/{student}', [StudentController::class, 'show'])->middleware('can:students.view')->name('show');
    Route::get('/{student}/edit', [StudentController::class, 'edit'])->middleware('can:students.update')->name('edit');
    Route::put('/{student}', [StudentController::class, 'update'])->middleware('can:students.update')->name('update');
    Route::delete('/{student}', [StudentController::class, 'destroy'])->middleware('can:students.delete')->name('destroy');
    Route::get('/{student}/photo', [StudentController::class, 'photo'])->middleware('can:students.view')->name('photo');
    Route::post('/{student}/photo', [StudentController::class, 'uploadPhoto'])->middleware(['can:students.update', 'throttle:20,1'])->name('photo.update');

    Route::post('/{student}/enrol', [AdmissionController::class, 'enrol'])->middleware(['can:students.view', 'throttle:60,1'])->name('enrol');
    Route::post('/{student}/class', [AdmissionController::class, 'changeClass'])->middleware('can:students.manage_enrolments')->name('class');
    Route::post('/{student}/status', [AdmissionController::class, 'changeStatus'])->middleware('can:students.change_status')->name('status');

    Route::middleware('can:students.view')->group(function () {
        Route::post('/{student}/notes', [StudentRecordController::class, 'storeNote'])->middleware(['can:students.manage_notes', 'throttle:30,1'])->name('notes.store');
        Route::put('/{student}/notes/{note}', [StudentRecordController::class, 'updateNote'])->middleware('can:students.manage_notes')->name('notes.update');
        Route::delete('/{student}/notes/{note}', [StudentRecordController::class, 'destroyNote'])->middleware('can:students.manage_notes')->name('notes.destroy');
        Route::get('/{student}/notes/{note}/attachment', [StudentRecordController::class, 'noteAttachment'])->name('notes.attachment');

        Route::post('/{student}/documents', [StudentRecordController::class, 'storeDocument'])->middleware(['can:students.manage_documents', 'throttle:30,1'])->name('documents.store');
        Route::get('/{student}/documents/{document}', [StudentRecordController::class, 'downloadDocument'])->name('documents.download');
        Route::delete('/{student}/documents/{document}', [StudentRecordController::class, 'destroyDocument'])->middleware('can:students.manage_documents')->name('documents.destroy');

        Route::middleware('can:parents.manage_relationships')->group(function () {
            Route::post('/{student}/guardians', [StudentRecordController::class, 'linkGuardian'])->name('guardians.link');
            Route::put('/{student}/guardians/{guardian}', [StudentRecordController::class, 'updateGuardian'])->name('guardians.update');
            Route::delete('/{student}/guardians/{guardian}', [StudentRecordController::class, 'unlinkGuardian'])->name('guardians.unlink');
        });
    });
});

Route::get('/admissions', [AdmissionController::class, 'index'])->middleware('can:students.admit')->name('admissions.index');

Route::prefix('parents')->name('parents.')->group(function () {
    Route::get('/', [GuardianController::class, 'index'])->middleware('can:parents.view')->name('index');
    Route::get('/lookup', [GuardianController::class, 'lookup'])->middleware(['can:parents.view', 'throttle:60,1'])->name('lookup');
    Route::get('/create', [GuardianController::class, 'create'])->middleware('can:parents.create')->name('create');
    Route::post('/', [GuardianController::class, 'store'])->middleware('can:parents.create')->name('store');
    Route::get('/{guardian}', [GuardianController::class, 'show'])->middleware('can:parents.view')->name('show');
    Route::get('/{guardian}/edit', [GuardianController::class, 'edit'])->middleware('can:parents.update')->name('edit');
    Route::put('/{guardian}', [GuardianController::class, 'update'])->middleware('can:parents.update')->name('update');
    Route::delete('/{guardian}', [GuardianController::class, 'destroy'])->middleware('can:parents.delete')->name('destroy');
});

foreach (['teachers' => StaffCategory::Teaching, 'staff' => StaffCategory::NonTeaching] as $segment => $category) {
    Route::prefix($segment)->name("{$segment}.")->group(function () use ($segment, $category) {
        $can = fn (string $action) => "can:{$segment}.{$action}";
        $route = fn ($route) => $route->defaults('category', $category->value);

        $route(Route::get('/', [StaffController::class, 'index'])->middleware($can('view'))->name('index'));
        $route(Route::get('/create', [StaffController::class, 'create'])->middleware($can('create'))->name('create'));
        $route(Route::post('/', [StaffController::class, 'store'])->middleware([$can('create'), 'throttle:60,1'])->name('store'));
        $route(Route::get('/{staff}', [StaffController::class, 'show'])->middleware($can('view'))->name('show'));
        $route(Route::get('/{staff}/edit', [StaffController::class, 'edit'])->middleware($can('update'))->name('edit'));
        $route(Route::put('/{staff}', [StaffController::class, 'update'])->middleware($can('update'))->name('update'));
        $route(Route::delete('/{staff}', [StaffController::class, 'destroy'])->middleware($can('delete'))->name('destroy'));
        $route(Route::post('/{staff}/employment', [StaffController::class, 'employment'])->middleware($can('update'))->name('employment'));
        $route(Route::post('/{staff}/identity', [StaffController::class, 'regenerateIdentity'])->middleware(['can:teachers.manage_identity', 'throttle:10,1'])->name('identity.regenerate'));
        $route(Route::post('/{staff}/identity/assign', [StaffController::class, 'createIdentity'])->middleware(['can:teachers.manage_identity', 'throttle:10,1'])->name('identity.assign'));
        $route(Route::post('/{staff}/invite', [StaffController::class, 'invite'])->middleware(['can:users.manage', 'throttle:20,1'])->name('invite'));
        $route(Route::get('/{staff}/photo', [StaffController::class, 'photo'])->middleware($can('view'))->name('photo'));
        $route(Route::post('/{staff}/photo', [StaffController::class, 'uploadPhoto'])->middleware([$can('update'), 'throttle:20,1'])->name('photo.update'));
        $route(Route::post('/{staff}/documents', [StaffController::class, 'storeDocument'])->middleware(['can:staff.manage_documents', 'throttle:30,1'])->name('documents.store'));
        $route(Route::get('/{staff}/documents/{document}', [StaffController::class, 'downloadDocument'])->middleware($can('view'))->name('documents.download'));
        $route(Route::delete('/{staff}/documents/{document}', [StaffController::class, 'destroyDocument'])->middleware('can:staff.manage_documents')->name('documents.destroy'));

        if ($category === StaffCategory::Teaching) {
            $route(Route::post('/{staff}/assignments', [StaffController::class, 'assignTeaching'])->middleware('can:teachers.update')->name('assignments.store'));
            $route(Route::delete('/{staff}/assignments/{assignment}', [StaffController::class, 'removeTeaching'])->middleware('can:teachers.update')->name('assignments.destroy'));
        }
    });
}

Route::prefix('classes')->name('classes.')->group(function () {
    Route::get('/', [ClassController::class, 'index'])->middleware('can:classes.view')->name('index');
    Route::get('/create', [ClassController::class, 'create'])->middleware('can:classes.create')->name('create');
    Route::post('/', [ClassController::class, 'store'])->middleware('can:classes.create')->name('store');
    Route::get('/{class}', [ClassController::class, 'show'])->middleware('can:classes.view')->name('show');
    Route::get('/{class}/edit', [ClassController::class, 'edit'])->middleware('can:classes.update')->name('edit');
    Route::put('/{class}', [ClassController::class, 'update'])->middleware('can:classes.update')->name('update');
    Route::delete('/{class}', [ClassController::class, 'destroy'])->middleware('can:classes.delete')->name('destroy');
    Route::post('/{class}/streams', [ClassController::class, 'storeStream'])->middleware('can:classes.update')->name('streams.store');
    Route::put('/{class}/streams/{stream}', [ClassController::class, 'updateStream'])->middleware('can:classes.update')->name('streams.update');
    Route::delete('/{class}/streams/{stream}', [ClassController::class, 'destroyStream'])->middleware('can:classes.update')->name('streams.destroy');
    Route::put('/{class}/subjects', [ClassController::class, 'subjects'])->middleware('can:classes.update')->name('subjects');
});

Route::prefix('subjects')->name('subjects.')->group(function () {
    Route::get('/', [SubjectController::class, 'index'])->middleware('can:subjects.view')->name('index');
    Route::get('/create', [SubjectController::class, 'create'])->middleware('can:subjects.create')->name('create');
    Route::post('/', [SubjectController::class, 'store'])->middleware('can:subjects.create')->name('store');
    Route::get('/{subject}', [SubjectController::class, 'show'])->middleware('can:subjects.view')->name('show');
    Route::get('/{subject}/edit', [SubjectController::class, 'edit'])->middleware('can:subjects.update')->name('edit');
    Route::put('/{subject}', [SubjectController::class, 'update'])->middleware('can:subjects.update')->name('update');
    Route::delete('/{subject}', [SubjectController::class, 'destroy'])->middleware('can:subjects.delete')->name('destroy');
});
