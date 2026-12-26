<?php

namespace App\Services\Finance;

use App\Enums\Finance\ExpenseStatus;
use App\Enums\Inventory\PurchaseStatus;
use App\Enums\Permission;
use App\Enums\SchoolFileCategory;
use App\Enums\Storage\StorageCategory;
use App\Models\Finance\Expense;
use App\Models\Finance\FinanceAttachment;
use App\Models\Inventory\InventoryPurchase;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Tenancy\SchoolStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Receipts, invoices and other evidence for expenses and purchases. Files live on the private school disk under the
 * school's own folder with random names; downloads go through an authorised route and the path is never sent out.
 * Documents stay attached once added (evidence is not removed); the audit log records name, size and checksum only.
 */
class FinanceAttachmentService
{
    use AuthorizesActions;

    public function __construct(private readonly SchoolStorage $storage, private readonly AuditLogger $audit, private readonly SchoolStorageUsage $usage) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:150'],
            'file' => ['required', File::types(['pdf', 'jpg', 'jpeg', 'png', 'webp'])->max((int) config('people.documents.max_kb'))],
        ];
    }

    public function upload(User $actor, Expense|InventoryPurchase $owner, string $title, UploadedFile $file): FinanceAttachment
    {
        $this->authorize($actor, $owner instanceof Expense ? Permission::FinanceExpensesManage : Permission::InventoryPurchasesManage);

        if (($owner instanceof Expense && $owner->status === ExpenseStatus::Rejected) || ($owner instanceof InventoryPurchase && $owner->status === PurchaseStatus::Cancelled)) {
            throw ValidationException::withMessages(['file' => 'Documents cannot be added to a rejected or cancelled record.']);
        }

        $directory = $this->storage->directory(SchoolFileCategory::Documents).'/finance/'.$owner->public_id;
        $name = Str::ulid()->toBase32().'.'.strtolower($file->guessExtension() ?: $file->getClientOriginalExtension());
        // Phase 13: counted against the school's storage quota (refused when it does not fit).
        $path = $this->usage->store(StorageCategory::Finance, $directory, $file, $name, $actor, owner: $owner);

        $attachment = (new FinanceAttachment)->forceFill([
            'expense_id' => $owner instanceof Expense ? $owner->getKey() : null,
            'inventory_purchase_id' => $owner instanceof InventoryPurchase ? $owner->getKey() : null,
            'title' => $title,
            'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'mime_type' => (string) $file->getMimeType(),
            'size' => (int) $file->getSize(),
            'sha256' => hash_file('sha256', $file->getRealPath()),
            'uploaded_by' => $actor->getKey(),
        ]);
        $attachment->save();
        $this->audit->record('finance.attachment.added', $owner, ['title' => $title, 'size' => $attachment->size, 'sha256' => $attachment->sha256], null, $actor);

        return $attachment;
    }

    public function canDownload(User $user, FinanceAttachment $attachment): bool
    {
        return $attachment->expense_id !== null
            ? $user->hasPermissionTo(Permission::FinanceExpensesView->value)
            : $user->hasPermissionTo(Permission::InventoryView->value);
    }

    public function download(FinanceAttachment $attachment): StreamedResponse
    {
        $path = $this->storage->assertOwned($attachment->path);
        $extension = pathinfo($attachment->path, PATHINFO_EXTENSION);

        return $this->storage->disk()->download($path, Str::slug($attachment->title).'.'.$extension, [
            'Content-Type' => $attachment->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
