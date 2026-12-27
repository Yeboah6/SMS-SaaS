# Storage usage and quotas

## Tracking

Every service that stores a school file now calls `SchoolStorageUsage::store()` instead of writing to the disk itself,
and `delete()` to remove one:

| Service | Category |
|---|---|
| `SchoolDocumentService` (student and staff documents) | `student_documents`, `staff_documents` |
| `ProfilePhotoService` (student and staff photos) | `photos` |
| `SchoolConfigurationService` (school logo) | `branding` |
| `FinanceAttachmentService` (receipts and expense attachments) | `finance` |
| `InventoryCatalogueService` (item images) | `inventory` |
| `StudentNoteService` (note attachments) | `notes` |
| `StudentImportService` (uploaded import files) | `imports` |

Paths, disks, file names and the private storage of each file are unchanged (`SchoolStorage`, `schools/{id}/…`).
`stored_files` holds one row per physical file: school, disk, path and its SHA-256 (unique per disk, so a file is
recorded once), category, size, owner (morph), uploader, and `deleted_at`/`deleted_by` when the file itself is
removed. A school's usage is the sum of its open rows.

- **Replacement** (photo, logo, item image): the new file is checked with the old one's size freed, recorded, and the
  old file deleted and its row closed.
- **Deletion**: usage goes down only when the file is deleted from the disk. Documents are soft-deleted (Phase 9) and
  keep their file, so their storage stays in use; hiding or archiving a record changes nothing.
- **Existing files**: `php artisan storage:scan [--school=ID]` records files already on the disks under each school's
  folder, once each (the category is worked out from the path). It never moves, renames or deletes a file. It is not
  scheduled; run it once after deploying Phase 13 (and whenever files were copied in by hand).

## Quota

**There is no unlimited storage** (confirmed commercial policy, Phase 13.1). `SchoolStorageUsage::quotaBytes()`:

| Subscription | Quota |
|---|---|
| none | **not configured**: uploads refused ("This school has no subscription yet, so no storage allowance is configured…") |
| plan has no storage set and no negotiated `storage_quota_override_mb` | **not configured**: uploads refused ("The storage allowance of this school's plan has not been configured yet…"); storage add-ons do not change this |
| grants access (trial, active, grace) | plan storage (or negotiated storage) + active storage add-ons (`EntitlementService`); a trial uses the plan it was started on |
| does not grant access (suspended, expired, cancelled) | plan storage only; add-ons ended with their period |

"Not configured" is a state of its own, never a fallback: there is no hidden default and no hard-coded quota. Plans are
seeded without storage (no quantities were invented), so **no school can upload files until the platform sets the
storage of its plan** (Platform → Plans and pricing → the plan → Storage (MB)), or a negotiated storage for the
school's subscription. A plan that schools use cannot have its storage lowered or removed again (Phase 6 rule), so a
school cannot silently fall back to "not configured". `SchoolSubscription::baseStorageMb()` is the one place that
reads plan or negotiated storage; `SchoolEntitlements::storageQuotaMb()` is null (not configured) whenever it is null.

**Enforcement**: before the file is written, and again with the school row locked inside a transaction after it is
written, usage plus the new file (minus a replaced file) is compared with the quota; the file is recorded, or removed
from the disk again and the upload refused ("The school's storage is full…", or the not-configured explanation, on
the form's file field). Uploads of one school are therefore checked one after another and two uploads cannot pass the
quota together. A school over its quota, or whose storage is not configured, keeps every file and can still open and
download them; only new uploads (replacements included) are refused. Usage is still counted (soft-deleted documents
included, as before).

## Pages

- **Administration → Storage** (`storage.view`; Proprietor, Headteacher, School Administrator): used, quota,
  percentage, state (ok, warning at `subscriptions.storage.warning_percent` = 90 %, full, not configured with the
  explanation), usage by
  category, the last ten uploads (category, size, who, when — **no file names, paths or links**), storage add-ons to
  buy and storage add-on requests.
- **Platform → Storage** (`platform.subscriptions.view`): every school's usage against its quota ("Not configured ·
  uploads refused" where there is none), with totals, and no file names or paths.
- **Platform → Plans and pricing**: each plan card shows its storage or "Storage not configured"; the plan form says
  that an empty storage field means not configured (uploads refused), never unlimited.
- **Platform → Schools → (school) → Usage**: the school's storage and SMS figures for users allowed to see them.

## Storage add-ons

Add-ons of type `storage` with `unit_quantity` in MB, priced monthly or termly by the platform (none exist on the dev
database). They are bought like other add-ons (see [addons.md](addons.md)), count only once paid and only while the
subscription grants access, and are recurring with the subscription. They **add to a configured storage allowance**:
while the plan's storage is not configured they are not offered and a request is refused ("Storage can be added once
the storage allowance of the plan has been configured."), and an add-on bought earlier does not turn an unconfigured
plan into a quota.
