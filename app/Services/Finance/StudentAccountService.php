<?php

namespace App\Services\Finance;

use App\Enums\Finance\FeeInvoiceStatus;
use App\Enums\Finance\FeePaymentStatus;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\Finance\FeeRefund;
use App\Models\People\Student;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * A student's financial account, built from their invoices, payments and refunds (no separate balance is stored, so
 * nothing can drift). Balance = total of invoices that are not cancelled − what has been paid on them; payments are
 * always fully allocated, so this equals invoices − payments + reversals + refunds. Only completed refunds count: a
 * refund still awaiting the payment provider changes nothing until it is confirmed and is listed apart (Phase 11.1).
 * The account belongs to the student record, so it stays complete after a class change, a transfer or leaving the
 * school.
 */
class StudentAccountService
{
    public function __construct(private readonly FinanceSettings $settings) {}

    /**
     * @return array{currency: string, invoiced: string, reductions: string, paid: string, balance: string, overdue: string, openInvoices: int, refundsAwaitingProvider: string}
     */
    public function summary(Student $student): array
    {
        $currency = $this->settings->currency();
        $invoices = FeeInvoice::query()->where('student_id', $student->getKey())->notCancelled()->get(['id', 'status', 'total', 'amount_paid', 'reductions_total', 'due_date', 'currency']);
        $sum = fn (Collection $rows, string $column) => $rows->reduce(fn (Money $total, FeeInvoice $i) => $total->plus(Money::of($i->{$column}, $currency)), Money::zero($currency));
        $invoiced = $sum($invoices, 'total');
        $paid = $sum($invoices, 'amount_paid');
        $overdue = $invoices->filter(fn (FeeInvoice $i) => $i->isOverdue())->reduce(fn (Money $t, FeeInvoice $i) => $t->plus($i->balance()), Money::zero($currency));

        return [
            'currency' => $currency,
            'invoiced' => $invoiced->amount(),
            'reductions' => $sum($invoices, 'reductions_total')->amount(),
            'paid' => $paid->amount(),
            'balance' => $invoiced->minus($paid)->amount(),
            'overdue' => $overdue->amount(),
            'openInvoices' => $invoices->filter(fn (FeeInvoice $i) => $i->status->isOpen())->count(),
            'refundsAwaitingProvider' => $this->awaitingProvider($student)->reduce(fn (Money $t, FeeRefund $r) => $t->plus(Money::of((string) $r->amount, $currency)), Money::zero($currency))->amount(),
        ];
    }

    /**
     * Refunds recorded for the student's online payments that the provider has not yet been confirmed to have made.
     *
     * @return EloquentCollection<int, FeeRefund>
     */
    public function awaitingProvider(Student $student): EloquentCollection
    {
        return FeeRefund::query()->awaitingProvider()->whereHas('payment', fn ($q) => $q->where('student_id', $student->getKey()))
            ->with('payment:id,public_id,receipt_number')->orderBy('id')->get();
    }

    /**
     * Chronological statement with a running balance (debits raise what is owed, credits lower it).
     * Entries are ordered by their accounting date, then by kind (invoices, payments, reversals and
     * refunds, cancellations), then by the moment they were recorded.
     *
     * Refunds awaiting the payment provider are not entries (they have not happened yet); they are returned apart in
     * 'awaitingProvider' so the statement can show them without counting them.
     *
     * @return array{rows: array<int, array<string, mixed>>, opening: string, closing: string, awaitingProvider: array<int, array<string, mixed>>}
     */
    public function statement(Student $student, ?string $from = null, ?string $to = null): array
    {
        $currency = $this->settings->currency();
        $entries = collect();

        foreach (FeeInvoice::query()->where('student_id', $student->getKey())->with('term:id,name')->get() as $invoice) {
            $entries->push(['date' => $invoice->issue_date->toDateString(), 'order' => 1, 'at' => $invoice->created_at?->toDateTimeString(), 'type' => 'invoice', 'reference' => $invoice->number, 'id' => $invoice->public_id,
                'description' => ($invoice->kind->label()).($invoice->term ? ' · '.$invoice->term->name : ''), 'debit' => Money::of($invoice->total, $currency), 'credit' => null]);

            if ($invoice->status === FeeInvoiceStatus::Cancelled) {
                $entries->push(['date' => $invoice->cancelled_at->toDateString(), 'order' => 4, 'at' => $invoice->cancelled_at->toDateTimeString(), 'type' => 'cancellation', 'reference' => $invoice->number, 'id' => $invoice->public_id,
                    'description' => 'Invoice cancelled: '.$invoice->cancellation_reason, 'debit' => null, 'credit' => Money::of($invoice->total, $currency)]);
            }
        }

        foreach (FeePayment::query()->where('student_id', $student->getKey())->with('method:id,name')->get() as $payment) {
            $entries->push(['date' => $payment->payment_date->toDateString(), 'order' => 2, 'at' => $payment->created_at?->toDateTimeString(), 'type' => 'payment', 'reference' => $payment->receipt_number, 'id' => $payment->public_id,
                'description' => 'Payment · '.($payment->method?->name ?? $payment->method_type->label()), 'debit' => null, 'credit' => Money::of($payment->amount, $currency)]);

            if ($payment->status === FeePaymentStatus::Reversed) {
                $entries->push(['date' => $payment->reversed_at->toDateString(), 'order' => 3, 'at' => $payment->reversed_at->toDateTimeString(), 'type' => 'reversal', 'reference' => $payment->receipt_number, 'id' => $payment->public_id,
                    'description' => 'Payment reversed: '.$payment->reversal_reason, 'debit' => $payment->netAmountBeforeReversal($currency), 'credit' => null]);
            }
        }

        foreach (FeeRefund::query()->completed()->whereHas('payment', fn ($q) => $q->where('student_id', $student->getKey()))->get() as $refund) {
            $entries->push(['date' => $refund->refunded_on->toDateString(), 'order' => 3, 'at' => ($refund->confirmed_at ?? $refund->created_at)?->toDateTimeString(), 'type' => 'refund', 'reference' => $refund->reference, 'id' => null,
                'description' => 'Refund'.($refund->external_reference ? ' through the provider ('.$refund->external_reference.')' : '').': '.$refund->reason, 'debit' => Money::of($refund->amount, $currency), 'credit' => null]);
        }

        $balance = Money::zero($currency);
        $opening = Money::zero($currency);
        $rows = [];

        foreach ($entries->sortBy([['date', 'asc'], ['order', 'asc'], ['at', 'asc']]) as $entry) {
            $balance = $balance->plus($entry['debit'] ?? Money::zero($currency))->minus($entry['credit'] ?? Money::zero($currency));

            if ($from !== null && $entry['date'] < $from) {
                $opening = $balance;

                continue;
            }

            if ($to !== null && $entry['date'] > $to) {
                continue;
            }

            $rows[] = [...$entry, 'debit' => $entry['debit']?->amount(), 'credit' => $entry['credit']?->amount(), 'balance' => $balance->amount()];
        }

        return [
            'rows' => $rows,
            'opening' => $opening->amount(),
            'closing' => ($rows === [] ? $opening : Money::of(end($rows)['balance'], $currency))->amount(),
            'awaitingProvider' => $this->awaitingProvider($student)->map(fn (FeeRefund $r) => [
                'reference' => $r->reference, 'amount' => (string) $r->amount, 'recordedOn' => $r->created_at?->toDateString(), 'reason' => $r->reason,
                'payment' => $r->payment ? ['id' => $r->payment->public_id, 'receipt' => $r->payment->receipt_number] : null,
            ])->values()->all(),
        ];
    }
}
