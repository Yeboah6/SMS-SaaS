/** Shows the subscription capacity as counted on the server. Enrolment is always re-checked there. */
export function CapacityNote({ capacity }) {
    if (capacity.permitted === null) {
        return (
            <p className="rounded-xl bg-warning-soft p-3 text-xs text-foreground">
                The school has no active subscription, so students cannot be enrolled. Choose or renew a plan in Subscription.
            </p>
        );
    }

    const full = (capacity.remaining ?? 0) <= 0;

    return (
        <p
            className={`rounded-xl border p-3 text-xs ${full ? 'border-transparent bg-danger-soft text-destructive' : 'text-muted-foreground'}`}
        >
            <strong>{(capacity.active ?? 0).toLocaleString('en-GB')}</strong> of{' '}
            <strong>{capacity.permitted.toLocaleString('en-GB')}</strong> permitted active students
            {full
                ? '. The school is at capacity: purchase additional capacity or upgrade the plan to enrol more students.'
                : ` · ${(capacity.remaining ?? 0).toLocaleString('en-GB')} places left.`}
        </p>
    );
}
