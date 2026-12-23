import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import {
    AddonsPanel,
    BillingActionsPanel,
    CapacityPanel,
    ChangesPanel,
    EntitlementsPanel,
    EventsPanel,
    PeriodsPanel,
    SmsPanel,
    SubscriptionOverview,
} from '@/components/subscriptions/panels';
import { AddonRequestDialog, PlanRequestDialog } from '@/components/subscriptions/plan-request-dialog';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAction } from '@/hooks/use-action';
import { titleCase } from '@/utils/format';

const cancellable = ['trial', 'pending_payment', 'active', 'past_due', 'grace_period'];

function TermsForm({ subscription, url, canSetPrice }) {
    const form = useForm({
        student_capacity: subscription.terms.studentCapacity?.toString() ?? '',
        sms_allowance: subscription.terms.smsAllowance?.toString() ?? '',
        storage_quota_mb: subscription.terms.storageQuotaMb?.toString() ?? '',
        price: subscription.priceOverride ?? '',
    });

    const submit = (event) => {
        event.preventDefault();
        form.transform((data) =>
            Object.fromEntries(Object.entries(data).filter(([key, value]) => value !== '' && (key !== 'price' || canSetPrice))),
        );
        form.put(url, { preserveScroll: true });
    };

    return (
        <section className="panel">
            <h2 className="panel-title">Custom terms</h2>
            <p className="mt-1 text-[11px] text-muted-foreground">
                Agreed terms for this custom plan. Capacity cannot be set below the school's active students. A new price applies from the
                next billing period.
            </p>
            <form className="mt-4 grid gap-3 sm:grid-cols-2" onSubmit={submit}>
                {[
                    ['student_capacity', 'Student capacity'],
                    ['sms_allowance', 'SMS allowance per term'],
                    ['storage_quota_mb', 'Storage (MB)'],
                ].map(([key, label]) => (
                    <div key={key} className="space-y-1">
                        <Label htmlFor={`terms-${key}`}>{label}</Label>
                        <Input
                            id={`terms-${key}`}
                            inputMode="numeric"
                            value={form.data[key]}
                            onChange={(e) => form.setData(key, e.target.value)}
                        />
                        <InputError message={form.errors[key]} />
                    </div>
                ))}
                {canSetPrice && (
                    <div className="space-y-1">
                        <Label htmlFor="terms-price">Agreed price per billing period</Label>
                        <Input
                            id="terms-price"
                            inputMode="decimal"
                            placeholder="Uses the plan price when empty"
                            value={form.data.price}
                            onChange={(e) => form.setData('price', e.target.value)}
                        />
                        <InputError message={form.errors.price} />
                    </div>
                )}
                <div className="sm:col-span-2 flex items-center justify-between gap-2">
                    <InputError message={form.errors.terms} />
                    <Button type="submit" disabled={form.processing}>
                        Save terms
                    </Button>
                </div>
            </form>
        </section>
    );
}

