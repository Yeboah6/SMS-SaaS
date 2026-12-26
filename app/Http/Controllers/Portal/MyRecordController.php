<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\PresentsLearner;
use App\Models\People\Student;
use App\Services\Configuration\SchoolConfigurationService;
use App\Services\Portal\LearnerOverview;
use App\Services\Portal\PortalAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 12. The student portal: the signed-in student's own record only (the student record linked to their account).
 * Read-only. Fees appear only when the school allows it (Settings → Finance → Show fees to students).
 */
class MyRecordController extends Controller
{
    use PresentsLearner;

    public function __construct(private readonly PortalAccess $access, private readonly SchoolConfigurationService $configuration) {}

    public function show(Request $request, LearnerOverview $learner): Response
    {
        return Inertia::render('portal/my/show', $this->learnerProps($learner, $this->own($request), (string) $request->query('tab', 'overview'), $this->showsFees()));
    }

    public function reportCard(Request $request, string $card): HttpResponse
    {
        return $this->reportCardPdf($this->own($request), $card);
    }

    public function receipt(Request $request, string $payment): HttpResponse
    {
        abort_unless($this->showsFees(), 404);

        return $this->receiptPdf($this->own($request), $payment);
    }

    public function invoice(Request $request, string $invoice): HttpResponse
    {
        abort_unless($this->showsFees(), 404);

        return $this->invoicePdf($this->own($request), $invoice);
    }

    private function own(Request $request): Student
    {
        return $this->access->student($request->user()) ?? abort(404);
    }

    private function showsFees(): bool
    {
        return (bool) ($this->configuration->settings('finance')['values']['show_fees_to_students'] ?? false);
    }
}
