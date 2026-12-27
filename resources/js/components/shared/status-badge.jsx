import { Badge } from '@/components/ui/badge';
import { titleCase } from '@/utils/format';

const variants = {
    active: 'success',
    resolved: 'success',
    verified: 'success',
    paid: 'success',
    applied: 'success',
    completed: 'success',
    trial: 'default',
    pending_payment: 'warning',
    past_due: 'warning',
    grace_period: 'danger',
    scheduled: 'default',
    expired: 'muted',
    cancelled: 'muted',
    removed: 'muted',
    not_applicable: 'muted',
    onboarding: 'warning',
    invited: 'warning',
    in_progress: 'warning',
    waiting_on_school: 'warning',
    pending: 'warning',
    high: 'warning',
    suspended: 'danger',
    failed: 'danger',
    urgent: 'danger',
    deactivated: 'muted',
    revoked: 'muted',
    closed: 'muted',
    inactive: 'muted',
    low: 'muted',
    open: 'default',
    normal: 'default',
    // Payments and billing (Phase 7)
    successful: 'success',
    processed: 'success',
    issued: 'default',
    processing: 'warning',
    initializing: 'warning',
    unknown: 'warning',
    overdue: 'danger',
    reversed: 'danger',
    rejected: 'danger',
    unmatched: 'warning',
    received: 'default',
    ignored: 'muted',
    refunded: 'muted',
    partially_refunded: 'warning',
    review: 'danger',
    // Onboarding and configuration (Phase 8)
    not_started: 'muted',
    abandoned: 'danger',
    not_configured: 'muted',
    configured: 'success',
    default: 'default',
    planned: 'default',
    // Core school administration (Phase 9)
    applicant: 'warning',
    transferred: 'muted',
    withdrawn: 'muted',
    graduated: 'success',
    ended: 'muted',
    on_leave: 'warning',
    resigned: 'muted',
    terminated: 'muted',
    retired: 'muted',
    previewed: 'warning',
    valid: 'success',
    invalid: 'danger',
    duplicate: 'warning',
    imported: 'success',
    skipped: 'muted',
    // Academic management (Phase 10)
    draft: 'muted',
    published: 'success',
    submitted: 'success',
    promoted: 'success',
    repeated: 'warning',
    excluded: 'muted',
    present: 'success',
    absent: 'danger',
    late: 'warning',
    excused: 'default',
    sick: 'warning',
    scored: 'success',
    exempt: 'muted',
    eligible: 'success',
    ineligible: 'danger',
    exceptional: 'warning',
    holiday: 'warning',
    school_event: 'default',
    academic_date: 'default',
    examination: 'default',
    meeting: 'default',
    // Financial management and inventory (Phase 11)
    partially_paid: 'warning',
    confirmed: 'success',
    awaiting_provider: 'warning',
    approved: 'success',
    void: 'muted',
    voided: 'muted',
    in_stock: 'success',
    low_stock: 'warning',
    out_of_stock: 'danger',
    // Portals and communication (Phase 12)
    queued: 'warning',
    sent: 'success',
    archived: 'muted',
    // SMS, storage and add-ons (Phase 13). "submitted" (accepted by the provider) keeps its earlier colour; delivery
    // is shown separately from the provider's report.
    sending: 'warning',
    delivered: 'success',
    undelivered: 'danger',
    ok: 'success',
    warning: 'warning',
    full: 'danger',
    // Phase 13.1: storage has no "unlimited" state any more; unconfigured storage uses not_configured (above).
};

/** The badge colour of a status value, also when the server sent it in words ("Past due"). */
export function statusVariant(value) {
    return (
        variants[
            String(value)
                .trim()
                .toLowerCase()
                .replace(/[\s-]+/g, '_')
        ] ?? 'default'
    );
}

/** Coloured pill for any lifecycle or priority value. */
export function StatusBadge({ value }) {
    return (
        <Badge variant={variants[value] ?? 'default'} dot>
            {titleCase(value)}
        </Badge>
    );
}
