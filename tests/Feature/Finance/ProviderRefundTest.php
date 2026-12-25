<?php

use App\Enums\Finance\FeeInvoiceStatus;
use App\Enums\Finance\FeePaymentStatus;
use App\Enums\Finance\FeeRefundChannel;
use App\Enums\Finance\FeeRefundStatus;
use App\Enums\Finance\PaymentMethodType;
use App\Enums\SchoolRole;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\Finance\FeePaymentAllocation;
use App\Models\Finance\FeeRefund;
use App\Models\People\Student;
use App\Services\Finance\FeePaymentService;
use App\Services\Finance\FinanceDashboard;
use App\Services\Finance\FinanceReports;
use App\Services\Finance\StudentAccountService;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 11.1: refunds of online payments made through the payment provider. The application records them as awaiting
| the provider and changes no balance until someone authorised confirms, with the provider's refund reference, that the
| provider returned the money. Refunds the school pays out itself still complete when recorded. Reports, the dashboard
| and statements count completed refunds only and show the others apart.
*/

beforeEach(function () {
    $this->f = financeSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
    $this->accountant = schoolManager($this->bright, SchoolRole::Accountant);
    $this->bursar = schoolManager($this->bright, SchoolRole::Bursar);
    $this->payments = app(FeePaymentService::class);
    $this->term = $this->f['brightTerms'][2];
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    billTerm($this->bright, $this->owner, $this->term);
    $this->ama = $this->f['ama'];
    // Ama's 500.00 for term 2, paid online and verified with the provider.
    $this->online = onlineFeePayment($this->bright, $this->ama, '500.00');
    $this->invoice = invoiceOf($this->bright, $this->ama);
});

function providerRefund($test, string $amount = '200.00', $actor = null): FeeRefund
{
    return inSchool($test->bright, fn () => $test->payments->refund($actor ?? $test->owner, $test->online->fresh(), ['amount' => $amount, 'channel' => 'provider', 'reason' => 'Charged twice by the bank']));
}

function confirmProviderRefund($test, FeeRefund $refund, array $data = [], $actor = null): FeeRefund
{
    return inSchool($test->bright, fn () => $test->payments->confirmRefund($actor ?? $test->accountant, $refund, $data + ['external_reference' => 'RFD_8812345', 'completed_on' => '2027-01-15', 'note' => 'Shown as processed in the dashboard']));
}

/**
 * The figures that must always agree: each payment's live allocations add up to what it still covers, its refunded
 * total is the sum of its completed refunds, and the account summary, the statement and the invoices give one balance.
 */
function refundLedgerAgrees($test, Student $student): string
{
    return inSchool($test->bright, function () use ($student) {
        foreach (FeePayment::query()->where('student_id', $student->id)->get() as $payment) {
            $allocated = FeePaymentAllocation::query()->where('fee_payment_id', $payment->id)->whereNull('reversed_at')->get()
                ->reduce(fn (Money $t, FeePaymentAllocation $a) => $t->plus($a->effective($payment->currency)), Money::zero($payment->currency));
            $completed = FeeRefund::query()->where('fee_payment_id', $payment->id)->completed()->sum('amount');

            expect($allocated->amount())->toBe($payment->netAmount()->amount())
                ->and((string) $payment->refunded_amount)->toBe(Money::of((string) ($completed ?: '0'), $payment->currency)->amount());
        }

        $summary = app(StudentAccountService::class)->summary($student);
        $statement = app(StudentAccountService::class)->statement($student);
        $invoices = (string) FeeInvoice::query()->where('student_id', $student->id)->where('status', '!=', FeeInvoiceStatus::Cancelled->value)->sum(DB::raw('total - amount_paid'));

        expect($statement['closing'])->toBe($summary['balance'])->and($invoices)->toBe($summary['balance']);

        return $summary['balance'];
    });
}

