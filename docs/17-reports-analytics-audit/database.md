# Database

One additive migration. No table was created, no column removed or changed, no data rewritten.

`2027_01_03_000001_add_user_agent_to_audit_logs`

| Table | Change | Why |
|---|---|---|
| `school_audit_logs` | `user_agent` varchar(255) nullable | The browser of each action (shown as "Firefox on Windows") |
| `platform_audit_logs` | `user_agent` varchar(255) nullable | Same, for platform actions |
| `school_audit_logs` | index `(school_id, user_id, created_at)` | Filtering the school log by person, staff activity report |

Existing entries keep an empty `user_agent`. `down()` drops the index and the two columns.

Rollback and re-migration were run on a test database (`migrate:rollback --step=1` then `migrate`) with a sample
audit entry in place: the entry kept its action, details and address throughout; its browser value went with the
column on rollback (expected) and the column came back empty on re-migration. The sample entry was then removed.

On the development database the migration was applied with `migrate` (no rollback), after which only the expected rows changed (the migration entry, ten permissions and their role grants
from `access:sync`).
