import { Head, Link, useForm } from '@inertiajs/react';

import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAction } from '@/hooks/use-action';
import { formatDate, formatMoney, titleCase } from '@/utils/format';

export default function AddonShow({ addon, priceKeys, purchases, blockSize, can }) {
    const base = `/platform/addons/${addon.publicId}`;
    const action = useAction();
    const readOnly = !can.manage;
    const capacity = addon.type === 'student_capacity';
    const details = useForm({
        name: addon.name,
        description: addon.description ?? '',
        sort_order: String(addon.sortOrder),
        unit_quantity: addon.unitQuantity?.toString() ?? '',
        max_per_purchase: addon.maxPerPurchase?.toString() ?? '',
    });
    const prices = useForm(Object.fromEntries(priceKeys.map((key) => [key, addon.prices[key] ?? ''])));

    const saveDetails = (event) => {
        event.preventDefault();
        details.patch(base, { preserveScroll: true });
    };
    const savePrices = (event) => {
        event.preventDefault();
        prices.transform((data) => Object.fromEntries(Object.entries(data).filter(([, value]) => value !== '')));
        prices.put(`${base}/prices`, { preserveScroll: true });
    };

    return (
        <>
            <Head title={addon.name} />
            <PageHeader
                title={addon.name}
                description={`${addon.typeLabel} · ${addon.recurring ? 'Recurring, renews with the subscription' : 'One-time purchase'}`}
                breadcrumbs={[{ title: 'Platform' }, { title: 'Usage and add-ons', href: '/platform/addons' }, { title: addon.name }]}
                actions={
                    can.manage && (
                        <ConfirmDialog
                            trigger={
                                <Button variant={addon.active ? 'outline' : 'default'}>{addon.active ? 'Deactivate' : 'Activate'}</Button>
                            }
                            title={addon.active ? 'Deactivate add-on' : 'Activate add-on'}
                            description={
                                addon.active
                                    ? 'Schools can no longer request it. Existing purchases are not affected.'
                                    : 'Schools on the plans that offer it can request it, once it has a price.'
                            }
                            confirmLabel={addon.active ? 'Deactivate' : 'Activate'}
                            processing={action.processing}
                            error={action.error}
                            onConfirm={(_, close) => action.run(`${base}/status`, { active: addon.active ? '0' : '1' }, close)}
                        />
                    )
                }
            />
            <div className="mb-4 flex items-center gap-2">
                <StatusBadge value={addon.active ? 'active' : 'inactive'} />
                <span className="text-[11px] text-muted-foreground">
                    Offered on: {addon.plans.length ? addon.plans.join(', ') : 'no plans yet (choose them on each plan)'}
                </span>
            </div>

            <div className="grid gap-4 lg:grid-cols-2">
                <section className="panel">
                    <h2 className="panel-title">Price per unit</h2>
                    <p className="mt-1 text-[11px] text-muted-foreground">
                        {addon.recurring
                            ? 'Charged per billing period. A purchase made mid-period is prorated to the end of the current period.'
                            : 'Charged once per unit.'}{' '}
                        Leave a price empty to leave it unset.
                    </p>
                    <form className="mt-4 space-y-3" onSubmit={savePrices}>
                        {priceKeys.map((key) => (
                            <div key={key} className="space-y-1">
                                <Label htmlFor={`addon-price-${key}`}>{titleCase(key)}</Label>
                                <Input
                                    id={`addon-price-${key}`}
                                    inputMode="decimal"
                                    placeholder="Not set"
                                    disabled={readOnly}
                                    value={prices.data[key]}
                                    onChange={(e) => prices.setData(key, e.target.value)}
                                />
                                <InputError message={prices.errors[key]} />
                            </div>
                        ))}
                        {can.manage && (
                            <div className="flex justify-end">
                                <Button type="submit" disabled={prices.processing}>
                                    Save prices
                                </Button>
                            </div>
                        )}
                    </form>
                </section>

                <section className="panel">
                    <h2 className="panel-title">Details</h2>
                    <form className="mt-4 space-y-3" onSubmit={saveDetails}>
                        <div className="space-y-1">
                            <Label htmlFor="addon-name">Name</Label>
                            <Input
                                id="addon-name"
                                disabled={readOnly}
                                value={details.data.name}
                                onChange={(e) => details.setData('name', e.target.value)}
                            />
                            <InputError message={details.errors.name} />
                        </div>
                        {addon.unitLabel && (
                            <div className="space-y-1">
                                <Label htmlFor="addon-units">Units per purchase ({addon.unitLabel})</Label>
                                <Input
                                    id="addon-units"
                                    inputMode="numeric"
                                    disabled={readOnly || capacity}
                                    value={capacity ? String(blockSize) : details.data.unit_quantity}
                                    onChange={(e) => details.setData('unit_quantity', e.target.value)}
                                />
                                <InputError message={details.errors.unit_quantity} />
                            </div>
                        )}
                        <div className="space-y-1">
                            <Label htmlFor="addon-max">Most per request (optional)</Label>
                            <Input
                                id="addon-max"
                                inputMode="numeric"
                                placeholder="No limit below 1000"
                                disabled={readOnly}
                                value={details.data.max_per_purchase}
                                onChange={(e) => details.setData('max_per_purchase', e.target.value)}
                            />
                            <InputError message={details.errors.max_per_purchase} />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="addon-description">Description</Label>
                            <textarea
                                id="addon-description"
                                className="field min-h-16 w-full !py-3"
                                disabled={readOnly}
                                maxLength={1000}
                                value={details.data.description}
                                onChange={(e) => details.setData('description', e.target.value)}
                            />
                            <InputError message={details.errors.description} />
                        </div>
                        {can.manage && (
                            <div className="flex justify-end">
                                <Button type="submit" disabled={details.processing}>
                                    Save details
                                </Button>
                            </div>
                        )}
                    </form>
                </section>
            </div>

            <section className="panel section-gap !p-0">
                <h2 className="panel-title p-4">Recent purchases</h2>
                {purchases.length === 0 ? (
                    <EmptyState title="No purchases yet" description="Requests from schools appear here." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>School</th>
                                    <th>Quantity</th>
                                    <th>Amount</th>
                                    <th>Requested</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {purchases.map((purchase) => (
                                    <tr key={purchase.publicId}>
                                        <td>
                                            {purchase.subscription ? (
                                                <Link
                                                    href={`/platform/subscriptions/${purchase.subscription}`}
                                                    className="font-medium hover:text-primary"
                                                >
                                                    {purchase.school}
                                                </Link>
                                            ) : (
                                                (purchase.school ?? '—')
                                            )}
                                        </td>
                                        <td>{purchase.quantity}</td>
                                        <td>{formatMoney(purchase.amount, purchase.currency)}</td>
                                        <td className="text-muted-foreground">{formatDate(purchase.createdAt)}</td>
                                        <td>
                                            <StatusBadge value={purchase.status} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>
        </>
    );
}