it('records a refund through the provider as awaiting it, changing no balance', function () {
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/payments/{$this->online->public_id}/refunds", [
        'amount' => '200.00', 'channel' => 'provider', 'reason' => 'Charged twice by the bank',
    ])->assertSessionHasNoErrors()->assertSessionHas('success');
    $refund = inSchool($this->bright, fn () => FeeRefund::query()->sole());

    expect($refund->status)->toBe(FeeRefundStatus::AwaitingProvider)
        ->and($refund->channel)->toBe(FeeRefundChannel::Provider)
        ->and($refund->refunded_on)->toBeNull()
        ->and($refund->external_reference)->toBeNull()
        ->and($refund->confirmed_at)->toBeNull()
        ->and($refund->recorded_by)->toBe($this->owner->id)
        // Nothing has been given back yet: the payment and the invoice are as they were.
        ->and((string) $this->online->refresh()->refunded_amount)->toBe('0.00')
        ->and($this->online->status)->toBe(FeePaymentStatus::Confirmed)
        ->and((string) $this->invoice->refresh()->amount_paid)->toBe('500.00')
        ->and($this->invoice->status)->toBe(FeeInvoiceStatus::Paid)
        ->and(refundLedgerAgrees($this, $this->ama))->toBe('0.00');

    $statement = inSchool($this->bright, fn () => app(StudentAccountService::class)->statement($this->ama->fresh()));
    expect(collect($statement['rows'])->pluck('type')->all())->toBe(['invoice', 'payment'])
        ->and($statement['awaitingProvider'])->toHaveCount(1)
        ->and($statement['awaitingProvider'][0])->toMatchArray(['reference' => $refund->reference, 'amount' => '200.00'])
        ->and(inSchool($this->bright, fn () => app(StudentAccountService::class)->summary($this->ama->fresh())['refundsAwaitingProvider']))->toBe('200.00');

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/payments/{$this->online->public_id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('payment.awaitingProvider', '200.00')->where('payment.refundable', '300.00')
            ->where('payment.refunds.0.status', 'awaiting_provider')->where('payment.refunds.0.date', null)->where('can.confirmRefunds', true));
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/finance/payments?refund=awaiting_provider')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('payments.data', 1)->where('payments.data.0.id', $this->online->public_id));

    expect(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'finance.payment.refund_requested')->sole()->metadata))
        ->toMatchArray(['refund' => $refund->reference, 'status' => 'awaiting_provider', 'channel' => 'provider', 'recorded_by' => $this->owner->id]);
});

it('offers the provider only for online payments and holds awaiting refunds against the payment', function () {
    $counter = payFees($this->bright, $this->owner, $this->f['kofi'], '500.00');

    // A counter payment can only be paid back by the school.
    expect(fn () => inSchool($this->bright, fn () => $this->payments->refund($this->owner, $counter, ['amount' => '50.00', 'channel' => 'provider', 'reason' => 'Overpaid'])))
        ->toThrow(ValidationException::class, 'Only an online payment can be refunded through the payment provider.');
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/payments/{$counter->public_id}")
        ->assertInertia(fn (Assert $page) => $page->where('can.refund', true)->where('can.refundThroughProvider', false));

    // 300.00 awaits the provider, so only 200.00 can still be refunded, by any channel.
    providerRefund($this, '300.00');
    expect(fn () => providerRefund($this, '250.00'))->toThrow(ValidationException::class, 'no more than GHS 200.00');

    // An online payment can also be paid back by the school itself (cash here): that refund is completed at once and
    // does not pretend to be a provider transaction.
    $cash = inSchool($this->bright, fn () => $this->payments->refund($this->owner, $this->online->fresh(), [
        'amount' => '200.00', 'school_payment_method_id' => paymentMethod($this->bright)->id, 'refunded_on' => '2027-01-15', 'reason' => 'Returned in cash at the office',
    ]));

    expect($cash->status)->toBe(FeeRefundStatus::Completed)
        ->and($cash->channel)->toBe(FeeRefundChannel::School)
        ->and($cash->external_reference)->toBeNull()
        ->and((string) $this->online->refresh()->refunded_amount)->toBe('200.00')
        ->and(inSchool($this->bright, fn () => $this->payments->refundable($this->online->fresh())->amount()))->toBe('0.00')
        ->and(refundLedgerAgrees($this, $this->ama))->toBe('200.00');
});

