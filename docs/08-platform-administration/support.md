# Support management foundation

Tables `support_tickets` and `support_ticket_messages`. Tickets have a reference (`TKT-000123`), optional school, subject, category, priority, status (`open`, `in_progress`, `waiting_on_school`, `resolved`, `closed`; a closed ticket can only be reopened), creator and assignee (global users) and timestamps. Messages can be marked as internal notes.

Platform administrators with `platform.support.view` see the list and detail pages; `platform.support.manage` creates tickets, replies, assigns (only to active administrators who hold `platform.support.manage`), and changes status and priority. A school is chosen by its public id, never an internal id. Every action is audited and new tickets notify administrators.

School isolation: tickets are platform-owned; the only school-facing access path is `SupportTicket::forSchool($school)`, which returns that school's tickets and nothing else. There is no school-side ticket UI yet and no school route reaches ticket data. A customer support portal and external messaging are out of scope.
