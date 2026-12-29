<?php

use App\Http\Controllers\Platform\ActivityController;
use App\Http\Controllers\Platform\AnalyticsController;
use App\Http\Controllers\Platform\BillingController;
use App\Http\Controllers\Platform\DashboardController;
use App\Http\Controllers\Platform\NotificationController;
use App\Http\Controllers\Platform\PlatformUserController;
use App\Http\Controllers\Platform\RoleController;
use App\Http\Controllers\Platform\SchoolController;
use App\Http\Controllers\Platform\SchoolOnboardingController;
use App\Http\Controllers\Platform\SettingsController;
use App\Http\Controllers\Platform\Sms\SchoolSmsController;
use App\Http\Controllers\Platform\Sms\SmsOverviewController;
use App\Http\Controllers\Platform\Sms\SmsProviderController;
use App\Http\Controllers\Platform\Sms\SmsReconciliationController;
use App\Http\Controllers\Platform\Sms\SmsSettingsController;
use App\Http\Controllers\Platform\StorageController;
use App\Http\Controllers\Platform\Subscriptions\AddonController;
use App\Http\Controllers\Platform\Subscriptions\AddonPurchaseController;
use App\Http\Controllers\Platform\Subscriptions\PlanController;
use App\Http\Controllers\Platform\Subscriptions\SubscriptionController;
use App\Http\Controllers\Platform\SupportTicketController;
use Illuminate\Support\Facades\Route;

// Every route here already runs through tenant.platform, auth, account.active and platform.access.
// Each action is protected by its own permission, and policies re-check inside the services.

Route::get('/', DashboardController::class)->middleware('can:platform.dashboard.view')->name('dashboard');

Route::middleware('can:platform.schools.view')->group(function () {
    Route::get('/schools', [SchoolController::class, 'index'])->name('schools.index');
});
Route::middleware('can:platform.schools.manage')->group(function () {
    Route::get('/schools/create', [SchoolController::class, 'create'])->name('schools.create');
    Route::post('/schools', [SchoolController::class, 'store'])->name('schools.store');
    Route::post('/schools/{school}/activate', [SchoolController::class, 'activate'])->name('schools.activate');
    // Onboarding assistance (Phase 8): re-invite the administrator or email a reminder. Never edits school data.
    Route::post('/schools/{school}/onboarding/invitation', [SchoolOnboardingController::class, 'invite'])->middleware('throttle:10,1')->name('schools.onboarding.invite');
    Route::post('/schools/{school}/onboarding/reminder', [SchoolOnboardingController::class, 'remind'])->middleware('throttle:10,1')->name('schools.onboarding.remind');
});
Route::middleware('can:platform.schools.view')->group(function () {
    Route::get('/schools/{school}', [SchoolController::class, 'show'])->middleware('no.prefetch')->name('schools.show');
});
Route::patch('/schools/{school}', [SchoolController::class, 'update'])->middleware('can:platform.schools.update')->name('schools.update');
Route::post('/schools/{school}/suspend', [SchoolController::class, 'suspend'])->middleware('can:platform.schools.suspend')->name('schools.suspend');
Route::post('/schools/{school}/reactivate', [SchoolController::class, 'reactivate'])->middleware('can:platform.schools.reactivate')->name('schools.reactivate');

Route::middleware('can:platform.users.view')->group(function () {
    Route::get('/users', [PlatformUserController::class, 'index'])->name('users.index');
});
Route::middleware('can:platform.admins.manage')->group(function () {
    Route::get('/users/create', [PlatformUserController::class, 'create'])->name('users.create');
    Route::post('/users', [PlatformUserController::class, 'store'])->name('users.store');
    Route::post('/users/{user}/roles', [PlatformUserController::class, 'assignRole'])->whereNumber('user')->name('users.roles.assign');
    Route::delete('/users/{user}/roles/{role}', [PlatformUserController::class, 'removeRole'])->whereNumber('user')->name('users.roles.remove');
});
Route::middleware('can:platform.users.view')->group(function () {
    Route::get('/users/{user}', [PlatformUserController::class, 'show'])->whereNumber('user')->name('users.show');
});
Route::post('/users/{user}/status', [PlatformUserController::class, 'updateStatus'])->whereNumber('user')->middleware('can:platform.users.manage')->name('users.status');

Route::get('/roles', RoleController::class)->middleware('can:platform.roles.view')->name('roles.index');

Route::middleware('can:platform.notifications.view')->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');
});

Route::middleware('can:platform.activity.view')->group(function () {
    Route::get('/activity', ActivityController::class)->name('activity.index');
    // Phase 14: export of the filtered log (limited in size, recorded in the log itself).
    Route::get('/activity/export', [ActivityController::class, 'export'])->middleware(['can:platform.activity.export', 'no.prefetch', 'throttle:10,1'])->name('activity.export');
});

