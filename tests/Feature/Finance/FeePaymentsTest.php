<?php

use App\Enums\Finance\FeeInvoiceStatus;
use App\Enums\Finance\FeePaymentStatus;
use App\Enums\Finance\PaymentMethodType;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\Finance\FeePaymentAllocation;
use App\Models\Finance\FeeRefund;
use App\Services\Finance\FeePaymentService;
use App\Services\Finance\StudentAccountService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Counter payments: partial, full and multi-invoice allocation, no overpayment or over-allocation, unique references,
| reversal and refund with reasons, balances that always agree with the statement, receipts.
*/

beforeEach(function () {
    $this->f = financeSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
    $this->ama = $this->f['ama'];
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    billTerm($this->bright, $this->owner, $this->f['brightTerms'][2]);
    $this->t2 = invoiceOf($this->bright, $this->ama);
    billTerm($this->bright, $this->owner, $this->f['brightTerms'][3], ['issue_date' => '2027-01-15']);
    $this->t3 = invoiceOf($this->bright, $this->ama);
    $this->payments = app(FeePaymentService::class);
});

function account($test): array
{
    return inSchool($test->bright, fn () => app(StudentAccountService::class)->summary($test->ama->fresh()));
}

it('takes part payments and settles an invoice when it is paid in full', function () {
    $first = payFees($this->bright, $this->owner, $this->ama, '200.00', [['invoice_id' => $this->t2->public_id, 'amount' => '200.00']]);

    expect($this->t2->refresh()->status)->toBe(FeeInvoiceStatus::PartiallyPaid)
        ->and($this->t2->balance()->amount())->toBe('300.00')
        ->and($first->receipt_number)->toStartWith('RCT-')
        ->and($first->status)->toBe(FeePaymentStatus::Confirmed)
        ->and($first->received_by)->toBe($this->owner->id);

    payFees($this->bright, $this->owner, $this->ama, '300.00', [['invoice_id' => $this->t2->public_id, 'amount' => '300.00']], PaymentMethodType::MobileMoney, 'MOMO-123');

    expect($this->t2->refresh()->status)->toBe(FeeInvoiceStatus::Paid)
        ->and($this->t2->paid_at)->not->toBeNull()
        ->and(account($this))->toMatchArray(['invoiced' => '1000.00', 'paid' => '500.00', 'balance' => '500.00', 'openInvoices' => 1]);
});

it('spreads a payment over several invoices, oldest due first, or as chosen', function () {
    payFees($this->bright, $this->owner, $this->ama, '650.00');

    expect($this->t2->refresh()->status)->toBe(FeeInvoiceStatus::Paid)
        ->and((string) $this->t3->refresh()->amount_paid)->toBe('150.00')
        ->and(inSchool($this->bright, fn () => FeePaymentAllocation::query()->count()))->toBe(2);

    $chosen = payFees($this->bright, $this->owner, $this->ama, '100.00', [['invoice_id' => $this->t3->public_id, 'amount' => '100.00']]);
    expect(inSchool($this->bright, fn () => $chosen->allocations()->sole()->fee_invoice_id))->toBe($this->t3->id)
        ->and(account($this)['balance'])->toBe('250.00');
});

it('refuses overpayment, over-allocation and duplicate allocation', function () {
    $pay = fn (string $amount, array $allocations = []) => payFees($this->bright, $this->owner, $this->ama, $amount, $allocations);

    expect(fn () => $pay('1000.01'))->toThrow(ValidationException::class, 'The payment is more than the student owes')
        ->and(fn () => $pay('600.00', [['invoice_id' => $this->t2->public_id, 'amount' => '600.00']]))->toThrow(ValidationException::class, "More than the balance of {$this->t2->number}")
        ->and(fn () => $pay('200.00', [['invoice_id' => $this->t2->public_id, 'amount' => '100.00'], ['invoice_id' => $this->t2->public_id, 'amount' => '100.00']]))->toThrow(ValidationException::class, 'Each invoice can be chosen once.')
        ->and(fn () => $pay('300.00', [['invoice_id' => $this->t2->public_id, 'amount' => '200.00']]))->toThrow(ValidationException::class, 'must add up to the payment')
        ->and(fn () => $pay('50.00', [['invoice_id' => invoiceOf($this->bright, $this->f['kofi'])->public_id, 'amount' => '50.00']]))->toThrow(ValidationException::class, 'Choose an unpaid invoice of this student.');

    // A paid invoice takes nothing more.
    $pay('500.00', [['invoice_id' => $this->t2->public_id, 'amount' => '500.00']]);
    expect(fn () => $pay('10.00', [['invoice_id' => $this->t2->public_id, 'amount' => '10.00']]))->toThrow(ValidationException::class, 'Choose an unpaid invoice of this student.')
        ->and(inSchool($this->bright, fn () => FeePayment::query()->count()))->toBe(1);
});

