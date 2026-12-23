# Configuration

## Environment values (`config/people.php`)

| Variable | Default | Meaning |
|---|---|---|
| `STAFF_IDENTITY_SUFFIX` | `school` | Suffix of the default identity namespace (`<school address>.<suffix>`, for example `bright-future.school`). Schools can set their own namespace instead |
| `PEOPLE_DOCUMENT_MAX_KB` | `5120` | Largest document upload |
| `PEOPLE_PHOTO_MAX_KB` | `2048` | Largest profile photo |
| `STUDENT_IMPORT_MAX_ROWS` | `1000` | Most rows in one import file |
| `STUDENT_IMPORT_MAX_KB` | `5120` | Largest import file |

Fixed in the config file: identity attempts per name (50), document file types (pdf, jpg, jpeg, png, webp, doc,
docx), and rows per page (25).

Documents, photos and imports use the existing private disk (`tenancy.storage.disk`). The production disk must not
be publicly readable.

## School settings (Settings → People)

Stored in `school_settings`, category `people`; changing them needs `school.settings.manage` and is audited.

| Setting | Default |
|---|---|
| Admission number prefix, include year, digits, separator | `ADM`, yes, 4, `/` |
| Allow manual admission numbers | No |
| Staff number prefix, digits | `STF`, 4 |
| Identity namespace | Empty (use the default namespace) |
| Extra relationship types | None |

Changing a number format affects new numbers only. Changing the identity namespace affects new identities only;
existing identities keep their namespace until they are regenerated.

## Deployment

1. `php artisan migrate` (three new migrations, additive only).
2. `php artisan access:sync` to add the new permissions and grant the new role defaults to existing schools.
3. `npm run build`.
