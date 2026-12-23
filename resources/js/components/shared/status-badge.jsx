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
};

/** Coloured pill for any lifecycle or priority value. */
export function StatusBadge({ value }) {
    return (
        <Badge variant={variants[value] ?? 'default'} dot>
            {titleCase(value)}
        </Badge>
    );
}
