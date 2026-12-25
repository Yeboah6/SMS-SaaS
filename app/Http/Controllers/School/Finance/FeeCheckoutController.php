<?php

namespace App\Http\Controllers\School\Finance;

use App\Enums\Finance\FeeCheckoutStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Models\Finance\FeeCheckout;
use App\Models\Finance\FeeInvoice;
use App\Models\People\Student;
use App\Services\Finance\FeeCheckoutService;
use App\Services\Finance\FeePaymentService;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Online school-fee payments through the provider's hosted checkout. The money settles to the school's own
 * subaccount; a payment is recorded only after the provider confirms it (on return, by webhook or by the scheduler),
 * never because the browser says so. The list doubles as the reconciliation record of every checkout started.
 */
class FeeCheckoutController extends Controller
{
    use PresentsFinance;

    public function __construct(private readonly FeeCheckoutService $checkouts) {}

    public function index(Request $request): Response
    {
        [$filters, $values] = $this->filters($request, [
            'status' => ['nullable', Rule::in(FeeCheckoutStatus::values())],
            'page' => ['nullable', 'integer'],
        ]);

        $checkouts = FeeCheckout::query()->with(['student:id,public_id,first_name,middle_name,last_name,admission_number,status', 'payment:id,public_id,receipt_number', 'initiator:id,name'])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->latest('id')->paginate(25)->withQueryString();

        return Inertia::render('school/finance/online-payments/index', [
            'checkouts' => PaginatedProps::from($checkouts, fn (FeeCheckout $c) => $this->row($c)),
            'filters' => $values,
            'statuses' => FeeCheckoutStatus::options(),
            'available' => $this->checkouts->providers() !== [],
        ]);
    }

    public function create(Request $request, FeePaymentService $payments): Response
    {
        $student = $request->filled('student') ? Student::query()->where('public_id', (string) $request->query('student'))->first() : null;

        return Inertia::render('school/finance/online-payments/create', [
            'providers' => $this->checkouts->providers(),
            'student' => $student ? $this->studentBrief($student) + ['class' => $this->currentClass($student)] : null,
            'invoices' => $student ? $payments->outstanding($student)->load(['academicYear:id,name', 'schoolClass:id,name', 'stream:id,name'])
                ->map(fn (FeeInvoice $i) => $this->invoiceRow($i->setRelation('student', $student)))->values()->all() : [],
            'currency' => $this->currency(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $checkout = $this->checkouts->start($request->user(), $request->validate(FeeCheckoutService::rules()), url('/school/finance/online-payments/{checkout}/return'));

        return redirect("/school/finance/online-payments/{$checkout->public_id}")->with('success', 'Checkout created. Open the payment page to pay.');
    }

    public function show(FeeCheckout $checkout): Response
    {
        $checkout->load(['student', 'payment:id,public_id,receipt_number', 'initiator:id,name']);
        $numbers = FeeInvoice::query()->whereIn('public_id', collect($checkout->allocations)->pluck('invoice'))->pluck('number', 'public_id');

        return Inertia::render('school/finance/online-payments/show', [
            'checkout' => $this->row($checkout) + [
                'checkoutUrl' => $checkout->status === FeeCheckoutStatus::Pending ? $checkout->checkout_url : null,
                'providerStatus' => $checkout->provider_status,
                'failureReason' => $checkout->failure_reason,
                'verifiedAt' => $checkout->verified_at?->toIso8601String(),
                'lastCheckedAt' => $checkout->last_checked_at?->toIso8601String(),
                'allocations' => collect($checkout->allocations)->map(fn ($a) => ['invoice' => $numbers[$a['invoice']] ?? $a['invoice'], 'invoiceId' => $a['invoice'], 'amount' => $a['amount']])->all(),
            ],
        ]);
    }

    /** Where the provider sends the payer back: the checkout is verified with the provider, whatever the URL says. */
    public function return(FeeCheckout $checkout): RedirectResponse
    {
        $this->verifyThrottled($checkout, 'callback');

        return redirect("/school/finance/online-payments/{$checkout->public_id}");
    }

    public function refresh(FeeCheckout $checkout): RedirectResponse
    {
        $checkout = $this->verifyThrottled($checkout, 'manual');

        return back()->with($checkout->status === FeeCheckoutStatus::Successful ? 'success' : 'error', match ($checkout->status) {
            FeeCheckoutStatus::Successful => 'The provider confirmed the payment. It has been recorded.',
            FeeCheckoutStatus::Failed => 'The provider reports that the payment did not go through.',
            FeeCheckoutStatus::Review => 'The provider transaction does not match this checkout. It needs review before anything is recorded.',
            FeeCheckoutStatus::Expired => 'The checkout expired without a payment.',
            default => 'The provider has not confirmed a payment yet.',
        });
    }

    private function verifyThrottled(FeeCheckout $checkout, string $source): FeeCheckout
    {
        $key = 'fee-checkout-verify:'.$checkout->getKey();

        if (RateLimiter::tooManyAttempts($key, 6)) {
            return $checkout;
        }

        RateLimiter::hit($key, 60);

        return $this->checkouts->verify($checkout, $source);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(FeeCheckout $c): array
    {
        return [
            'id' => $c->public_id,
            'reference' => $c->reference,
            'student' => $this->studentBrief($c->student),
            'provider' => ucfirst($c->provider),
            'amount' => (string) $c->amount,
            'currency' => $c->currency,
            'status' => $c->status->value,
            'payment' => $c->payment ? ['id' => $c->payment->public_id, 'receipt' => $c->payment->receipt_number] : null,
            'startedBy' => $c->initiator?->name,
            'startedAt' => $c->created_at?->toIso8601String(),
        ];
    }
}
