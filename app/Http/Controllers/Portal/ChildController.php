<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\PresentsLearner;
use App\Services\Finance\FeeCheckoutService;
use App\Services\Finance\FeePaymentService;
use App\Services\Portal\LearnerOverview;
use App\Services\Portal\PortalAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 12. The parent portal's pages for one child. Every action starts from PortalAccess::child(), which answers 404
 * unless the student is linked to the signed-in guardian through the school's guardian relationships, so changing the
 * student id in the URL never reaches another family's child.
 */
class ChildController extends Controller
{
    use PresentsLearner;

    public function __construct(private readonly PortalAccess $access) {}

    public function show(Request $request, string $student, LearnerOverview $learner, FeeCheckoutService $checkouts, FeePaymentService $payments): Response
    {
        $child = $this->access->child($request->user(), $student);
        $props = $this->learnerProps($learner, $child, (string) $request->query('tab', 'overview'), true);

        return Inertia::render('portal/children/show', $props + [
            'children' => $this->access->children($request->user())->map(fn ($s) => ['id' => $s->public_id, 'name' => $s->full_name])->values()->all(),
            'payOnline' => $props['tab'] === 'fees' ? [
                'providers' => $checkouts->providers(),
                'email' => $request->user()->email,
                'invoices' => $payments->outstanding($child)->map(fn ($i) => ['id' => $i->public_id, 'number' => $i->number, 'balance' => $i->balance()->amount(), 'dueDate' => $i->due_date?->toDateString()])->values()->all(),
            ] : null,
        ]);
    }

    public function reportCard(Request $request, string $student, string $card): HttpResponse
    {
        return $this->reportCardPdf($this->access->child($request->user(), $student), $card);
    }

    public function receipt(Request $request, string $student, string $payment): HttpResponse
    {
        return $this->receiptPdf($this->access->child($request->user(), $student), $payment);
    }

    public function invoice(Request $request, string $student, string $invoice): HttpResponse
    {
        return $this->invoicePdf($this->access->child($request->user(), $student), $invoice);
    }
}
