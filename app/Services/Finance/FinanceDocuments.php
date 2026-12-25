<?php

namespace App\Services\Finance;

use App\Enums\Finance\FeeInvoiceStatus;
use App\Enums\Finance\FeePaymentStatus;
use App\Enums\Finance\FeeRefundStatus;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeeInvoiceItem;
use App\Models\Finance\FeePayment;
use App\Models\Inventory\InventorySale;
use App\Models\People\Student;
use App\Services\Tenancy\SchoolContext;
use App\Support\Money;
use App\Support\Pdf\SimplePdf;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Printable school-fee documents: invoices, payment receipts, student statements and sale receipts. They are rendered
 * from the stored records each time, so a reversed payment or cancelled invoice is always shown as such.
 */
class FinanceDocuments
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly FinanceSettings $settings,
        private readonly StudentAccountService $accounts,
    ) {}

    public function invoice(FeeInvoice $invoice): string
    {
        $invoice->loadMissing(['student', 'schoolClass:id,name', 'stream:id,name', 'term:id,name', 'academicYear:id,name', 'items']);
        $currency = $invoice->currency;
        $pdf = new SimplePdf("Invoice {$invoice->number}");

        $this->header($pdf, $invoice->status === FeeInvoiceStatus::Cancelled ? 'INVOICE (CANCELLED)' : 'INVOICE');
        $pdf->row('Invoice number', $invoice->number)
            ->row('Issued', $this->date($invoice->issue_date))
            ->row('Due', $this->date($invoice->due_date))
            ->row('Status', $invoice->status === FeeInvoiceStatus::Cancelled ? 'Cancelled' : ucwords(str_replace('_', ' ', $invoice->displayStatus())));

        if ($invoice->term || $invoice->academicYear) {
            $pdf->row('Period', trim(($invoice->term?->name ?? '').' '.($invoice->academicYear?->name ?? '')));
        }

        $this->student($pdf, 'Billed to', $invoice->student, trim(($invoice->schoolClass?->name ?? '').' '.($invoice->stream?->name ?? '')));

        $columns = [0, 330, 380, 450];
        $pdf->columns(['Description', 'Qty', 'Unit', 'Amount'], $columns, 9, true, '#EEF1F5');

        foreach ($invoice->items->sortBy('id') as $item) {
            /** @var FeeInvoiceItem $item */
            $pdf->columns([
                $item->description.($item->is_mandatory === false && ! $item->kind->isReduction() ? ' (optional)' : ''),
                $item->kind->isReduction() ? '' : (string) $item->quantity,
                $item->kind->isReduction() ? '' : $this->plain(Money::of((string) $item->unit_amount, $currency)),
                $this->plain(Money::of((string) $item->amount, $currency)),
            ], $columns, 9);
        }

        $pdf->space(2)->rule()
            ->row('Subtotal', $this->money(Money::of((string) $invoice->subtotal, $currency)));

        if (Money::of((string) $invoice->reductions_total, $currency)->isPositive()) {
            $pdf->row('Discounts and scholarships', '-'.$this->money(Money::of((string) $invoice->reductions_total, $currency)));
        }

        $pdf->row('Total', $this->money(Money::of((string) $invoice->total, $currency)), 10, true)
            ->row('Paid', $this->money(Money::of((string) $invoice->amount_paid, $currency)))
            ->row('Balance due', $this->money($invoice->status === FeeInvoiceStatus::Cancelled ? Money::zero($currency) : $invoice->balance()), 11, true);

        if ($invoice->status === FeeInvoiceStatus::Cancelled) {
            $pdf->space(6)->paragraph('Cancelled on '.$this->date($invoice->cancelled_at).': '.$invoice->cancellation_reason, 9);
        }

        $this->footer($pdf, true);

        return $pdf->output();
    }

    public function receipt(FeePayment $payment): string
    {
        $payment->loadMissing(['student', 'method:id,name', 'receiver:id,name', 'allocations.invoice:id,number', 'refunds']);
        $currency = $payment->currency;
        $pdf = new SimplePdf("Receipt {$payment->receipt_number}");

        $this->header($pdf, $payment->status === FeePaymentStatus::Reversed ? 'RECEIPT (REVERSED)' : 'RECEIPT');
        $pdf->row('Receipt number', $payment->receipt_number)
            ->row('Payment date', $this->date($payment->payment_date))
            ->row('Method', $payment->method?->name ?? $payment->method_type->label());

        if ($payment->transaction_reference) {
            $pdf->row('Transaction reference', $payment->transaction_reference);
        }

        if ($payment->payer_name) {
            $pdf->row('Paid by', $payment->payer_name);
        }

        $pdf->row('Received by', $payment->receiver?->name ?? 'Online payment (verified with the provider)');
        $this->student($pdf, 'Received for', $payment->student);

        $pdf->row('Applied to', 'Amount', 10, true);

        foreach ($payment->allocations as $allocation) {
            $pdf->row('Invoice '.$allocation->invoice?->number, $this->money(Money::of((string) $allocation->amount, $currency)), 9);
        }

        $pdf->rule()->row('Amount received', $this->money(Money::of((string) $payment->amount, $currency)), 11, true);

        foreach ($payment->refunds as $refund) {
            match ($refund->status) {
                FeeRefundStatus::Completed => $pdf->row('Refunded '.$this->date($refund->refunded_on).' ('.$refund->reference.')', '-'.$this->money(Money::of((string) $refund->amount, $currency)), 9),
                // Not yet made: shown for information, not taken off.
                FeeRefundStatus::AwaitingProvider => $pdf->row('Refund awaiting the provider ('.$refund->reference.')', $this->money(Money::of((string) $refund->amount, $currency)), 9),
                FeeRefundStatus::Cancelled => null,
            };
        }

        if ($payment->status === FeePaymentStatus::Reversed) {
            $pdf->space(6)->paragraph('This payment was reversed on '.$this->date($payment->reversed_at).': '.$payment->reversal_reason, 9);
        }

        $this->footer($pdf, false);

        return $pdf->output();
    }

    public function statement(Student $student, ?string $from, ?string $to): string
    {
        $statement = $this->accounts->statement($student, $from, $to);
        $summary = $this->accounts->summary($student);
        $currency = $this->settings->currency();
        $pdf = new SimplePdf("Statement {$student->admission_number}");

        $this->header($pdf, 'STATEMENT OF ACCOUNT');
        $pdf->row('Period', ($from ? $this->date(CarbonImmutable::parse($from)) : 'Start').' to '.($to ? $this->date(CarbonImmutable::parse($to)) : 'today'))
            ->row('Printed', $this->date(now()));
        $this->student($pdf, 'Student', $student);

        $columns = [0, 62, 150, 340, 400, 455];
        $pdf->columns(['Date', 'Reference', 'Description', 'Debit', 'Credit', 'Balance'], $columns, 9, true, '#EEF1F5');
        $pdf->columns(['', '', 'Opening balance', '', '', $this->plain(Money::of($statement['opening'], $currency))], $columns, 9);

        foreach ($statement['rows'] as $row) {
            $pdf->columns([
                $row['date'], (string) $row['reference'], (string) $row['description'],
                $row['debit'] ? $this->plain(Money::of($row['debit'], $currency)) : '',
                $row['credit'] ? $this->plain(Money::of($row['credit'], $currency)) : '',
                $this->plain(Money::of($row['balance'], $currency)),
            ], $columns, 8.5);
        }

        $pdf->space(2)->rule()->row('Closing balance', $this->money(Money::of($statement['closing'], $currency)), 11, true)
            ->row('Overdue today', $this->money(Money::of($summary['overdue'], $currency)));

        if ($statement['awaitingProvider'] !== []) {
            $pdf->space(6)->paragraph('Refunds awaiting the payment provider. These have been requested but are not yet confirmed as made, so they are not included above.', 9);

            foreach ($statement['awaitingProvider'] as $pending) {
                $pdf->row($pending['reference'].' (receipt '.($pending['payment']['receipt'] ?? '—').')', $this->money(Money::of($pending['amount'], $currency)), 9);
            }
        }

        $this->footer($pdf, true);

        return $pdf->output();
    }

    public function saleReceipt(InventorySale $sale): string
    {
        $sale->loadMissing(['student', 'items.item:id,name,sku', 'invoice', 'payment.method:id,name', 'seller:id,name']);
        $currency = $sale->currency;
        $pdf = new SimplePdf("Sale {$sale->reference}");

        $this->header($pdf, $sale->voided_at ? 'SALE RECEIPT (VOIDED)' : 'SALE RECEIPT');
        $pdf->row('Sale reference', $sale->reference)
            ->row('Date', $this->date($sale->sale_date))
            ->row('Sold by', (string) ($sale->seller?->name ?? '-'));

        if ($sale->payment) {
            $pdf->row('Receipt number', $sale->payment->receipt_number)
                ->row('Paid with', $sale->payment->method?->name ?? $sale->payment->method_type->label());
        }

        $this->student($pdf, 'Sold to', $sale->student);

        $columns = [0, 300, 360, 440];
        $pdf->columns(['Item', 'Qty', 'Unit price', 'Amount'], $columns, 9, true, '#EEF1F5');

        foreach ($sale->items as $line) {
            $pdf->columns([
                trim(($line->item?->name ?? '').' '.($line->item?->sku ? '('.$line->item->sku.')' : '')), (string) $line->quantity,
                $this->plain(Money::of((string) $line->unit_price, $currency)), $this->plain(Money::of((string) $line->line_total, $currency)),
            ], $columns, 9);
        }

        $pdf->space(2)->rule()->row('Subtotal', $this->money(Money::of((string) $sale->subtotal, $currency)));

        if (Money::of((string) $sale->discount_amount, $currency)->isPositive()) {
            $pdf->row('Discount', '-'.$this->money(Money::of((string) $sale->discount_amount, $currency)));
        }

        $pdf->row('Total', $this->money(Money::of((string) $sale->total, $currency)), 11, true)
            ->row('Paid', $this->money(Money::of((string) ($sale->invoice?->amount_paid ?? '0'), $currency)));

        if ($sale->invoice && ! $sale->voided_at && $sale->invoice->balance()->isPositive()) {
            $pdf->row('Charged to the student account', $this->money($sale->invoice->balance()), 10, true);
        }

        if ($sale->voided_at) {
            $pdf->space(6)->paragraph('This sale was voided on '.$this->date($sale->voided_at).': '.$sale->void_reason, 9);
        }

        $this->footer($pdf, false);

        return $pdf->output();
    }

    // ---------------------------------------------------------------- layout

    private function header(SimplePdf $pdf, string $title): void
    {
        $school = $this->context->schoolOrFail();
        $profile = $school->profile;

        if (! empty($profile?->primary_color)) {
            $pdf->bar($profile->primary_color, 6);
        }

        $pdf->text((string) $school->name, 14, true);
        $contact = collect([collect([$school->address_line, $school->city, $school->region])->filter()->implode(', '), $school->phone, $school->email])->filter()->implode('  ·  ');

        if ($contact !== '') {
            $pdf->text($contact, 8);
        }

        $pdf->space(6)->text($title, 16, true)->space(2)->rule();
    }

    private function student(SimplePdf $pdf, string $label, ?Student $student, ?string $class = null): void
    {
        $pdf->space(6)->text($label, 10, true);

        if ($student) {
            $pdf->text($student->full_name, 10)->text('Admission number: '.$student->admission_number, 9);
        }

        if ($class) {
            $pdf->text('Class: '.$class, 9);
        }

        $pdf->space(6)->rule();
    }

    private function footer(SimplePdf $pdf, bool $instructions): void
    {
        $texts = $this->settings->documentTexts();

        if ($instructions && ! empty($texts['instructions'])) {
            $pdf->space(12)->text('How to pay', 9, true)->paragraph((string) $texts['instructions'], 8);
        }

        if (! empty($texts['footer'])) {
            $pdf->space(10)->paragraph((string) $texts['footer'], 8);
        }
    }

    private function money(Money $money): string
    {
        return $money->currency.' '.$this->plain($money);
    }

    private function plain(Money $money): string
    {
        $amount = $money->amount();
        $negative = str_starts_with($amount, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($amount, '-')), 2, '00');

        return ($negative ? '-' : '').number_format((int) $whole).'.'.$fraction;
    }

    private function date(?CarbonInterface $date): string
    {
        return $date?->format('j M Y') ?? '-';
    }
}