it('validates payments over HTTP and never records the same transaction reference twice', function () {
    $momo = paymentMethod($this->bright, PaymentMethodType::MobileMoney);
    $data = ['student_id' => $this->ama->public_id, 'amount' => '100.00', 'payment_date' => '2027-01-15', 'school_payment_method_id' => $momo->id];

    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/finance/payments', $data)->assertSessionHasErrors('transaction_reference');
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/finance/payments', ['payment_date' => '2027-01-16'] + $data + ['transaction_reference' => 'X1'])->assertSessionHasErrors('payment_date');
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/finance/payments', ['amount' => '1e3'] + $data)->assertSessionHasErrors('amount');
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/finance/payments', $data + ['transaction_reference' => 'MP2701.1234'])->assertSessionHasNoErrors()->assertRedirect();
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/finance/payments', $data + ['transaction_reference' => 'MP2701.1234'])->assertSessionHasErrors('transaction_reference');

    expect(inSchool($this->bright, fn () => FeePayment::query()->count()))->toBe(1);
});

it('reverses a payment with a reason, keeping it on record, and the invoices become due again', function () {
    $payment = payFees($this->bright, $this->owner, $this->ama, '650.00');

    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/payments/{$payment->public_id}/reverse", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/payments/{$payment->public_id}/reverse", ['reason' => 'Cheque bounced'])->assertSessionHasNoErrors();

    $payment->refresh();
    expect($payment->status)->toBe(FeePaymentStatus::Reversed)
        ->and($payment->reversal_reason)->toBe('Cheque bounced')
        ->and($payment->reversed_by)->toBe($this->owner->id)
        ->and((string) $payment->amount)->toBe('650.00')
        ->and($this->t2->refresh()->status)->toBe(FeeInvoiceStatus::Issued)
        ->and((string) $this->t3->refresh()->amount_paid)->toBe('0.00')
        ->and(inSchool($this->bright, fn () => FeePaymentAllocation::query()->whereNull('reversed_at')->count()))->toBe(0)
        ->and(account($this)['balance'])->toBe('1000.00')
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'finance.payment.reversed')->sole()->metadata['reason']))->toBe('Cheque bounced');

    expect(fn () => inSchool($this->bright, fn () => $this->payments->reverse($this->owner, $payment, 'Again')))->toThrow(ValidationException::class, 'Only a confirmed payment can be reversed.');
});

it('refunds part or all of a payment, never more than what it still covers', function () {
    $payment = payFees($this->bright, $this->owner, $this->ama, '650.00');
    $cash = paymentMethod($this->bright);
    $refund = fn (string $amount, string $date = '2027-01-15') => inSchool($this->bright, fn () => $this->payments->refund($this->owner, $payment->fresh(), [
        'amount' => $amount, 'school_payment_method_id' => $cash->id, 'refunded_on' => $date, 'reason' => 'Paid twice by the family',
    ]));

    expect(fn () => $refund('650.01'))->toThrow(ValidationException::class, 'no more than GHS 650.00')
        ->and(fn () => $refund('10.00', '2027-01-14'))->toThrow(ValidationException::class, 'The refund cannot be dated before the payment.');

    $first = $refund('200.00');
    // The latest allocation (term 3, 150.00) is reduced first, then term 2.
    expect($first->reference)->toStartWith('RFD-')
        ->and($payment->refresh()->status)->toBe(FeePaymentStatus::PartiallyRefunded)
        ->and((string) $this->t3->refresh()->amount_paid)->toBe('0.00')
        ->and((string) $this->t2->refresh()->amount_paid)->toBe('450.00')
        ->and($this->t2->status)->toBe(FeeInvoiceStatus::PartiallyPaid);

    $refund('450.00');
    expect($payment->refresh()->status)->toBe(FeePaymentStatus::Refunded)
        ->and($payment->netAmount()->amount())->toBe('0.00')
        ->and(fn () => $refund('0.01'))->toThrow(ValidationException::class, 'Only a confirmed payment can be refunded.')
        ->and(inSchool($this->bright, fn () => FeeRefund::query()->count()))->toBe(2)
        ->and(account($this)['balance'])->toBe('1000.00');
});

