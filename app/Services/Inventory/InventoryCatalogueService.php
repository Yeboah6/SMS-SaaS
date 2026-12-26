<?php

namespace App\Services\Inventory;

use App\Enums\Inventory\StockMovementType;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Enums\SchoolFileCategory;
use App\Enums\Storage\StorageCategory;
use App\Models\Finance\Supplier;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Finance\FeeSetupService;
use App\Services\People\AuthorizesActions;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Tenancy\SchoolContext;
use App\Services\Tenancy\SchoolStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;

/**
 * Inventory categories and items. Item codes (SKU) are unique within a school. Quantities are never edited here: an
 * item starts with no stock (or with an opening quantity recorded as a stock movement by someone allowed to adjust
 * stock) and changes only through purchases, sales and adjustments.
 */
class InventoryCatalogueService
{
    use AuthorizesActions;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly SchoolStorage $storage,
        private readonly StockLedger $ledger,
        private readonly AuditLogger $audit,
        private readonly SchoolStorageUsage $usage,
    ) {}

    public const DEFAULT_CATEGORIES = ['Exercise books', 'Notebooks', 'Textbooks', 'Stationery', 'Other'];

    /** Gives a school with no categories yet the usual ones (it can rename or deactivate them). */
    public function ensureDefaultCategories(): void
    {
        if (InventoryCategory::query()->exists()) {
            return;
        }

        DB::transaction(function (): void {
            foreach (self::DEFAULT_CATEGORIES as $name) {
                (new InventoryCategory)->forceFill(['name' => $name, 'status' => RecordStatus::Active])->save();
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function categoryRules(?InventoryCategory $category = null): array
    {
        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('inventory_categories', 'name')->where('school_id', $this->context->id())->ignore($category?->getKey())],
            'description' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(RecordStatus::values())],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveCategory(User $actor, array $data, ?InventoryCategory $category = null): InventoryCategory
    {
        $this->authorize($actor, Permission::InventoryManage);
        $category ??= new InventoryCategory;
        $created = ! $category->exists;
        $category->forceFill(['name' => $data['name'], 'description' => $data['description'] ?? null, 'status' => $data['status']]);
        $changed = array_keys($category->getDirty());
        $category->save();
        $this->audit->record($created ? 'inventory.category.created' : 'inventory.category.updated', $category, $created ? ['name' => $category->name] : ['fields' => $changed], null, $actor);

        return $category;
    }

    /**
     * @return array<string, mixed>
     */
    public function itemRules(?InventoryItem $item = null): array
    {
        return [
            'inventory_category_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:150'],
            'sku' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9._-]+$/'],
            'description' => ['nullable', 'string', 'max:500'],
            'unit' => ['required', 'string', 'max:30'],
            'purchase_price' => ['required', 'string', FeeSetupService::AMOUNT],
            'selling_price' => ['required', 'string', FeeSetupService::AMOUNT],
            'minimum_stock' => ['required', 'integer', 'min:0', 'max:1000000'],
            'reorder_level' => ['required', 'integer', 'min:0', 'max:1000000'],
            'supplier_id' => ['nullable', 'string'],
            'status' => ['required', Rule::in(RecordStatus::values())],
            'image' => ['nullable', File::image()->types(['jpg', 'jpeg', 'png', 'webp'])->max(2048)],
            'opening_quantity' => [$item ? 'prohibited' : 'nullable', 'integer', 'min:0', 'max:1000000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveItem(User $actor, array $data, ?InventoryItem $item = null): InventoryItem
    {
        $this->authorize($actor, Permission::InventoryManage);
        $category = InventoryCategory::query()->whereKey($data['inventory_category_id'])->first()
            ?? throw ValidationException::withMessages(['inventory_category_id' => 'Choose a category.']);
        $supplier = ! empty($data['supplier_id']) ? Supplier::query()->where('public_id', $data['supplier_id'])->first() : null;
        $sku = strtoupper(trim($data['sku']));

        if (! empty($data['supplier_id']) && $supplier === null) {
            throw ValidationException::withMessages(['supplier_id' => 'Choose a supplier of this school.']);
        }

        if (InventoryItem::query()->where('sku', $sku)->when($item, fn ($q) => $q->whereKeyNot($item->getKey()))->exists()) {
            throw ValidationException::withMessages(['sku' => 'Another item already uses this code.']);
        }

        $opening = (int) ($data['opening_quantity'] ?? 0);

        if ($opening > 0) {
            $this->authorize($actor, Permission::InventoryStockAdjust, 'Only someone who may adjust stock can record an opening quantity.');
        }

        return DB::transaction(function () use ($actor, $data, $item, $category, $supplier, $sku, $opening): InventoryItem {
            $item ??= new InventoryItem;
            $created = ! $item->exists;
            $item->forceFill([
                'inventory_category_id' => $category->getKey(),
                'name' => $data['name'],
                'sku' => $sku,
                'description' => $data['description'] ?? null,
                'unit' => $data['unit'],
                'purchase_price' => $data['purchase_price'],
                'selling_price' => $data['selling_price'],
                'minimum_stock' => (int) $data['minimum_stock'],
                'reorder_level' => (int) $data['reorder_level'],
                'supplier_id' => $supplier?->getKey(),
                'status' => $data['status'],
            ] + ($created ? ['created_by' => $actor->getKey(), 'quantity_on_hand' => 0, 'average_cost' => '0'] : []));
            $changed = array_keys($item->getDirty());
            $item->save();

            if (($data['image'] ?? null) instanceof UploadedFile) {
                $this->storeImage($item, $data['image']);
            }

            if ($opening > 0) {
                $locked = $this->ledger->lock([$item->getKey()])[$item->getKey()];
                $this->ledger->move($locked, StockMovementType::Correction, $opening, (string) $item->purchase_price, $actor, [], 'Opening stock');
            }

            $this->audit->record($created ? 'inventory.item.created' : 'inventory.item.updated', $item, $created ? ['sku' => $item->sku, 'opening_quantity' => $opening] : ['sku' => $item->sku, 'fields' => $changed], null, $actor);

            return $item;
        });
    }

    private function storeImage(InventoryItem $item, UploadedFile $file): void
    {
        $directory = $this->storage->directory(SchoolFileCategory::Documents).'/inventory';
        // Phase 13: counted against the school's storage quota; the replaced image is released.
        $old = $item->image_path;
        $path = $this->usage->store(StorageCategory::Inventory, $directory, $file, Str::ulid()->toBase32().'.'.strtolower($file->guessExtension() ?: 'jpg'), replaces: $old, owner: $item, field: 'image');

        $item->forceFill(['image_path' => $path])->save();

        if ($old !== null) {
            $this->usage->delete($old);
        }
    }
}