// Phase 14: platform analytics. Revenue reports also need platform.billing.view, the SMS report platform.sms.view
// (checked by PlatformAnalytics). Aggregates only; drill-down goes to the existing, audited school page.
// Phase 14.1: exporting needs platform.analytics.export as well (viewing does not include it).
Route::middleware('can:platform.analytics.view')->prefix('analytics')->name('analytics.')->group(function () {
    Route::get('/', [AnalyticsController::class, 'index'])->name('index');
    Route::get('/{report}', [AnalyticsController::class, 'show'])->name('show');
    Route::get('/{report}/export', [AnalyticsController::class, 'export'])->middleware(['can:platform.analytics.export', 'no.prefetch', 'throttle:20,1'])->name('export');
});

Route::middleware('can:platform.support.view')->group(function () {
    Route::get('/support', [SupportTicketController::class, 'index'])->name('support.index');
});
Route::middleware('can:platform.support.manage')->group(function () {
    Route::get('/support/create', [SupportTicketController::class, 'create'])->name('support.create');
    Route::post('/support', [SupportTicketController::class, 'store'])->name('support.store');
    Route::post('/support/{ticket}/reply', [SupportTicketController::class, 'reply'])->name('support.reply');
    Route::patch('/support/{ticket}/assign', [SupportTicketController::class, 'assign'])->name('support.assign');
    Route::patch('/support/{ticket}', [SupportTicketController::class, 'update'])->name('support.update');
});
Route::middleware('can:platform.support.view')->group(function () {
    Route::get('/support/{ticket}', [SupportTicketController::class, 'show'])->name('support.show');
});

Route::middleware('can:platform.settings.manage')->group(function () {
    Route::get('/settings', [SettingsController::class, 'show'])->name('settings.show');
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::post('/settings/logo', [SettingsController::class, 'uploadLogo'])->name('settings.logo');
    Route::delete('/settings/logo', [SettingsController::class, 'removeLogo'])->name('settings.logo.remove');
});

// Subscription engine (Phase 6). Viewing needs platform.subscriptions.view; the catalogue (plans, prices, add-ons) needs
// platform.plans.manage; subscription actions need platform.subscriptions.manage. Services re-check every permission.
Route::middleware('can:platform.subscriptions.view')->group(function () {
    Route::get('/plans', [PlanController::class, 'index'])->name('plans.index');
    Route::get('/addons', [AddonController::class, 'index'])->name('addons.index');
    // Phase 13: every add-on purchase across schools, and storage use against each school's quota.
    Route::get('/addons/purchases', AddonPurchaseController::class)->name('addons.purchases');
    Route::get('/storage', StorageController::class)->name('storage.index');
    Route::get('/subscriptions', [SubscriptionController::class, 'index'])->name('subscriptions.index');
    Route::get('/subscriptions/activity', [SubscriptionController::class, 'activity'])->name('subscriptions.activity');
});
Route::middleware('can:platform.plans.manage')->group(function () {
    Route::get('/plans/create', [PlanController::class, 'create'])->name('plans.create');
    Route::post('/plans', [PlanController::class, 'store'])->name('plans.store');
    Route::patch('/plans/{plan}', [PlanController::class, 'update'])->name('plans.update');
    Route::put('/plans/{plan}/features', [PlanController::class, 'features'])->name('plans.features');
    Route::put('/plans/{plan}/prices', [PlanController::class, 'prices'])->name('plans.prices');
    Route::put('/plans/{plan}/addons', [PlanController::class, 'addons'])->name('plans.addons');
    Route::post('/plans/{plan}/status', [PlanController::class, 'status'])->name('plans.status');
    Route::get('/addons/create', [AddonController::class, 'create'])->name('addons.create');
    Route::post('/addons', [AddonController::class, 'store'])->name('addons.store');
    Route::patch('/addons/{addon}', [AddonController::class, 'update'])->name('addons.update');
    Route::put('/addons/{addon}/prices', [AddonController::class, 'prices'])->name('addons.prices');
    Route::post('/addons/{addon}/status', [AddonController::class, 'status'])->name('addons.status');
});
Route::middleware('can:platform.subscriptions.view')->group(function () {
    Route::get('/plans/{plan}', [PlanController::class, 'show'])->name('plans.show');
    Route::get('/addons/{addon}', [AddonController::class, 'show'])->name('addons.show');
    Route::get('/subscriptions/{subscription}', [SubscriptionController::class, 'show'])->name('subscriptions.show');
});
Route::middleware('can:platform.subscriptions.manage')->group(function () {
    Route::post('/schools/{school}/subscription/trial', [SubscriptionController::class, 'startTrial'])->name('schools.subscription.trial');
    Route::post('/schools/{school}/subscription', [SubscriptionController::class, 'subscribe'])->name('schools.subscription.subscribe');
    Route::post('/subscriptions/{subscription}/upgrade', [SubscriptionController::class, 'upgrade'])->name('subscriptions.upgrade');
    Route::post('/subscriptions/{subscription}/downgrade', [SubscriptionController::class, 'downgrade'])->name('subscriptions.downgrade');
    Route::post('/subscriptions/{subscription}/changes/{change}/cancel', [SubscriptionController::class, 'cancelChange'])->name('subscriptions.changes.cancel');
    Route::post('/subscriptions/{subscription}/cancel', [SubscriptionController::class, 'cancel'])->name('subscriptions.cancel');
    Route::post('/subscriptions/{subscription}/suspend', [SubscriptionController::class, 'suspend'])->name('subscriptions.suspend');
    Route::post('/subscriptions/{subscription}/unsuspend', [SubscriptionController::class, 'unsuspend'])->name('subscriptions.unsuspend');
    Route::put('/subscriptions/{subscription}/terms', [SubscriptionController::class, 'terms'])->name('subscriptions.terms');
    Route::post('/subscriptions/{subscription}/addons', [SubscriptionController::class, 'purchaseAddon'])->name('subscriptions.addons.purchase');
    Route::post('/subscriptions/{subscription}/addons/{purchase}/remove', [SubscriptionController::class, 'removeAddon'])->name('subscriptions.addons.remove');
    Route::put('/subscriptions/{subscription}/addons/{purchase}/fulfilment', [SubscriptionController::class, 'fulfilment'])->name('subscriptions.addons.fulfilment');
});

