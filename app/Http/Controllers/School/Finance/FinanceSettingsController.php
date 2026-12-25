<?php

namespace App\Http\Controllers\School\Finance;

use App\Enums\Finance\PaymentMethodType;
use App\Http\Controllers\Controller;
use App\Models\Finance\SchoolPaymentMethod;
use App\Services\Finance\FeeCheckoutService;
use App\Services\Finance\FinanceSettings;
use App\Services\Finance\PaymentMethodService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Finance settings (finance.manage): the payment methods staff can record and the fee policy (credit sales, default
 * due days). Numbering, receipt text and currency stay in the school settings from Phase 8. Online settlement is
 * shown read-only: only the platform operator links a school's subaccount.
 */
class FinanceSettingsController extends Controller
{
    public function __construct(private readonly PaymentMethodService $methods, private readonly FinanceSettings $settings) {}

    public function index(FeeCheckoutService $checkouts): Response
    {
        $this->methods->ensureDefaults();

        return Inertia::render('school/finance/settings', [
            'methods' => SchoolPaymentMethod::query()->where('type', '!=', PaymentMethodType::Online->value)->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn (SchoolPaymentMethod $m) => ['id' => $m->getKey(), 'name' => $m->name, 'type' => $m->type->value, 'typeLabel' => $m->type->label(), 'requiresReference' => $m->requires_reference, 'isActive' => $m->is_active])->all(),
            'types' => collect(PaymentMethodType::cases())->reject(fn (PaymentMethodType $t) => $t === PaymentMethodType::Online)
                ->map(fn (PaymentMethodType $t) => ['value' => $t->value, 'label' => $t->label()])->values()->all(),
            'policy' => $this->settings->policy(),
            'online' => [
                'providers' => $checkouts->providers(),
                'linked' => collect(FinanceSettings::PROVIDERS)->filter(fn ($p) => $this->settings->subaccount($p) !== null)->values()->all(),
            ],
            'currency' => $this->settings->currency(),
        ]);
    }

    public function storeMethod(Request $request): RedirectResponse
    {
        $method = $this->methods->create($request->user(), $request->validate(PaymentMethodService::rules()));

        return back()->with('success', "{$method->name} added.");
    }

    public function updateMethod(Request $request, SchoolPaymentMethod $method): RedirectResponse
    {
        abort_if($method->type === PaymentMethodType::Online, 404);
        $this->methods->update($request->user(), $method, $request->validate(PaymentMethodService::rules($method)));

        return back()->with('success', 'Payment method saved.');
    }

    public function updatePolicy(Request $request): RedirectResponse
    {
        $this->settings->updatePolicy($request->user(), $request->only(['allow_credit_sales', 'default_due_days']));

        return back()->with('success', 'Finance settings saved.');
    }
}