it('lets only authorised staff of the school confirm a provider refund', function () {
    $refund = providerRefund($this);
    $url = BRIGHT_SCHOOL."/finance/payments/{$this->online->public_id}/refunds/{$refund->public_id}/confirm";
    $data = ['external_reference' => 'RFD_8812345', 'completed_on' => '2027-01-15'];

    // The bursar may record payments but not refunds; teachers see no finance at all.
    $this->actingAs($this->bursar)->post($url, $data)->assertForbidden();
    $this->actingAs(schoolManager($this->bright, SchoolRole::Teacher))->post($url, $data)->assertForbidden();
    expect(fn () => confirmProviderRefund($this, $refund, actor: $this->bursar))->toThrow(AuthorizationException::class);

    // Another school's proprietor cannot find it, and a refund must be confirmed under its own payment.
    $this->actingAs($this->f['royalOwner'])->post(ROYAL_SCHOOL."/finance/payments/{$this->online->public_id}/refunds/{$refund->public_id}/confirm", $data)->assertNotFound();
    $other = onlineFeePayment($this->bright, $this->f['kofi'], '100.00', 'T-PSK-2002');
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/payments/{$other->public_id}/refunds/{$refund->public_id}/confirm", $data)->assertNotFound();

    expect($refund->refresh()->status)->toBe(FeeRefundStatus::AwaitingProvider)
        ->and((string) $this->online->refresh()->refunded_amount)->toBe('0.00');
});

it('needs the provider\'s refund reference and a valid completion date to confirm', function () {
    $refund = providerRefund($this);
    $url = BRIGHT_SCHOOL."/finance/payments/{$this->online->public_id}/refunds/{$refund->public_id}/confirm";
    $this->actingAs($this->accountant);

    $this->post($url, ['completed_on' => '2027-01-15'])->assertSessionHasErrors('external_reference');
    $this->post($url, ['external_reference' => '   ', 'completed_on' => '2027-01-15'])->assertSessionHasErrors('external_reference');
    $this->post($url, ['external_reference' => 'RF 1', 'completed_on' => '2027-01-15'])->assertSessionHasErrors('external_reference');
    $this->post($url, ['external_reference' => 'abc', 'completed_on' => '2027-01-15'])->assertSessionHasErrors('external_reference');
    $this->post($url, ['external_reference' => 'RFD_8812345'])->assertSessionHasErrors('completed_on');
    $this->post($url, ['external_reference' => 'RFD_8812345', 'completed_on' => '2027-01-16'])->assertSessionHasErrors('completed_on');
    $this->post($url, ['external_reference' => 'RFD_8812345', 'completed_on' => '2027-01-14'])->assertSessionHasErrors(['completed_on' => 'The refund cannot be completed before the payment was made.']);
    // The same rules apply when the service is called directly.
    expect(fn () => confirmProviderRefund($this, $refund, ['external_reference' => '']))->toThrow(ValidationException::class);

    expect($refund->refresh()->status)->toBe(FeeRefundStatus::AwaitingProvider)
        ->and((string) $this->invoice->refresh()->amount_paid)->toBe('500.00');
});