// Billing and payments (Phase 7). Viewing needs platform.billing.view; re-verifying with providers, resolving reviews,
// webhook retries and provider settings need platform.billing.manage; refunds need platform.billing.refund.
// No route marks a payment as paid: only a provider-verified transaction does.
Route::middleware('can:platform.billing.view')->prefix('billing')->name('billing.')->group(function () {
    Route::get('/', [BillingController::class, 'overview'])->name('index');
    Route::get('/payments', [BillingController::class, 'payments'])->name('payments.index');
    Route::get('/payments/{payment}', [BillingController::class, 'payment'])->name('payments.show');
    Route::get('/invoices', [BillingController::class, 'invoices'])->name('invoices.index');
    Route::get('/invoices/{invoice}/pdf', [BillingController::class, 'invoicePdf'])->name('invoices.pdf');
    Route::get('/receipts/{receipt}/pdf', [BillingController::class, 'receiptPdf'])->name('receipts.pdf');
    Route::get('/refunds', [BillingController::class, 'refunds'])->name('refunds.index');
    Route::get('/reconciliation', [BillingController::class, 'reconciliation'])->name('reconciliation');
    Route::get('/providers', [BillingController::class, 'providers'])->name('providers');
});
Route::middleware(['can:platform.billing.manage', 'throttle:30,1'])->prefix('billing')->name('billing.')->group(function () {
    Route::post('/payments/{payment}/verify', [BillingController::class, 'verify'])->name('payments.verify');
    Route::post('/payments/{payment}/resolve', [BillingController::class, 'resolve'])->name('payments.resolve');
    Route::post('/reconciliation/lookup', [BillingController::class, 'lookup'])->name('reconciliation.lookup');
    Route::post('/webhook-events/{event}/retry', [BillingController::class, 'retryEvent'])->name('events.retry');
    Route::put('/providers', [BillingController::class, 'updateProviders'])->name('providers.update');
});
Route::middleware(['can:platform.billing.refund', 'throttle:10,1'])->prefix('billing')->name('billing.')->group(function () {
    Route::post('/payments/{payment}/refunds', [BillingController::class, 'refund'])->name('payments.refund');
    Route::post('/refunds/{refund}/refresh', [BillingController::class, 'refreshRefund'])->name('refunds.refresh');
});

// SMS (Phase 13). Viewing needs platform.sms.view; providers, the SMS policy and wallet adjustments need
// platform.sms.manage (the services check it again). Credentials are write-only: no route returns them.
Route::middleware('can:platform.sms.view')->prefix('sms')->name('sms.')->group(function () {
    Route::get('/', SmsOverviewController::class)->name('index');
    Route::get('/providers', [SmsProviderController::class, 'index'])->name('providers.index');
    Route::get('/settings', [SmsSettingsController::class, 'show'])->name('settings.show');
    Route::get('/reconciliation', SmsReconciliationController::class)->name('reconciliation');
    Route::get('/schools/{school}', [SchoolSmsController::class, 'show'])->name('schools.show');
});
Route::middleware('can:platform.sms.manage')->prefix('sms')->name('sms.')->group(function () {
    Route::get('/providers/create', [SmsProviderController::class, 'create'])->name('providers.create');
    Route::middleware('throttle:30,1')->group(function () {
        Route::post('/providers', [SmsProviderController::class, 'store'])->name('providers.store');
        Route::patch('/providers/{provider}', [SmsProviderController::class, 'update'])->name('providers.update');
        Route::post('/providers/{provider}/status', [SmsProviderController::class, 'status'])->name('providers.status');
        Route::post('/providers/{provider}/default', [SmsProviderController::class, 'makeDefault'])->name('providers.default');
        Route::put('/settings', [SmsSettingsController::class, 'update'])->name('settings.update');
        Route::post('/schools/{school}/adjust', [SchoolSmsController::class, 'adjust'])->name('schools.adjust');
    });
});
Route::get('/sms/providers/{provider}', [SmsProviderController::class, 'show'])->middleware('can:platform.sms.view')->name('sms.providers.show');
