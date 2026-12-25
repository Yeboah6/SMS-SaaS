<?php

use App\Enums\Permission;
use App\Enums\SchoolRole;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Finance\FeePayment;
use App\Services\Finance\FeePaymentService;
use Illuminate\Auth\Access\AuthorizationException;

/*
| Finance and inventory permissions: granular defaults per role (nothing given to everyone), enforced at the routes
| and again in the services, every record found only inside its own school, and the audit trail of financial actions.
*/

beforeEach(function () {
    $this->f = financeSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    billTerm($this->bright, $this->owner, $this->f['brightTerms'][2]);
    $this->payment = payFees($this->bright, $this->owner, $this->f['ama'], '100.00');
    $this->invoice = invoiceOf($this->bright, $this->f['ama']);
});

it('gives each role only the finance and inventory permissions it needs', function () {
    $finance = fn (SchoolRole $role) => collect($role->permissions())->map->value
        ->filter(fn (string $p) => str_starts_with($p, 'finance.') || str_starts_with($p, 'inventory.'))->sort()->values()->all();

    expect($finance(SchoolRole::SchoolAdministrator))->toBe(['finance.view'])
        ->and($finance(SchoolRole::Teacher))->toBe([])
        ->and($finance(SchoolRole::ClassTeacher))->toBe([])
        ->and($finance(SchoolRole::NonTeachingStaff))->toBe([])
        ->and($finance(SchoolRole::Parent))->toBe([])
        ->and($finance(SchoolRole::Student))->toBe([])
        ->and($finance(SchoolRole::Accountant))->not->toContain('finance.discounts.approve', 'finance.expenses.approve', 'inventory.stock.adjust')
        ->and($finance(SchoolRole::Bursar))->not->toContain('finance.payments.reverse', 'finance.payments.refund', 'finance.discounts.manage', 'finance.expenses.approve')
        ->and($finance(SchoolRole::InventoryOfficer))->toBe(collect(Permission::cases())->map->value->filter(fn ($p) => str_starts_with($p, 'inventory.'))->sort()->values()->all())
        ->and($finance(SchoolRole::Proprietor))->toContain('finance.discounts.approve', 'finance.expenses.approve', 'finance.payments.reverse');
});

it('enforces the defaults over HTTP for each role', function () {
    $as = fn (SchoolRole $role) => $this->actingAs(schoolManager($this->bright, $role));
    $reverse = "/finance/payments/{$this->payment->public_id}/reverse";

    // Teachers and other staff see no school finance at all.
    foreach (['/finance', '/finance/payments', '/finance/invoices', '/finance/expenses', '/finance/reports', '/inventory/items', '/inventory/sales', '/suppliers'] as $path) {
        $as(SchoolRole::Teacher)->get(BRIGHT_SCHOOL.$path)->assertForbidden();
    }

    // The administrator sees the dashboard only.
    $as(SchoolRole::SchoolAdministrator)->get(BRIGHT_SCHOOL.'/finance')->assertOk();
    $as(SchoolRole::SchoolAdministrator)->get(BRIGHT_SCHOOL.'/finance/payments')->assertForbidden();
    $as(SchoolRole::SchoolAdministrator)->post(BRIGHT_SCHOOL.'/finance/payments', [])->assertForbidden();

    // The bursar takes payments but cannot reverse or refund them, give discounts or approve expenses.
    $as(SchoolRole::Bursar)->get(BRIGHT_SCHOOL.'/finance/payments/create')->assertOk();
    $as(SchoolRole::Bursar)->post(BRIGHT_SCHOOL.$reverse, ['reason' => 'Mistake made'])->assertForbidden();
    $as(SchoolRole::Bursar)->post(BRIGHT_SCHOOL."/finance/payments/{$this->payment->public_id}/refunds", [])->assertForbidden();
    $as(SchoolRole::Bursar)->get(BRIGHT_SCHOOL.'/finance/discounts/create')->assertForbidden();
    $as(SchoolRole::Bursar)->get(BRIGHT_SCHOOL.'/finance/settings')->assertOk(); // finance.manage, as before Phase 11

    // The inventory officer runs the store but cannot see fee payments or adjust fees.
    $as(SchoolRole::InventoryOfficer)->get(BRIGHT_SCHOOL.'/inventory/items')->assertOk();
    $as(SchoolRole::InventoryOfficer)->get(BRIGHT_SCHOOL.'/inventory/adjustments/create')->assertOk();
    $as(SchoolRole::InventoryOfficer)->get(BRIGHT_SCHOOL.'/finance/payments')->assertForbidden();
    $as(SchoolRole::InventoryOfficer)->get(BRIGHT_SCHOOL.'/finance/fee-structures/create')->assertForbidden();

    // The accountant reverses payments but cannot adjust stock.
    $as(SchoolRole::Accountant)->get(BRIGHT_SCHOOL.'/inventory/adjustments/create')->assertForbidden();
    $as(SchoolRole::Accountant)->post(BRIGHT_SCHOOL.$reverse, ['reason' => 'Recorded twice'])->assertSessionHasNoErrors();
    expect($this->payment->refresh()->status->value)->toBe('reversed');
});