it('keeps the account summary and the running statement in agreement through every kind of entry', function () {
    $a = payFees($this->bright, $this->owner, $this->ama, '300.00');
    $b = payFees($this->bright, $this->owner, $this->ama, '400.00');
    inSchool($this->bright, fn () => $this->payments->refund($this->owner, $b, ['amount' => '50.00', 'school_payment_method_id' => paymentMethod($this->bright)->id, 'refunded_on' => '2027-01-15', 'reason' => 'Overcharged for books']));
    // Later the same day: same-day entries follow the order in which they were recorded.
    $this->travel(10)->minutes();
    inSchool($this->bright, fn () => $this->payments->reverse($this->owner, $a, 'Recorded against the wrong student'));

    $summary = account($this);
    $statement = inSchool($this->bright, fn () => app(StudentAccountService::class)->statement($this->ama->fresh()));

    // 1000 billed; 400 paid, 50 refunded, the 300 payment reversed: 650 owed.
    expect($summary['balance'])->toBe('650.00')
        ->and($statement['closing'])->toBe($summary['balance'])
        ->and(collect($statement['rows'])->pluck('type')->all())->toBe(['invoice', 'invoice', 'payment', 'payment', 'refund', 'reversal'])
        ->and((string) inSchool($this->bright, fn () => FeeInvoice::query()->where('student_id', $this->ama->id)->sum(DB::raw('total - amount_paid'))))->toBe('650.00');
});

it('renders payment and account pages and serves receipts and statements as PDFs', function () {
    $payment = payFees($this->bright, $this->owner, $this->ama, '650.00');
    $this->actingAs($this->owner);

    $this->get(BRIGHT_SCHOOL.'/finance/payments')->assertOk()->assertInertia(fn (Assert $page) => $page->component('school/finance/payments/index')->has('payments.data', 1));
    $this->get(BRIGHT_SCHOOL."/finance/payments/create?student={$this->ama->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page->component('school/finance/payments/create')->has('invoices', 1));
    $this->get(BRIGHT_SCHOOL."/finance/payments/{$payment->public_id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/finance/payments/show')->has('payment.allocations', 2)->where('can.reverse', true)->where('can.refund', true));
    $this->get(BRIGHT_SCHOOL.'/finance/accounts?balance=owing')->assertOk()->assertInertia(fn (Assert $page) => $page->component('school/finance/accounts/index')->has('students.data', 3));
    $this->get(BRIGHT_SCHOOL."/finance/accounts/{$this->ama->public_id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/finance/accounts/show')->where('summary.balance', '350.00')->has('invoices', 2)->has('payments', 1));

    foreach (["/finance/payments/{$payment->public_id}/receipt", "/finance/accounts/{$this->ama->public_id}/statement?from=2027-01-01"] as $path) {
        $pdf = $this->get(BRIGHT_SCHOOL.$path)->assertOk();
        expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')->and(str_starts_with($pdf->getContent(), '%PDF-'))->toBeTrue();
    }
});

it('has no route that edits or deletes a payment', function () {
    $payment = payFees($this->bright, $this->owner, $this->ama, '100.00');
    $this->actingAs($this->owner);

    $this->put(BRIGHT_SCHOOL."/finance/payments/{$payment->public_id}", ['amount' => '1.00'])->assertStatus(405);
    $this->delete(BRIGHT_SCHOOL."/finance/payments/{$payment->public_id}")->assertStatus(405);
    expect((string) $payment->refresh()->amount)->toBe('100.00');
});

it('keeps a student\'s account after they leave the school or change class', function () {
    payFees($this->bright, $this->owner, $this->ama, '100.00');
    inSchool($this->bright, function () {
        $this->ama->currentEnrolment()->first()->forceFill(['status' => 'withdrawn', 'ended_on' => '2027-01-15'])->save();
        $this->ama->forceFill(['status' => 'withdrawn'])->save();
    });

    expect(account($this))->toMatchArray(['invoiced' => '1000.00', 'paid' => '100.00', 'balance' => '900.00'])
        ->and($this->t2->refresh()->school_class_id)->toBe($this->f['basic1']->id);
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/accounts/{$this->ama->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('summary.balance', '900.00'));
});