function FulfilmentDialog({ addon, url, statuses }) {
    const [open, setOpen] = useState(false);
    const form = useForm({
        fulfilment_status: addon.fulfilmentStatus === 'not_applicable' ? 'pending' : addon.fulfilmentStatus,
        notes: addon.fulfilmentNotes ?? '',
    });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    Delivery
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.put(url, { preserveScroll: true, onSuccess: () => setOpen(false) });
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Delivery of {addon.name}</DialogTitle>
                        <DialogDescription>Track the delivery of this paid service. This does not affect payment.</DialogDescription>
                    </DialogHeader>
                    <div className="my-4 space-y-3">
                        <div className="space-y-1">
                            <Label htmlFor="fulfilment-status">Status</Label>
                            <select
                                id="fulfilment-status"
                                className="field w-full"
                                value={form.data.fulfilment_status}
                                onChange={(e) => form.setData('fulfilment_status', e.target.value)}
                            >
                                {statuses.map((status) => (
                                    <option key={status} value={status}>
                                        {titleCase(status)}
                                    </option>
                                ))}
                            </select>
                            <InputError message={form.errors.fulfilment_status} />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="fulfilment-notes">Notes</Label>
                            <textarea
                                id="fulfilment-notes"
                                className="field min-h-20 w-full !py-3"
                                maxLength={500}
                                value={form.data.notes}
                                onChange={(e) => form.setData('notes', e.target.value)}
                            />
                            <InputError message={form.errors.notes} />
                        </div>
                    </div>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button type="submit" disabled={form.processing}>
                            Save
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function SubscriptionShow(props) {
    const {
        subscription,
        entitlements,
        capacity,
        sms,
        periods,
        changes,
        billingActions,
        addons,
        events,
        plans,
        purchasableAddons,
        fulfilmentStatuses,
        can,
    } = props;
    const action = useAction();
    const base = `/platform/subscriptions/${subscription.publicId}`;
    const status = subscription.status;
    const current = plans.find((plan) => plan.publicId === subscription.plan.publicId);
    const higher = plans.filter((plan) => current && plan.sortOrder > current.sortOrder);
    const lower = plans.filter((plan) => current && plan.sortOrder < current.sortOrder && !plan.customCapacity);
    const hasOpenChange = changes.some((change) => change.open);

    const actions = can.manage && (
        <>
            {['trial', 'expired', 'cancelled'].includes(status) && (
                <PlanRequestDialog
                    trigger={<Button>{status === 'trial' ? 'Convert to paid' : 'Reactivate'}</Button>}
                    title={status === 'trial' ? 'Convert to a paid plan' : 'Reactivate subscription'}
                    description="A payment request is created. The subscription becomes active only after the payment is confirmed by the payment provider."
                    url={`/platform/schools/${subscription.school.publicId}/subscription`}
                    plans={plans}
                    defaultPlan={subscription.plan.publicId}
                    confirmLabel="Create payment request"
                    withFrequency
                    withTerms={can.administer}
                    withPrice={can.setPrice}
                />
            )}
            {['trial', 'active'].includes(status) && !subscription.cancelAtPeriodEnd && !hasOpenChange && higher.length > 0 && (
                <PlanRequestDialog
                    trigger={<Button variant="outline">Upgrade</Button>}
                    title="Upgrade plan"
                    description={
                        status === 'trial'
                            ? 'Trial upgrades apply immediately at no cost.'
                            : 'The prorated difference for the rest of this period is requested. The new plan applies once that payment is confirmed.'
                    }
                    url={`${base}/upgrade`}
                    plans={higher}
                    confirmLabel="Request upgrade"
                    withTerms={can.administer}
                    withPrice={can.setPrice}
                />
            )}
            {status === 'active' && !subscription.cancelAtPeriodEnd && !hasOpenChange && lower.length > 0 && (
                <PlanRequestDialog
                    trigger={<Button variant="outline">Downgrade</Button>}
                    title="Schedule a downgrade"
                    description="The lower plan starts at the next renewal, provided the school's active students fit its capacity. No enrolment is ever removed."
                    url={`${base}/downgrade`}
                    plans={lower}
                    confirmLabel="Schedule downgrade"
                />
            )}
            {cancellable.includes(status) && !subscription.cancelAtPeriodEnd && (
                <ConfirmDialog
                    trigger={<Button variant="outline">Cancel subscription</Button>}
                    title="Cancel subscription"
                    description="Paid subscriptions stay active until the end of the period already paid for, then end. Trials and unpaid subscriptions end now. No school data is deleted."
                    confirmLabel="Cancel subscription"
                    destructive
                    requireReason
                    processing={action.processing}
                    error={action.error}
                    onConfirm={(reason, close) => action.run(`${base}/cancel`, { reason }, close)}
                />
            )}
            {can.administer && status !== 'suspended' && !['expired', 'cancelled'].includes(status) && (
                <ConfirmDialog
                    trigger={<Button variant="destructive">Suspend</Button>}
                    title="Suspend subscription"
                    description="The school loses access to paid features until the suspension is lifted. No data is deleted and billing dates are not changed."
                    confirmLabel="Suspend"
                    destructive
                    requireReason
                    processing={action.processing}
                    error={action.error}
                    onConfirm={(reason, close) => action.run(`${base}/suspend`, { reason }, close)}
                />
            )}
            {can.administer && status === 'suspended' && (
                <ConfirmDialog
                    trigger={<Button>Lift suspension</Button>}
                    title="Lift suspension"
                    description="The subscription returns to the state it was in before it was suspended. If its paid time has run out it is processed on the next scheduled run."
                    confirmLabel="Lift suspension"
                    processing={action.processing}
                    error={action.error}
                    onConfirm={(_, close) => action.run(`${base}/unsuspend`, {}, close)}
                />
            )}
        </>
    );

    return (
        <>
            <Head title={`${subscription.school.name} subscription`} />
            <PageHeader
                title={subscription.school.name}
                description={`${subscription.plan.name} · ${subscription.reference}`}
                breadcrumbs={[
                    { title: 'Platform' },
                    { title: 'Subscriptions', href: '/platform/subscriptions' },
                    { title: subscription.school.name },
                ]}
                actions={actions}
            />

            <p className="mb-4 rounded-md border border-dashed p-3 text-[11px] text-muted-foreground">
                Payment collection is not connected yet. Payment requests stay pending until a payment is verified with the payment
                provider; nothing on this page can mark a payment as received.
            </p>

            <div className="grid gap-4 md:grid-cols-2">
                <SubscriptionOverview subscription={subscription} entitlements={entitlements} />
                <EntitlementsPanel entitlements={entitlements} />
                <CapacityPanel capacity={capacity} />
                <SmsPanel sms={sms} />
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
                                description="The change is cancelled and any payment request raised for it is withdrawn."
                                confirmLabel="Withdraw change"
                                processing={action.processing}
                                error={action.error}
                                onConfirm={(_, close) => action.run(`${base}/changes/${change.publicId}/cancel`, {}, close)}
                            />
                        )
                    }
                />
                {subscription.plan.custom && can.administer && (
                    <TermsForm subscription={subscription} url={`${base}/terms`} canSetPrice={can.setPrice} />
                )}
                <BillingActionsPanel actions={billingActions} />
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
                                url={`${base}/addons`}
                                addons={purchasableAddons}
                                currency={subscription.price?.currency ?? 'GHS'}
                            />
                        )
                    }
                    renderAction={(addon) =>
                        can.administer && (
                            <>
                                {addon.service && addon.status === 'active' && (
                                    <FulfilmentDialog
                                        addon={addon}
                                        url={`${base}/addons/${addon.publicId}/fulfilment`}
                                        statuses={fulfilmentStatuses}
                                    />
                                )}
                                {addon.status === 'active' && addon.recurring && (
                                    <ConfirmDialog
                                        trigger={
                                            <Button variant="ghost" size="sm">
                                                Remove
                                            </Button>
                                        }
                                        title={`Remove ${addon.name}`}
                                        description="The add-on stops renewing and its entitlement is withdrawn now. Extra student places can only be removed if the active students still fit. No refund is issued here."
                                        confirmLabel="Remove add-on"
                                        destructive
                                        requireReason
                                        processing={action.processing}
                                        error={action.error}
                                        onConfirm={(reason, close) =>
                                            action.run(`${base}/addons/${addon.publicId}/remove`, { reason }, close)
                                        }
                                    />
                                )}
                            </>
                        )
                    }
                />
                <PeriodsPanel periods={periods} />
                <EventsPanel events={events} />
            </div>
        </>
    );
}
