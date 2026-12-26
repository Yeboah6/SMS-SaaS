<?php

namespace App\Http\Controllers\Portal;

use App\Enums\Finance\FeeCheckoutStatus;
use App\Http\Controllers\Controller;
use App\Models\Finance\FeeCheckout;
use App\Models\Finance\FeeInvoice;
use App\Services\Finance\FeeCheckoutService;
use App\Services\Portal\PortalAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 12. Paying a child's fees online from the parent portal, through the school's provider-hosted checkout (Phase 7
 * and 11 infrastructure). No card or wallet details reach the application, and nothing is recorded until the provider
 * confirms the transaction (on return here, or by webhook). A guardian sees only the checkouts they started themselves
 * for their own children.
 */
class PortalPaymentController extends Controller
{
    public function __construct(private readonly PortalAccess $access, private readonly FeeCheckoutService $checkouts) {}

    public function store(Request $request, string $student): RedirectResponse
    {
        $child = $this->access->child($request->user(), $student);
        $data = $request->validate(array_diff_key(FeeCheckoutService::rules(), ['student_id' => true]));

        $checkout = $this->checkouts->startForGuardian($request->user(), $child, $data, url('/portal/payments/{checkout}/return'));

        return redirect("/portal/payments/{$checkout->public_id}")->with('success', 'Your payment is ready. Continue to the payment page to pay.');
    }

    public function show(Request $request, string $checkout): Response
    {
        $checkout = $this->own($request, $checkout);
        $numbers = FeeInvoice::query()->whereIn('public_id', collect($checkout->allocations)->pluck('invoice'))->pluck('number', 'public_id');

        return Inertia::render('portal/payments/show', [
            'checkout' => [
                'id' => $checkout->public_id,
                'reference' => $checkout->reference,
                'student' => ['id' => $checkout->student?->public_id, 'name' => $checkout->student?->full_name],
                'provider' => ucfirst($checkout->provider),
                'amount' => (string) $checkout->amount,
                'currency' => $checkout->currency,
                'status' => $checkout->status->value,
                'checkoutUrl' => $checkout->status === FeeCheckoutStatus::Pending ? $checkout->checkout_url : null,
                'receipt' => $checkout->payment ? ['id' => $checkout->payment->public_id, 'number' => $checkout->payment->receipt_number] : null,
                'startedAt' => $checkout->created_at?->toIso8601String(),
                'allocations' => collect($checkout->allocations)->map(fn ($a) => ['invoice' => $numbers[$a['invoice']] ?? '—', 'amount' => $a['amount']])->all(),
            ],
        ]);
    }

    /** Where the provider sends the payer back: the checkout is verified with the provider, whatever the URL says. */
    public function return(Request $request, string $checkout): RedirectResponse
    {
        $checkout = $this->own($request, $checkout);
        $this->verify($checkout, 'callback');

        return redirect("/portal/payments/{$checkout->public_id}");
    }

    public function refresh(Request $request, string $checkout): RedirectResponse
    {
        $checkout = $this->verify($this->own($request, $checkout), 'manual');

        return back()->with($checkout->status === FeeCheckoutStatus::Successful ? 'success' : 'error', match ($checkout->status) {
            FeeCheckoutStatus::Successful => 'The payment provider confirmed your payment. It has been recorded.',
            FeeCheckoutStatus::Failed => 'The payment provider reports that the payment did not go through.',
            FeeCheckoutStatus::Review => 'The school needs to check this payment before it is recorded.',
            FeeCheckoutStatus::Expired => 'The payment page expired without a payment.',
            default => 'The payment provider has not confirmed a payment yet.',
        });
    }

    /** A checkout this guardian started, for a child still linked to them. Anything else is not found. */
    private function own(Request $request, string $publicId): FeeCheckout
    {
        $checkout = FeeCheckout::query()->where('public_id', $publicId)->where('initiated_by', $request->user()->getKey())
            ->with(['student', 'payment:id,public_id,receipt_number'])->firstOrFail();

        $this->access->child($request->user(), (string) $checkout->student?->public_id);

        return $checkout;
    }

    private function verify(FeeCheckout $checkout, string $source): FeeCheckout
    {
        $key = 'fee-checkout-verify:'.$checkout->getKey();

        if (RateLimiter::tooManyAttempts($key, 6)) {
            return $checkout;
        }

        RateLimiter::hit($key, 60);

        return $this->checkouts->verify($checkout, $source);
    }
}
