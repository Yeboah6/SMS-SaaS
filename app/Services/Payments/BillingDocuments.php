<?php

namespace App\Services\Payments;

use App\Models\Payments\Invoice;
use App\Models\Payments\Receipt;
use App\Support\Money;
use App\Support\Pdf\SimplePdf;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Renders invoices and receipts as PDF from their stored snapshots, so a document always shows what was billed and
 * paid at the time, whatever changed since.
 */
class BillingDocuments
{
    public function invoice(Invoice $invoice): string
    {
        $snapshot = $invoice->snapshot ?? [];
        $pdf = new SimplePdf("Invoice {$invoice->number}");

        $this->header($pdf, 'INVOICE', $snapshot['issuer'] ?? []);
        $pdf->row('Invoice number', $invoice->number)
            ->row('Issued', $this->date($invoice->issued_at))
            ->row('Due', $this->date($invoice->due_at))
            ->row('Status', $invoice->status->label());

        if ($invoice->paid_at !== null) {
            $pdf->row('Paid', $this->date($invoice->paid_at));
        }

        $this->party($pdf, 'Billed to', $snapshot['billed_to'] ?? []);
        $this->items($pdf, $snapshot['items'] ?? [], $invoice->currency, $invoice->money());

        if ($invoice->amount_paid !== null && Money::of($invoice->amount_paid, $invoice->currency)->isPositive()) {
            $pdf->row('Amount paid', $this->money(Money::of($invoice->amount_paid, $invoice->currency)));
        }

        $pdf->space(16)->paragraph('Pay online from the Billing page of your school portal. Payments are processed by the payment provider; this system never stores card or Mobile Money details.', 8);

        return $pdf->output();
    }

    public function receipt(Receipt $receipt): string
    {
        $snapshot = $receipt->snapshot ?? [];
        $pdf = new SimplePdf("Receipt {$receipt->number}");

        $this->header($pdf, 'RECEIPT', $snapshot['issuer'] ?? []);
        $pdf->row('Receipt number', $receipt->number)
            ->row('Issued', $this->date($receipt->issued_at))
            ->row('Payment reference', (string) ($snapshot['payment_reference'] ?? ''))
            ->row('Provider reference', (string) ($snapshot['provider_reference'] ?? ''))
            ->row('Paid with', trim(($snapshot['provider'] ?? '').(isset($snapshot['method']) && $snapshot['method'] ? ' ('.str_replace('_', ' ', (string) $snapshot['method']).')' : '')))
            ->row('Paid on', isset($snapshot['paid_at']) ? $this->date(CarbonImmutable::parse($snapshot['paid_at'])) : '-');

        if (! empty($snapshot['invoice_number'])) {
            $pdf->row('Invoice', (string) $snapshot['invoice_number']);
        }

        $this->party($pdf, 'Received from', $snapshot['received_from'] ?? []);
        $this->items($pdf, $snapshot['items'] ?? [], $receipt->currency, Money::of($receipt->amount, $receipt->currency), 'Amount received');
        $pdf->space(16)->paragraph('This receipt confirms a payment verified with the payment provider.', 8);

        return $pdf->output();
    }

    /**
     * @param  array<string, mixed>  $issuer
     */
    private function header(SimplePdf $pdf, string $title, array $issuer): void
    {
        $pdf->text($title, 20, true)->space(4);
        $pdf->text((string) ($issuer['name'] ?? config('payments.issuer.name')), 11, true);

        foreach (['address', 'email'] as $key) {
            if (! empty($issuer[$key])) {
                $pdf->text((string) $issuer[$key], 9);
            }
        }

        if (! empty($issuer['tax_id'])) {
            $pdf->text('Tax ID: '.$issuer['tax_id'], 9);
        }

        $pdf->space(8)->rule();
    }

    /**
     * @param  array<string, mixed>  $party
     */
    private function party(SimplePdf $pdf, string $label, array $party): void
    {
        $pdf->space(8)->text($label, 10, true);

        foreach (['name', 'address', 'digital_address', 'email', 'phone'] as $key) {
            if (! empty($party[$key])) {
                $pdf->text((string) $party[$key], 9);
            }
        }

        if (! empty($party['code'])) {
            $pdf->text('School code: '.$party['code'], 9);
        }

        if (! empty($party['tax_id'])) {
            $pdf->text('Tax ID: '.$party['tax_id'], 9);
        }

        $pdf->space(8)->rule();
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function items(SimplePdf $pdf, array $items, string $currency, Money $total, string $totalLabel = 'Total due'): void
    {
        $pdf->row('Description', 'Amount', 10, true);

        foreach ($items as $item) {
            $pdf->row(mb_substr((string) ($item['description'] ?? ''), 0, 70), $this->money(Money::of((string) ($item['amount'] ?? '0'), $currency)), 9);
        }

        $pdf->rule()->row($totalLabel, $this->money($total), 11, true);
    }

    private function money(Money $money): string
    {
        [$whole, $fraction] = array_pad(explode('.', $money->amount()), 2, '00');

        return $money->currency.' '.number_format((int) $whole).'.'.$fraction;
    }

    private function date(?CarbonInterface $date): string
    {
        return $date?->format('j M Y') ?? '-';
    }
}
