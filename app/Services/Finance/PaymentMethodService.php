<?php

namespace App\Services\Finance;

use App\Enums\Finance\PaymentMethodType;
use App\Enums\Permission;
use App\Models\Finance\SchoolPaymentMethod;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The payment methods a school uses for fees, sales, refunds and expenses. Every school starts with cash, Mobile
 * Money, bank transfer and cheque; the school can rename them, add its own and switch them off (never delete them,
 * since payments refer to them). The online method is created when the first online payment is confirmed.
 */
class PaymentMethodService
{
    use AuthorizesActions;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(?SchoolPaymentMethod $method = null): array
    {
        return [
            'name' => ['required', 'string', 'max:60', Rule::unique('school_payment_methods', 'name')->where('school_id', app(SchoolContext::class)->id())->ignore($method?->getKey())],
            'type' => [$method ? 'prohibited' : 'required', Rule::in(array_values(array_diff(PaymentMethodType::values(), [PaymentMethodType::Online->value])))],
            'requires_reference' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    /** Seeds the usual counter methods the first time a school uses finance (the online method does not count). */
    public function ensureDefaults(): void
    {
        if (SchoolPaymentMethod::query()->where('type', '!=', PaymentMethodType::Online->value)->exists()) {
            return;
        }

        DB::transaction(function (): void {
            foreach ([PaymentMethodType::Cash, PaymentMethodType::MobileMoney, PaymentMethodType::BankTransfer, PaymentMethodType::Cheque] as $i => $type) {
                (new SchoolPaymentMethod)->forceFill([
                    'name' => $type->label(), 'type' => $type, 'requires_reference' => $type->needsReference(), 'is_active' => true, 'sort_order' => $i,
                ])->save();
            }
        });
    }

    /**
     * @return Collection<int, SchoolPaymentMethod>
     */
    public function active(bool $includeOnline = false): Collection
    {
        $this->ensureDefaults();

        return SchoolPaymentMethod::query()->where('is_active', true)
            ->when(! $includeOnline, fn ($q) => $q->where('type', '!=', PaymentMethodType::Online->value))
            ->orderBy('sort_order')->orderBy('name')->get();
    }

    /**
     * @return array<int, array{value: string, label: string, type: string, requiresReference: bool}>
     */
    public function options(): array
    {
        return $this->active()->map(fn (SchoolPaymentMethod $m) => [
            'value' => (string) $m->getKey(), 'label' => $m->name, 'type' => $m->type->value, 'requiresReference' => $m->requires_reference,
        ])->values()->all();
    }

    public function onlineMethod(): SchoolPaymentMethod
    {
        return SchoolPaymentMethod::query()->where('type', PaymentMethodType::Online->value)->orderBy('id')->first()
            ?? tap((new SchoolPaymentMethod)->forceFill([
                'name' => 'Online payment', 'type' => PaymentMethodType::Online, 'requires_reference' => true, 'is_active' => true, 'sort_order' => 90,
            ]))->save();
    }

    /** An active method that may be used for a payment taken by staff (not the online method). */
    public function usable(int|string|null $id, string $field = 'school_payment_method_id'): SchoolPaymentMethod
    {
        $method = $id === null ? null : SchoolPaymentMethod::query()->whereKey($id)->first();

        if ($method === null || ! $method->is_active || $method->type === PaymentMethodType::Online) {
            throw ValidationException::withMessages([$field => 'Choose an active payment method.']);
        }

        return $method;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): SchoolPaymentMethod
    {
        $this->authorize($actor, Permission::FinanceManage);
        $method = (new SchoolPaymentMethod)->forceFill([
            'name' => $data['name'], 'type' => $data['type'], 'requires_reference' => (bool) $data['requires_reference'],
            'is_active' => (bool) $data['is_active'], 'sort_order' => (int) SchoolPaymentMethod::query()->max('sort_order') + 1,
        ]);
        $method->save();
        $this->audit->record('finance.payment_method.created', $method, ['name' => $method->name, 'type' => $method->type->value], null, $actor);

        return $method;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, SchoolPaymentMethod $method, array $data): SchoolPaymentMethod
    {
        $this->authorize($actor, Permission::FinanceManage);
        $method->forceFill(['name' => $data['name'], 'requires_reference' => (bool) $data['requires_reference'], 'is_active' => (bool) $data['is_active']]);
        $changed = array_keys($method->getDirty());
        $method->save();
        $this->audit->record('finance.payment_method.updated', $method, ['fields' => $changed], null, $actor);

        return $method;
    }
}
