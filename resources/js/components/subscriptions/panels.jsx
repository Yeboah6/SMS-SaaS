import { EmptyState } from '@/components/shared/empty-state';
import { StatusBadge } from '@/components/shared/status-badge';
import { Badge } from '@/components/ui/badge';
import { formatDate, formatMoney, titleCase } from '@/utils/format';

export function Row({ label, children }) {
    return (
        <div className="flex justify-between gap-4 border-b py-3 text-xs last:border-0">
            <span className="text-muted-foreground">{label}</span>
            <span className="text-right font-medium">{children}</span>
        </div>
    );
}

export function Panel({ title, actions, children }) {
    return (
        <section className="panel">
            <div className="flex items-center justify-between gap-3">
                <h2 className="panel-title">{title}</h2>
                {actions}
            </div>
            <div className="mt-3">{children}</div>
        </section>
    );
}

/** "GHS 1,200.00" or a clear "not set" label. Never shows an invented amount. */
export function planPrice(plan, frequency) {
    const price = plan.prices[frequency];

    return price ? formatMoney(price.amount, price.currency) : 'Price not set';
}

export function capacityLabel(value) {
    return value === null ? 'Agreed per contract' : `${value.toLocaleString('en-GB')} students`;
}

export function SubscriptionOverview({ subscription, entitlements }) {
    return (
        <Panel title="Subscription" actions={<StatusBadge value={subscription.status} />}>
            <Row label="Plan">{subscription.plan.name}</Row>
            <Row label="Reference">{subscription.reference}</Row>
            <Row label="Billing frequency">{subscription.billingFrequency ? titleCase(subscription.billingFrequency) : '—'}</Row>
            <Row label="Price">
                {subscription.price ? formatMoney(subscription.price.amount, subscription.price.currency) : 'Not billed yet'}
            </Row>
            {subscription.status === 'trial' && (
                <Row label="Trial">
                    {formatDate(subscription.trialStartedAt)} – {formatDate(subscription.trialEndsAt)}
                </Row>
            )}
            {subscription.currentPeriodEnd && (
                <Row label="Current period">
                    {formatDate(subscription.currentPeriodStart)} – {formatDate(subscription.currentPeriodEnd)}
                </Row>
            )}
            {subscription.nextRenewalAt && <Row label="Next renewal">{formatDate(subscription.nextRenewalAt)}</Row>}
            {subscription.cancelAtPeriodEnd && (
                <Row label="Cancellation">
                    Ends {formatDate(subscription.currentPeriodEnd)} (requested {formatDate(subscription.cancellationRequestedAt)})
                </Row>
            )}
            {subscription.graceEndsAt && <Row label="Grace period ends">{formatDate(subscription.graceEndsAt, true)}</Row>}
            {subscription.pastDueAt && <Row label="Past due since">{formatDate(subscription.pastDueAt, true)}</Row>}
            {subscription.suspendedAt && (
                <Row label="Suspended">{`${formatDate(subscription.suspendedAt)} · ${subscription.suspensionReason ?? ''}`}</Row>
            )}
            {subscription.expiredAt && <Row label="Expired">{formatDate(subscription.expiredAt)}</Row>}
            {subscription.cancelledAt && <Row label="Cancelled">{formatDate(subscription.cancelledAt)}</Row>}
            <Row label="Access">{entitlements.grantsAccess ? 'Full access' : 'No paid access'}</Row>
        </Panel>
    );
}

