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

`SchoolStorageUsage::quotaBytes()`:

| Subscription | Quota |
|---|---|
| none | no limit |
| plan (or negotiated `storage_quota_override_mb`) has no storage set | no limit (storage add-ons do not create one) |
| grants access (trial, active, grace) | plan storage + active storage add-ons (`EntitlementService`) |
| does not grant access (suspended, expired, cancelled) | plan storage only; add-ons ended with their period |

Plans on the dev database have no storage set, so no school is limited until the platform sets plan storage.

**Enforcement**: the file is written, then — with the school row locked — usage plus the new file (minus a replaced
file) is compared with the quota inside a transaction, and the file is recorded or removed from the disk again and
the upload refused ("The school's storage is full…"). Uploads of one school are therefore checked one after another
and two uploads cannot pass the quota together. A school over its quota (for example after its subscription lapsed)
keeps every file and can still open and download them; only new uploads are refused.

## Pages

- **Administration → Storage** (`storage.view`; Proprietor, Headteacher, School Administrator): used, quota,
  percentage, state (ok, warning at `subscriptions.storage.warning_percent` = 90 %, full, unlimited), usage by
  category, the last ten uploads (category, size, who, when — **no file names, paths or links**), storage add-ons to
  buy and storage add-on requests.
- **Platform → Storage** (`platform.subscriptions.view`): every school's usage against its quota, with totals, and no
  file names or paths.
- **Platform → Schools → (school) → Usage**: the school's storage and SMS figures for users allowed to see them.

## Storage add-ons

Add-ons of type `storage` with `unit_quantity` in MB, priced monthly or termly by the platform (none exist on the dev
database). They are bought like other add-ons (see [addons.md](addons.md)), count only once paid and only while the
subscription grants access, and are recurring with the subscription.