it('checks permissions again in the services, whatever the route', function () {
    $bursar = schoolManager($this->bright, SchoolRole::Bursar);

    expect(fn () => inSchool($this->bright, fn () => app(FeePaymentService::class)->reverse($bursar, $this->payment, 'Not allowed')))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => inSchool($this->bright, fn () => app(FeePaymentService::class)->record(schoolManager($this->bright, SchoolRole::Teacher), [
            'student_id' => $this->f['ama']->public_id, 'amount' => '1.00', 'payment_date' => '2027-01-15', 'school_payment_method_id' => paymentMethod($this->bright)->id,
        ])))->toThrow(AuthorizationException::class);
});

it('finds another school\'s finance records nowhere, whatever id is put in the URL', function () {
    $royal = $this->f['royalOwner'];
    $this->actingAs($royal);

    foreach ([
        "/finance/payments/{$this->payment->public_id}", "/finance/payments/{$this->payment->public_id}/receipt", "/finance/invoices/{$this->invoice->public_id}",
        "/finance/invoices/{$this->invoice->public_id}/pdf", "/finance/accounts/{$this->f['ama']->public_id}", "/finance/accounts/{$this->f['ama']->public_id}/statement",
    ] as $path) {
        $this->get(ROYAL_SCHOOL.$path)->assertNotFound();
    }

    $this->post(ROYAL_SCHOOL."/finance/payments/{$this->payment->public_id}/reverse", ['reason' => 'Cross-school attempt'])->assertNotFound();
    $this->post(ROYAL_SCHOOL."/finance/invoices/{$this->invoice->public_id}/cancel", ['reason' => 'Cross-school attempt'])->assertNotFound();

    // Paying a Bright Future student from Royal Academy finds no such student.
    $this->post(ROYAL_SCHOOL.'/finance/payments', [
        'student_id' => $this->f['ama']->public_id, 'amount' => '1.00', 'payment_date' => '2027-01-15', 'school_payment_method_id' => paymentMethod($this->f['royal'])->id,
    ])->assertSessionHasErrors('student_id');

    // Royal Academy's proprietor is not a member of Bright Future.
    $this->get(BRIGHT_SCHOOL.'/finance/payments')->assertForbidden();

    // The student lookup only ever returns the school's own students, with minimal details.
    $results = $this->getJson(ROYAL_SCHOOL.'/finance/students/lookup?q=Ama')->assertOk()->json('results');
    expect($results)->toBe([]);
    $esi = $this->getJson(ROYAL_SCHOOL.'/finance/students/lookup?q=Esi')->json('results');
    expect($esi)->toHaveCount(1)->and(array_keys($esi[0]))->toBe(['id', 'name', 'admissionNumber', 'status', 'class']);
});

it('ignores a school id sent by the browser', function () {
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/finance/payments', [
        'school_id' => $this->f['royal']->id, 'student_id' => $this->f['kofi']->public_id, 'amount' => '50.00', 'payment_date' => '2027-01-15',
        'school_payment_method_id' => paymentMethod($this->bright)->id,
    ])->assertSessionHasNoErrors();

    expect(inSchool($this->bright, fn () => FeePayment::query()->where('student_id', $this->f['kofi']->id)->sole()->school_id))->toBe($this->bright->id)
        ->and(inSchool($this->f['royal'], fn () => FeePayment::query()->count()))->toBe(0);
});

it('audits financial actions without secrets or card data', function () {
    inSchool($this->bright, fn () => app(FeePaymentService::class)->reverse($this->owner, $this->payment, 'Entered against the wrong student'));
    $log = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'like', 'finance.%')->orderBy('id')->get());

    expect($log->pluck('action')->all())->toContain('finance.fee_category.created', 'finance.fee_structure.created', 'finance.fee_structure.activated', 'finance.invoices.generated', 'finance.payment.recorded', 'finance.payment.reversed')
        ->and($log->firstWhere('action', 'finance.payment.reversed')->user_id)->toBe($this->owner->id)
        ->and($log->toJson())->not->toContain('sk_test')->not->toContain('secret')->not->toContain('password');
});
