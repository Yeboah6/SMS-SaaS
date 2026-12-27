import { Head, router } from '@inertiajs/react';

import { formatBytes, PurchaseTable } from '@/components/sms/panels';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { StatCard } from '@/components/shared/stat-card';
import { AddonRequestDialog } from '@/components/subscriptions/plan-request-dialog';
import { Button } from '@/components/ui/button';
import { formatMoney, titleCase } from '@/utils/format';

/**
 * The school's add-ons: what can be bought on its plan, what it bought, the payment of each request and what is in force.
 * An add-on counts only after the payment provider confirmed the payment.
 */
export default function SchoolAddons({ subscription, available, purchases, entitlements, storage, currency, can }) {
    return (
        <>
            <Head title="Add-ons" />
            <PageHeader
                title="Add-ons"
                description="Extra student capacity, SMS credits, storage, training and onboarding. Each request is paid through Billing."
                breadcrumbs={[{ title: 'Administration' }, { title: 'Add-ons' }]}
                actions={
                    can.buy &&
                    available.length > 0 && (
                        <AddonRequestDialog
                            trigger={<Button>Request add-on</Button>}
                            url="/school/subscription/addons"
                            addons={available}
                            currency={currency}
                        />
                    )
                }
            />

            {!subscription?.canBuy && (
                <p className="mb-4 text-xs text-muted-foreground">
                    {subscription
                        ? 'Add-ons can be bought on an active, paid subscription that is not set to end. Earlier purchases are listed below.'
                        : 'The school has no subscription yet.'}
                </p>
            )}

            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard
                    label="Student capacity"
                    value={entitlements.studentCapacity === null ? 'Not set' : entitlements.studentCapacity.toLocaleString('en-GB')}
                    hint={entitlements.additionalStudentPlaces ? `${entitlements.additionalStudentPlaces} from add-ons` : undefined}
                />
                <StatCard
                    label="Storage"
                    value={storage.configured ? formatBytes(storage.quotaBytes) : 'Not configured'}
                    hint={
                        !storage.configured
                            ? 'New uploads are refused until it is set'
                            : storage.addonMb
                              ? `${formatBytes(storage.addonMb * 1048576)} from add-ons`
                              : undefined
                    }
                />
                <StatCard label="Storage used" value={formatBytes(storage.usedBytes)} />
                <StatCard label="Plan" value={subscription?.plan ?? '—'} hint={subscription ? titleCase(subscription.status) : undefined} />
            </div>

            <section className="panel section-gap">
                <h2 className="panel-title mb-3">Available on your plan</h2>
                {available.length === 0 ? (
                    <EmptyState
                        title="None available now"
                        description="Add-ons appear here when the plan offers them and the subscription is active."
                    />
                ) : (
                    <ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        {available.map((a) => {
                            const prices = Object.entries(a.prices);

                            return (
                                <li key={a.publicId} className="rounded-xl border p-4 text-sm">
                                    <p className="font-medium">{a.name}</p>
                                    <p className="text-xs text-muted-foreground">{a.typeLabel}</p>
                                    {a.description && <p className="mt-2 text-xs">{a.description}</p>}
                                    <p className="mt-2 text-xs text-muted-foreground">
                                        {a.unitQuantity && a.unitLabel
                                            ? `${a.unitQuantity.toLocaleString('en-GB')} ${a.unitLabel} per unit. `
                                            : ''}
                                        {prices.length === 0
                                            ? 'No price set yet.'
                                            : prices
                                                  .map(([key, amount]) => `${titleCase(key)} ${formatMoney(amount, currency)}`)
                                                  .join(' · ')}
                                        {a.maxPerPurchase ? ` · at most ${a.maxPerPurchase} per request` : ''}
                                    </p>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </section>

            <section className="panel section-gap !p-0">
                <h2 className="panel-title p-4">Requests and purchases</h2>
                <PurchaseTable rows={purchases.data} can={{ pay: can.pay, withdraw: can.withdraw }} />
                <Pagination meta={purchases.meta} onPage={(page) => router.get('/school/addons', { page }, { preserveScroll: true })} />
            </section>
        </>
    );
}