it('completes a confirmed provider refund exactly once and audits who did what', function () {
    $refund = providerRefund($this);
    $this->actingAs($this->accountant)->post(BRIGHT_SCHOOL."/finance/payments/{$this->online->public_id}/refunds/{$refund->public_id}/confirm", [
        'external_reference' => ' RFD_8812345 ', 'completed_on' => '2027-01-15', 'note' => 'Shown as processed in the dashboard',
    ])->assertSessionHasNoErrors();

    expect($refund->refresh()->status)->toBe(FeeRefundStatus::Completed)
        ->and($refund->external_reference)->toBe('RFD_8812345')
        ->and($refund->confirmed_by)->toBe($this->accountant->id)
        ->and($refund->confirmed_at)->not->toBeNull()
        ->and($refund->refunded_on->toDateString())->toBe('2027-01-15')
        ->and($refund->confirmation_note)->toBe('Shown as processed in the dashboard')
        // Only now is the money taken off the payment and the invoice due again by that amount.
        ->and((string) $this->online->refresh()->refunded_amount)->toBe('200.00')
        ->and($this->online->status)->toBe(FeePaymentStatus::PartiallyRefunded)
        ->and((string) $this->invoice->refresh()->amount_paid)->toBe('300.00')
        ->and($this->invoice->status)->toBe(FeeInvoiceStatus::PartiallyPaid)
        ->and(refundLedgerAgrees($this, $this->ama))->toBe('200.00');

    // A second confirmation changes nothing.
    expect(fn () => confirmProviderRefund($this, $refund, ['external_reference' => 'RFD_9999999']))->toThrow(ValidationException::class, 'already been confirmed')
        ->and(fn () => inSchool($this->bright, fn () => $this->payments->cancelRefund($this->owner, $refund, 'Too late to cancel')))->toThrow(ValidationException::class, 'Only a refund still awaiting');
    expect((string) $this->online->refresh()->refunded_amount)->toBe('200.00')->and($refund->refresh()->external_reference)->toBe('RFD_8812345');

    // One provider refund cannot complete two refund records.
    $second = providerRefund($this, '100.00');
    expect(fn () => confirmProviderRefund($this, $second))->toThrow(ValidationException::class, 'already been recorded for another refund')
        ->and($second->refresh()->status)->toBe(FeeRefundStatus::AwaitingProvider)
        ->and((string) $this->online->refresh()->refunded_amount)->toBe('200.00');

    $audit = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'finance.payment.refund_confirmed')->sole());
    expect($audit->user_id)->toBe($this->accountant->id)
        ->and($audit->metadata)->toMatchArray([
            'refund' => $refund->reference, 'amount' => '200.00', 'external_reference' => 'RFD_8812345', 'completed_on' => '2027-01-15',
            'recorded_by' => $this->owner->id, 'confirmed_by' => $this->accountant->id, 'confirmed_at' => $refund->confirmed_at->toIso8601String(),
        ])
        // The request is still in the history.
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'finance.payment.refund_requested')->count()))->toBe(2);
});

