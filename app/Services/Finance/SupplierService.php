<?php

namespace App\Services\Finance;

use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Models\Finance\Supplier;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\Rule;

/** Suppliers shared by expenses (payees) and inventory purchases. Managed with inventory.manage or finance.expenses.manage. */
class SupplierService
{
    public function __construct(private readonly SchoolContext $context, private readonly AuditLogger $audit) {}

    public static function canManage(User $user): bool
    {
        return $user->hasPermissionTo(Permission::InventoryManage->value) || $user->hasPermissionTo(Permission::FinanceExpensesManage->value);
    }

    public static function canView(User $user): bool
    {
        return self::canManage($user) || $user->hasPermissionTo(Permission::InventoryView->value) || $user->hasPermissionTo(Permission::FinanceExpensesView->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(?Supplier $supplier = null): array
    {
        return [
            'name' => ['required', 'string', 'max:150', Rule::unique('suppliers', 'name')->where('school_id', $this->context->id())->ignore($supplier?->getKey())],
            'contact_person' => ['nullable', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{7,20}$/'],
            'email' => ['nullable', 'email:rfc', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
            'status' => ['required', Rule::in(RecordStatus::values())],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function save(User $actor, array $data, ?Supplier $supplier = null): Supplier
    {
        if (! self::canManage($actor)) {
            throw new AuthorizationException('You do not have permission to manage suppliers.');
        }

        $supplier ??= new Supplier;
        $created = ! $supplier->exists;
        $supplier->forceFill([
            'name' => $data['name'], 'contact_person' => $data['contact_person'] ?? null, 'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null, 'address' => $data['address'] ?? null, 'notes' => $data['notes'] ?? null, 'status' => $data['status'],
        ]);
        $changed = array_keys($supplier->getDirty());
        $supplier->save();
        $this->audit->record($created ? 'finance.supplier.created' : 'finance.supplier.updated', $supplier, $created ? ['name' => $supplier->name] : ['fields' => $changed], null, $actor);

        return $supplier;
    }
}
