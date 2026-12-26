<?php

namespace App\Http\Controllers\Portal\Concerns;

use App\Enums\Academic\ReportCardStatus;
use App\Enums\Finance\FeePaymentSource;
use App\Models\Examinations\ReportCard;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\People\Student;
use App\Services\Examinations\ReportCardDocument;
use App\Services\Examinations\ReportCardService;
use App\Services\Finance\FinanceDocuments;
use App\Services\Portal\LearnerOverview;
use Illuminate\Http\Response as HttpResponse;

/**
 * Phase 12. The student pages shared by the parent portal (a guardian's child) and the student portal (the student's
 * own record). Callers resolve the student through PortalAccess first; every document below is then looked up among
 * that student's own records only, so another student's report card, invoice or receipt is "not found".
 */
trait PresentsLearner
{
    public const TABS = ['overview', 'attendance', 'results', 'report-cards', 'timetable', 'fees'];

    /**
     * @return array<string, mixed>
     */
    protected function learnerProps(LearnerOverview $learner, Student $student, string $tab, bool $fees): array
    {
        $tab = in_array($tab, self::TABS, true) && ($tab !== 'fees' || $fees) ? $tab : 'overview';

        return [
            'tab' => $tab,
            'showFees' => $fees,
            'profile' => $learner->profile($student),
            'overview' => $tab === 'overview' ? [
                'attendance' => $learner->attendance($student, 0)['summary'],
                'examinations' => $learner->upcomingExaminations($student, 5),
                'fees' => $fees ? $learner->feeSummary($student) : null,
            ] : null,
            'attendance' => $tab === 'attendance' ? $learner->attendance($student) : null,
            'results' => $tab === 'results' ? $learner->results($student) : null,
            'reportCards' => $tab === 'report-cards' ? $learner->reportCards($student) : null,
            'timetable' => $tab === 'timetable' ? $learner->timetable($student) : null,
            'fees' => $tab === 'fees' && $fees ? $learner->fees($student) : null,
        ];
    }

    protected function reportCardPdf(Student $student, string $cardId): HttpResponse
    {
        $card = ReportCard::query()->where('public_id', $cardId)->where('student_id', $student->getKey())
            ->where('status', ReportCardStatus::Published->value)->firstOrFail();
        $content = app(ReportCardService::class)->content($card);

        return response(app(ReportCardDocument::class)->render($content, false), 200, $this->pdfHeaders('report-card-'.$student->admission_number.'-v'.$card->version));
    }

    protected function receiptPdf(Student $student, string $paymentId): HttpResponse
    {
        $payment = FeePayment::query()->where('public_id', $paymentId)->where('student_id', $student->getKey())
            ->where('source', '!=', FeePaymentSource::Sale->value)->firstOrFail();

        return response(app(FinanceDocuments::class)->receipt($payment), 200, $this->pdfHeaders('receipt-'.$payment->receipt_number));
    }

    protected function invoicePdf(Student $student, string $invoiceId): HttpResponse
    {
        $invoice = FeeInvoice::query()->where('public_id', $invoiceId)->where('student_id', $student->getKey())->notCancelled()->firstOrFail();

        return response(app(FinanceDocuments::class)->invoice($invoice), 200, $this->pdfHeaders('invoice-'.$invoice->number));
    }

    /**
     * @return array<string, string>
     */
    private function pdfHeaders(string $name): array
    {
        return [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9-]/', '-', $name).'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
    }
}
