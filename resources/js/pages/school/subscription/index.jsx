import { Deferred, Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { InputError } from '@/components/shared/input-error';
import { SkeletonPanel } from '@/components/shared/loading-skeleton';
import { PageHeader } from '@/components/shared/page-header';
import {
    AddonsPanel,
    BillingActionsPanel,
    CapacityPanel,
    ChangesPanel,
    EntitlementsPanel,
    EventsPanel,
    PlanCard,
    SmsPanel,
    SubscriptionOverview,
} from '@/components/subscriptions/panels';
import { AddonRequestDialog, PlanRequestDialog } from '@/components/subscriptions/plan-request-dialog';

import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';
import { formatDate } from '@/utils/format';

function daysUntil(value) {
    return value ? Math.max(0, Math.ceil((new Date(value).getTime() - Date.now()) / 86400000)) : null;
}

/** A plain-language notice for the states that need the school's attention. */
function StatusNotice({ status, trialEndsAt, graceEndsAt, periodEnd, cancelAtPeriodEnd }) {
    const messages = {
        trial: `Your free trial ends in ${daysUntil(trialEndsAt)} days (${formatDate(trialEndsAt)}). Choose a paid plan before then to keep access.`,
        pending_payment: 'Your plan is waiting for payment. It becomes active as soon as the payment is confirmed.',
        past_due: `Your renewal payment did not go through. Access continues until ${formatDate(periodEnd)}; pay the outstanding renewal to avoid interruption.`,
        grace_period: `Your subscription period has ended without payment. You have until ${formatDate(graceEndsAt)} to pay before access to paid features stops.`,
        expired: 'Your subscription has expired. Your school data is kept safely; choose a plan to restore access.',
        cancelled: 'Your subscription was cancelled. Your school data is kept safely; choose a plan to subscribe again.',
        suspended: 'Your subscription is suspended by the platform team. Please contact support.',
    };
    const message = cancelAtPeriodEnd
        ? `Your subscription is cancelled and ends on ${formatDate(periodEnd)}. It will not renew.`
        : messages[status];

    if (!message) {
        return null;
    }

    const urgent = ['past_due', 'grace_period', 'expired', 'suspended'].includes(status);

    return (
        <p
            className={`mb-4 rounded-xl border p-3 text-xs ${urgent ? 'border-transparent bg-danger-soft text-destructive' : 'border-dashed text-muted-foreground'}`}
        >
            {message}
        </p>
    );
}

/**
 * The overview, plan changes, payment requests and plans arrive with the page (they decide which actions are offered).
 * Capacity, SMS credits, add-ons and the event history are deferred props, loaded once the page is shown.
 */
export default function SchoolSubscription(props) {
    const {
        subscription,
        entitlements,
        capacity,
        sms,
        changes,
        billingActions,
        addons,
        events,
        plans,
        purchasableAddons,
        trialDays,
        trialAvailable,
        paymentsAvailable,
        can,
    } = props;
    const action = useAction();
    const [trialPlan, setTrialPlan] = useState();
    const [trialError, setTrialError] = useState();
    const status = subscription?.status;
    const current = plans.find((plan) => plan.publicId === subscription?.plan.publicId);
    const hasOpenChange = changes.some((change) => change.open);
    const canChoosePlan = !subscription || ['trial', 'pending_payment', 'expired', 'cancelled'].includes(status ?? '');
    const canChange = status === 'active' && !subscription?.cancelAtPeriodEnd && !hasOpenChange;

    const startTrial = (plan) => {
        router.post(
            '/school/subscription/trial',
            { plan },
            {
                preserveScroll: true,
                onStart: () => {
                    setTrialPlan(plan);
                    setTrialError(undefined);
                },
                onError: (errors) => setTrialError(Object.values(errors)[0]),
                onFinish: () => setTrialPlan(undefined),
            },
        );
    };

    const planActions = (plan) => {
        if (!can.manage) return null;

        const isCurrent = plan.publicId === current?.publicId;
        const higher = current ? plan.sortOrder > current.sortOrder : false;

        return (
            <>
                {!subscription && trialAvailable && (
                    <Button size="sm" disabled={trialPlan !== undefined} onClick={() => startTrial(plan.publicId)}>
                        {trialPlan === plan.publicId ? 'Starting…' : `Start ${trialDays}-day free trial`}
                    </Button>
                )}
                {canChoosePlan && (
                    <PlanRequestDialog
                        trigger={
                            <Button size="sm" variant={subscription ? 'default' : 'outline'}>
                                Choose plan
                            </Button>
                        }
                        title={`Subscribe to ${plan.name}`}
                        description="A payment request is created for the price shown. Your plan becomes active once the payment is confirmed."
                        url="/school/subscription"
                        plans={[plan]}
                        confirmLabel="Create payment request"
                        withFrequency
                    />
                )}
                {!isCurrent && status === 'trial' && higher && !hasOpenChange && (
                    <PlanRequestDialog
                        trigger={
                            <Button size="sm" variant="outline">
                                Switch trial to this plan
                            </Button>
                        }
                        title={`Try ${plan.name}`}
                        description="Your trial continues on this plan, at no cost, until the same end date."
                        url="/school/subscription/upgrade"
                        plans={[plan]}
                        confirmLabel="Switch plan"
                    />
                )}
                {!isCurrent && canChange && higher && (
                    <PlanRequestDialog
                        trigger={<Button size="sm">Upgrade</Button>}
                        title={`Upgrade to ${plan.name}`}
                        description="You pay the prorated difference for the rest of the current period. The new plan applies as soon as that payment is confirmed."
                        url="/school/subscription/upgrade"
                        plans={[plan]}
                        confirmLabel="Request upgrade"
                    />
                )}
                {!isCurrent && canChange && !higher && (
                    <PlanRequestDialog
                        trigger={
                            <Button size="sm" variant="outline">
                                Downgrade
                            </Button>
                        }
                        title={`Downgrade to ${plan.name}`}
                        description="The lower plan starts at your next renewal, provided your active students fit within its capacity. No student is ever removed."
                        url="/school/subscription/downgrade"
                        plans={[plan]}
                        confirmLabel="Schedule downgrade"
                    />
                )}
            </>
        );
    };

    return (
        <>
            <Head title="Subscription" />
            <PageHeader
                title="Subscription"
                description="Your plan, what it includes, and payments due."
                breadcrumbs={[{ title: 'School' }, { title: 'Subscription' }]}
                actions={
                    can.manage &&
                    subscription &&
                    ['trial', 'pending_payment', 'active', 'past_due', 'grace_period'].includes(subscription.status) &&
                    !subscription.cancelAtPeriodEnd && (
                        <ConfirmDialog
                            trigger={<Button variant="outline">Cancel subscription</Button>}
                            title="Cancel subscription"
                            description="A paid subscription stays active until the end of the period you have paid for and then ends. A trial ends now. Your school data is never deleted."
                            confirmLabel="Cancel subscription"
                            destructive
                            requireReason
                            processing={action.processing}
                            error={action.error}
                            onConfirm={(reason, close) => action.run('/school/subscription/cancel', { reason }, close)}
                        />
                    )
                }
            />

            {subscription && (
                <StatusNotice
                    status={subscription.status}
                    trialEndsAt={subscription.trialEndsAt}
                    graceEndsAt={subscription.graceEndsAt}
                    periodEnd={subscription.currentPeriodEnd}
                    cancelAtPeriodEnd={subscription.cancelAtPeriodEnd}
                />
            )}

            {!paymentsAvailable && billingActions.some((a) => a.status === 'pending') && (
                <p className="mb-4 rounded-md border border-dashed p-3 text-xs text-muted-foreground">
                    Online payment is not available yet. The platform team will contact you about settling the payment requests below.
                </p>
            )}

            {paymentsAvailable && billingActions.some((a) => a.status === 'pending') && (
                <p className="mb-4 rounded-md border border-dashed p-3 text-xs text-muted-foreground">
                    You have payment requests waiting.{' '}
                    <Link href="/school/billing" className="font-medium text-primary hover:underline">
                        Pay them from the Billing page
                    </Link>{' '}
                    with Mobile Money or card.
                </p>
            )}

            {subscription ? (
                <>
                    <div className="grid gap-4 md:grid-cols-2">
                        <SubscriptionOverview subscription={subscription} entitlements={entitlements} />
                        <EntitlementsPanel entitlements={entitlements} />
                        <Deferred data="capacity" fallback={<SkeletonPanel title="Student capacity" rows={3} />}>
                            {() => <CapacityPanel capacity={capacity} />}
                        </Deferred>
                        <Deferred data="sms" fallback={<SkeletonPanel title="SMS credits" rows={3} />}>
                            {() => <SmsPanel sms={sms} />}
                        </Deferred>
                    </div>
                    <div className="section-gap grid gap-4">
                        <ChangesPanel
                            changes={changes}
                            renderAction={(change) =>
                                can.manage && (
                                    <ConfirmDialog
                                        trigger={
                                            <Button variant="ghost" size="sm">
                                                Withdraw
                                            </Button>
                                        }
                                        title="Withdraw plan change"
                                        description="The change is cancelled and its payment request is withdrawn."
                                        confirmLabel="Withdraw"
                                        processing={action.processing}
                                        error={action.error}
                                        onConfirm={(_, close) =>
                                            action.run(`/school/subscription/changes/${change.publicId}/cancel`, {}, close)
                                        }
                                    />
                                )
                            }
                        />
                        <BillingActionsPanel actions={billingActions} />
                        <Deferred data={['addons', 'purchasableAddons']} fallback={<SkeletonPanel title="Add-ons" rows={2} />}>
                            {() => (
                                <AddonsPanel
                                    addons={addons}
                                    actions={
                                        can.manage &&
                                        status === 'active' &&
                                        purchasableAddons.length > 0 && (
                                            <AddonRequestDialog
                                                trigger={
                                                    <Button variant="outline" size="sm">
                                                        Request add-on
                                                    </Button>
                                                }
                                                url="/school/subscription/addons"
                                                addons={purchasableAddons}
                                                currency={subscription.price?.currency ?? 'GHS'}
                                            />
                                        )
                                    }
                                />
                            )}
                        </Deferred>
                    </div>
                </>
            ) : (
                <p className="mb-4 text-xs text-muted-foreground">
                    Your school does not have a subscription yet.{' '}
                    {trialAvailable ? `Every school can try any plan free for ${trialDays} days, once.` : ''}
                </p>
            )}

            {!subscription?.plan.custom && (
                <section className="section-gap">
                    <h2 className="panel-title mb-3">Plans</h2>
                    <InputError message={trialError} />
                    {plans.length === 0 ? (
                        <p className="text-xs text-muted-foreground">No plans are available at the moment.</p>
                    ) : (
                        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                            {plans.map((plan) => (
                                <PlanCard key={plan.publicId} plan={plan} current={plan.publicId === current?.publicId}>
                                    {planActions(plan)}
                                </PlanCard>
                            ))}
                        </div>
                    )}
                    <p className="mt-3 text-[11px] text-muted-foreground">
                        Need capacity for more students, multiple campuses or custom arrangements? Contact the platform team about an
                        Enterprise plan.
                    </p>
                </section>
            )}

            {subscription && (
                <div className="section-gap">
                    <Deferred data="events" fallback={<SkeletonPanel title="Subscription history" rows={4} />}>
                        {() => <EventsPanel events={events} />}
                    </Deferred>
                </div>
            )}
        </>
    );
}
