# Activity logs

Reads `platform_audit_logs`; no schema change was needed. Recorded events include `platform.login` (platform sign-ins only), `platform.school.created|updated|activated|suspended|reactivated|details_viewed`, `platform.user.created|access_granted|suspended|reactivated`, `platform.role.assigned|removed`, `platform.support.*`, `platform.settings.updated|logo_changed|logo_removed`, `platform.super_admin.provisioned`.

The page (`platform.activity.view`) shows when, action, actor, target (school or record) and context, with search (action, person, school), category and date filters, and 25 per page. Metadata keys containing `password`, `token`, `secret`, `hash` or `authorization` are removed both when writing and again when displaying. Records are never changed or deleted by the interface.

School-level audit entries (`school_audit_logs`, including invitations) stay private to each school and are not shown here.