it('cancels a refund that the provider never made', function () {
    $refund = providerRefund($this, '500.00');
    $url = BRIGHT_SCHOOL."/finance/payments/{$this->online->public_id}/refunds/{$refund->public_id}/cancel";

    $this->actingAs($this->bursar)->post($url, ['reason' => 'Parent withdrew the request'])->assertForbidden();
    $this->actingAs($this->owner)->post($url, ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($this->owner)->post($url, ['reason' => 'Parent withdrew the request'])->assertSessionHasNoErrors();

    expect($refund->refresh()->status)->toBe(FeeRefundStatus::Cancelled)
        ->and($refund->cancelled_by)->toBe($this->owner->id)
        ->and($refund->cancellation_reason)->toBe('Parent withdrew the request')
        ->and(inSchool($this->bright, fn () => $this->payments->refundable($this->online->fresh())->amount()))->toBe('500.00')
        ->and(fn () => confirmProviderRefund($this, $refund))->toThrow(ValidationException::class, 'was cancelled')
        ->and(inSchool($this->bright, fn () => FeeRefund::query()->count()))->toBe(1)
        ->and(refundLedgerAgrees($this, $this->ama))->toBe('0.00');
});

it('counts only completed refunds in reports, the dashboard and statements', function () {
    $counter = payFees($this->bright, $this->owner, $this->f['kofi'], '500.00', type: PaymentMethodType::MobileMoney, reference: 'MOMO-77');
    inSchool($this->bright, fn () => $this->payments->refund($this->owner, $counter, [
        'amount' => '50.00', 'school_payment_method_id' => paymentMethod($this->bright)->id, 'refunded_on' => '2027-01-15', 'reason' => 'Overpaid uniform levy',
    ]));
    $pending = providerRefund($this, '200.00');
    $reports = fn (string $type, array $filters = []) => inSchool($this->bright, fn () => app(FinanceReports::class)->run($type, $filters));
    $dashboard = fn () => inSchool($this->bright, fn () => app(FinanceDashboard::class)->build($this->owner, ['term' => (string) $this->term->id]));

    // Received 1000.00, 50.00 given back in cash; the 200.00 awaiting the provider is not deducted.
    $history = $reports('payment-history', ['from' => '2027-01-01', 'to' => '2027-01-31']);
    $byReceipt = collect($history['rows'])->keyBy('receipt');
    expect(inSchool($this->bright, fn () => app(FinanceReports::class)->collected(null, null)->amount()))->toBe('950.00')
        ->and($history['totals'])->toMatchArray(['amount' => '1000.00', 'refunded' => '50.00', 'awaiting' => '200.00'])
        ->and($byReceipt[$this->online->receipt_number])->toMatchArray(['refunded' => '0.00', 'awaiting' => '200.00'])
        ->and($reports('daily-collection', ['from' => '2027-01-15', 'to' => '2027-01-15'])['rows'][0])->toMatchArray(['refunds' => '50.00', 'net' => '950.00'])
        ->and($reports('daily-collection', ['from' => '2027-01-15', 'to' => '2027-01-15'])['summary'][0]['value'])->toBe('GHS 200.00')
        ->and(collect($reports('income-expenditure', ['term' => $this->term->id])['rows'])->keyBy('line')['Less refunds']['amount'])->toBe('-50.00')
        ->and($dashboard()['totals']['collected'])->toBe('950.00')
        ->and($dashboard()['refundsAwaitingProvider'])->toBe(['count' => 1, 'amount' => '200.00']);

    $statement = inSchool($this->bright, fn () => app(StudentAccountService::class)->statement($this->ama->fresh()));
    expect(collect($statement['rows'])->pluck('type')->all())->toBe(['invoice', 'payment'])->and($statement['closing'])->toBe('0.00');

    // Once confirmed, the refund counts everywhere, dated when the provider completed it.
    confirmProviderRefund($this, $pending);
    $history = $reports('payment-history', ['from' => '2027-01-01', 'to' => '2027-01-31']);
    $statement = inSchool($this->bright, fn () => app(StudentAccountService::class)->statement($this->ama->fresh()));

    expect(inSchool($this->bright, fn () => app(FinanceReports::class)->collected(null, null)->amount()))->toBe('750.00')
        ->and($history['totals'])->toMatchArray(['refunded' => '250.00', 'awaiting' => '0.00'])
        ->and($reports('daily-collection', ['from' => '2027-01-15', 'to' => '2027-01-15'])['rows'][0])->toMatchArray(['refunds' => '250.00', 'net' => '750.00'])
        ->and($dashboard()['refundsAwaitingProvider'])->toBe(['count' => 0, 'amount' => '0.00'])
        ->and(collect($statement['rows'])->pluck('type')->all())->toBe(['invoice', 'payment', 'refund'])
        ->and(collect($statement['rows'])->last())->toMatchArray(['debit' => '200.00', 'balance' => '200.00', 'date' => '2027-01-15'])
        ->and($statement['awaitingProvider'])->toBe([])
        ->and(refundLedgerAgrees($this, $this->ama))->toBe('200.00')
        ->and(refundLedgerAgrees($this, $this->f['kofi']))->toBe('50.00');

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/accounts/{$this->ama->public_id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('summary.balance', '200.00')->where('summary.refundsAwaitingProvider', '0.00')->where('statement.closing', '200.00'));
    $pdf = $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/payments/{$this->online->public_id}/receipt")->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf');
});