export function EntitlementsPanel({ entitlements }) {
    return (
        <Panel title="Entitlements">
            {entitlements.features.length === 0 ? (
                <EmptyState
                    title="No entitlements"
                    description="Features become available once the school has an active subscription or trial."
                />
            ) : (
                <>
                    <Row label="Student capacity">{capacityLabel(entitlements.studentCapacity)}</Row>
                    <Row label="SMS allowance per term">
                        {entitlements.smsAllowancePerTerm === null ? 'Not set' : entitlements.smsAllowancePerTerm.toLocaleString('en-GB')}
                    </Row>
                    <Row label="Storage">
                        {entitlements.storageQuotaMb === null
                            ? 'Not configured (uploads refused)'
                            : `${entitlements.storageQuotaMb.toLocaleString('en-GB')} MB`}
                    </Row>
                    <ul className="mt-3 flex flex-wrap gap-1.5">
                        {entitlements.features.map((feature) => (
                            <li key={feature.key}>
                                <Badge variant="muted">{feature.label}</Badge>
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </Panel>
    );
}

export function CapacityPanel({ capacity }) {
    return (
        <Panel title="Student capacity">
            <Row label="Plan capacity">{capacityLabel(capacity.base)}</Row>
            <Row label="Additional places">{capacity.additional.toLocaleString('en-GB')}</Row>
            <Row label="Permitted">{capacityLabel(capacity.permitted)}</Row>
            <Row label="Active students">
                {capacity.countAvailable ? (capacity.active ?? 0).toLocaleString('en-GB') : 'Not available yet'}
            </Row>
            {capacity.percent !== null && (
                <div className="mt-3">
                    <div
                        className="h-2 overflow-hidden rounded-full bg-muted"
                        role="progressbar"
                        aria-valuenow={capacity.percent}
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-label="Capacity used"
                    >
                        <div
                            className={`h-full ${capacity.percent >= 90 ? 'bg-destructive' : 'bg-primary'}`}
                            style={{ width: `${Math.min(100, capacity.percent)}%` }}
                        />
                    </div>
                    <p className="mt-1 text-[10px] text-muted-foreground">{capacity.percent}% used</p>
                </div>
            )}
            {!capacity.countAvailable && (
                <p className="mt-3 text-[11px] text-muted-foreground">
                    Active enrolment counts appear once student enrolment exists. Capacity is enforced from then on.
                </p>
            )}
        </Panel>
    );
}

export function SmsPanel({ sms }) {
    return (
        <Panel title="SMS credits">
            <Row label="Included (termly allowance)">{sms.included.toLocaleString('en-GB')}</Row>
            <Row label="Purchased top-ups">{sms.purchased.toLocaleString('en-GB')}</Row>
            <Row label="Used">{sms.consumed.toLocaleString('en-GB')}</Row>
            {sms.other !== 0 && <Row label="Adjustments">{sms.other.toLocaleString('en-GB')}</Row>}
            <Row label="Balance">{sms.balance.toLocaleString('en-GB')}</Row>
            <p className="mt-3 text-[11px] text-muted-foreground">
                Included allowance credits are used before purchased ones. The SMS page shows the full wallet history.
            </p>
        </Panel>
    );
}

export function BillingActionsPanel({ actions }) {
    return (
        <Panel title="Payment requests">
            {actions.length === 0 ? (
                <EmptyState
                    title="No payment requests"
                    description="Amounts due for subscriptions, renewals, upgrades and add-ons appear here."
                />
            ) : (
                <div className="table-wrap">
                    <table className="data-table">
                        <thead>
                            <tr>
                                <th>Reference</th>
                                <th>For</th>
                                <th>Amount</th>
                                <th>Due</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            {actions.map((action) => (
                                <tr key={action.publicId}>
                                    <td className="font-mono text-[11px]">{action.reference}</td>
                                    <td>
                                        <p>{action.description}</p>
                                        {action.lastFailureReason && (
                                            <p className="mt-1 text-[10px] text-destructive">
                                                Last attempt failed: {action.lastFailureReason}
                                            </p>
                                        )}
                                        {action.cancellationReason && (
                                            <p className="mt-1 text-[10px] text-muted-foreground">{action.cancellationReason}</p>
                                        )}
                                    </td>
                                    <td>{formatMoney(action.amount, action.currency)}</td>
                                    <td className="text-muted-foreground">
                                        {action.paidAt ? `Paid ${formatDate(action.paidAt)}` : formatDate(action.dueAt)}
                                    </td>
                                    <td>
                                        <StatusBadge value={action.status} />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </Panel>
    );
}

export function ChangesPanel({ changes, renderAction }) {
    if (changes.length === 0) {
        return null;
    }

    return (
        <Panel title="Plan changes">
            <ul className="divide-y">
                {changes.map((change) => (
                    <li key={change.publicId} className="flex items-start justify-between gap-3 py-3 text-xs">
                        <div>
                            <p className="font-medium">
                                {titleCase(change.type)}: {change.from} → {change.to}
                            </p>
                            <p className="mt-1 text-[10px] text-muted-foreground">
                                {change.effectiveAt
                                    ? `Effective ${formatDate(change.effectiveAt)}`
                                    : `Requested ${formatDate(change.createdAt)}`}
                                {change.amount ? ` · ${formatMoney(change.amount, change.currency)} due` : ''}
                            </p>
                            {change.blockedReason && <p className="mt-1 text-[10px] text-destructive">{change.blockedReason}</p>}
                        </div>
                        <div className="flex shrink-0 items-center gap-2">
                            <StatusBadge value={change.status} />
                            {change.open && renderAction?.(change)}
                        </div>
                    </li>
                ))}
            </ul>
        </Panel>
    );
}

export function AddonsPanel({ addons, renderAction, actions }) {
    return (
        <Panel title="Add-ons" actions={actions}>
            {addons.length === 0 ? (
                <EmptyState
                    title="No add-ons"
                    description="Extra student places, SMS top-ups, storage and services appear here once requested."
                />
            ) : (
                <ul className="divide-y">
                    {addons.map((addon) => (
                        <li key={addon.publicId} className="flex items-start justify-between gap-3 py-3 text-xs">
                            <div>
                                <p className="font-medium">
                                    {addon.name} × {addon.quantity}
                                </p>
                                <p className="mt-1 text-[10px] text-muted-foreground">
                                    {formatMoney(addon.amount, addon.currency)} ·{' '}
                                    {addon.recurring ? 'Renews with the subscription' : 'One-time'}
                                    {addon.activatedAt ? ` · Active since ${formatDate(addon.activatedAt)}` : ''}
                                    {addon.service ? ` · Delivery: ${titleCase(addon.fulfilmentStatus)}` : ''}
                                </p>
                                {addon.fulfilmentNotes && <p className="mt-1 text-[10px] text-muted-foreground">{addon.fulfilmentNotes}</p>}
                            </div>
                            <div className="flex shrink-0 items-center gap-2">
                                <StatusBadge value={addon.status} />
                                {renderAction?.(addon)}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}

export function PeriodsPanel({ periods }) {
    return (
        <Panel title="Billing periods">
            {periods.length === 0 ? (
                <EmptyState title="No periods yet" description="Each trial and paid period is recorded here." />
            ) : (
                <ul className="divide-y">
                    {periods.map((period) => (
                        <li key={`${period.kind}-${period.startsAt}`} className="flex items-center justify-between gap-3 py-3 text-xs">
                            <div>
                                <p className="font-medium">
                                    {titleCase(period.kind)} · {period.plan}
                                </p>
                                <p className="mt-1 text-[10px] text-muted-foreground">
                                    {formatDate(period.startsAt)} – {formatDate(period.endsAt)}
                                    {period.billingFrequency ? ` · ${titleCase(period.billingFrequency)}` : ''}
                                </p>
                            </div>
                            <span>{period.amount ? formatMoney(period.amount, period.currency) : 'Free'}</span>
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}

export function EventsPanel({ events, title = 'Subscription history' }) {
    return (
        <Panel title={title}>
            {events.length === 0 ? (
                <EmptyState title="No history yet" description="Every subscription change is recorded here." />
            ) : (
                <ul className="divide-y">
                    {events.map((event) => (
                        <li key={event.id} className="py-3 text-xs">
                            <div className="flex items-center justify-between gap-3">
                                <p className="font-medium">{event.label}</p>
                                <span className="shrink-0 text-[10px] text-muted-foreground">{formatDate(event.at, true)}</span>
                            </div>
                            <p className="mt-1 text-[10px] text-muted-foreground">
                                {event.actor ?? 'System'}
                                {event.fromStatus && event.toStatus
                                    ? ` · ${titleCase(event.fromStatus)} → ${titleCase(event.toStatus)}`
                                    : ''}
                                {Object.entries(event.data)
                                    .slice(0, 4)
                                    .map(([key, value]) => ` · ${titleCase(key)}: ${value}`)
                                    .join('')}
                            </p>
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}

export function PlanCard({ plan, current = false, children }) {
    return (
        <div className={`panel flex flex-col ${current ? 'ring-2 ring-primary' : ''}`}>
            <div className="flex items-center justify-between gap-2">
                <h3 className="text-sm font-semibold">{plan.name}</h3>
                {current && <Badge>Current plan</Badge>}
            </div>
            {plan.description && <p className="mt-1 text-[11px] text-muted-foreground">{plan.description}</p>}
            <p className="mt-3 text-xs font-medium">{capacityLabel(plan.customCapacity ? null : plan.baseStudentCapacity)}</p>
            <p className="text-[11px] text-muted-foreground">Unlimited staff accounts</p>
            <p className={`text-[11px] ${plan.storageQuotaMb === null ? 'text-destructive' : 'text-muted-foreground'}`}>
                {plan.storageQuotaMb === null ? 'Storage not configured' : `${plan.storageQuotaMb.toLocaleString('en-GB')} MB storage`}
            </p>
            <div className="mt-3 space-y-1 text-[11px]">
                {['monthly', 'termly', 'annual'].map((frequency) => (
                    <div key={frequency} className="flex justify-between gap-2">
                        <span className="text-muted-foreground">{titleCase(frequency)}</span>
                        <span className={plan.prices[frequency] ? 'font-medium' : 'text-muted-foreground'}>
                            {plan.customCapacity && !plan.prices[frequency] ? 'Custom pricing' : planPrice(plan, frequency)}
                        </span>
                    </div>
                ))}
            </div>
            <ul className="mt-3 flex-1 space-y-1 text-[11px] text-muted-foreground">
                {plan.features.slice(0, 8).map((feature) => (
                    <li key={feature.key}>• {feature.label}</li>
                ))}
                {plan.features.length > 8 && <li>+ {plan.features.length - 8} more</li>}
            </ul>
            {children && <div className="mt-4 flex flex-wrap gap-2">{children}</div>}
        </div>
    );
}
