import { Head, useForm } from '@inertiajs/react';

import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAction } from '@/hooks/use-action';
import { formatDate, formatMoney, titleCase } from '@/utils/format';

function Section({ title, description, children }) {
    return (
        <section className="panel">
            <h2 className="panel-title">{title}</h2>
            {description && <p className="mt-1 text-[11px] text-muted-foreground">{description}</p>}
            <div className="mt-4">{children}</div>
        </section>
    );
}

export default function PlanShow({ plan, inUse, subscriptions, featureCatalogue, priceHistory, addons, discount, termlyMonths, can }) {
    const base = `/platform/plans/${plan.publicId}`;
    const action = useAction();
    const readOnly = !can.manage;

    const details = useForm({
        name: plan.name,
        description: plan.description ?? '',
        sort_order: String(plan.sortOrder),
        base_student_capacity: plan.baseStudentCapacity?.toString() ?? '',
        sms_allowance_per_term: plan.smsAllowancePerTerm?.toString() ?? '',
        storage_quota_mb: plan.storageQuotaMb?.toString() ?? '',
    });
    const features = useForm({ features: plan.features.map((feature) => feature.key) });
    const prices = useForm({ monthly: plan.prices.monthly?.amount ?? '', termly: plan.prices.termly?.amount ?? '' });
    const availability = useForm({ addons: addons.filter((addon) => addon.available).map((addon) => addon.id) });

    const submit = (form, method, url) => (event) => {
        event.preventDefault();
        form[method](url, { preserveScroll: true });
    };

    const toggle = (list, value) => (list.includes(value) ? list.filter((item) => item !== value) : [...list, value]);

    return (
        <>
            <Head title={plan.name} />
            <PageHeader
                title={plan.name}
                description={`${plan.code} · ${subscriptions} ${subscriptions === 1 ? 'school' : 'schools'} on this plan`}
                breadcrumbs={[{ title: 'Platform' }, { title: 'Plans and pricing', href: '/platform/plans' }, { title: plan.name }]}
                actions={
                    can.manage && (
                        <ConfirmDialog
                            trigger={
                                <Button variant={plan.active ? 'outline' : 'default'}>{plan.active ? 'Deactivate' : 'Activate'}</Button>
                            }
                            title={plan.active ? 'Deactivate plan' : 'Activate plan'}
                            description={
                                plan.active
                                    ? 'Schools can no longer choose this plan. Existing subscriptions keep it and continue to renew.'
                                    : 'Schools can choose this plan. A paid subscription still needs a configured price.'
                            }
                            confirmLabel={plan.active ? 'Deactivate' : 'Activate'}
                            processing={action.processing}
                            error={action.error}
                            onConfirm={(_, close) => action.run(`${base}/status`, { active: plan.active ? '0' : '1' }, close)}
                        />
                    )
                }
            />
            <div className="mb-4 flex items-center gap-2">
                <StatusBadge value={plan.active ? 'active' : 'inactive'} />
                {inUse && <Badge variant="muted">In use — capacity cannot be reduced and features cannot be removed</Badge>}
            </div>

            <div className="grid gap-4 lg:grid-cols-2">
                <Section
                    title="Prices"
                    description={`Prices in GHS. Termly covers ${termlyMonths} months. The annual price is calculated as monthly × 12 less ${discount}% and cannot be entered directly. A price change applies to new subscriptions and to renewals.`}
                >
                    {plan.customCapacity && (
                        <p className="mb-3 text-[11px] text-muted-foreground">
                            This is a custom plan: each school's price may be agreed separately on its subscription. A price here is only a
                            default.
                        </p>
                    )}
                    <form className="space-y-3" onSubmit={submit(prices, 'put', `${base}/prices`)}>
                        {['monthly', 'termly'].map((frequency) => (
                            <div key={frequency} className="space-y-1">
                                <Label htmlFor={`price-${frequency}`}>{titleCase(frequency)} price</Label>
                                <Input
                                    id={`price-${frequency}`}
                                    inputMode="decimal"
                                    placeholder="Not set"
                                    disabled={readOnly}
                                    value={prices.data[frequency]}
                                    onChange={(e) => prices.setData(frequency, e.target.value)}
                                />
                                <InputError message={prices.errors[frequency]} />
                            </div>
                        ))}
                        <div className="flex justify-between gap-4 border-t pt-3 text-xs">
                            <span className="text-muted-foreground">Annual (derived)</span>
                            <span className="font-medium">
                                {plan.prices.annual ? formatMoney(plan.prices.annual.amount, plan.prices.annual.currency) : 'Not set'}
                            </span>
                        </div>
                        {can.manage && (
                            <div className="flex justify-end">
                                <Button type="submit" disabled={prices.processing}>
                                    Save prices
                                </Button>
                            </div>
                        )}
                    </form>
                </Section>

                <Section title="Plan details">
                    <form className="space-y-3" onSubmit={submit(details, 'patch', base)}>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label htmlFor="plan-name">Name</Label>
                                <Input
                                    id="plan-name"
                                    disabled={readOnly}
                                    value={details.data.name}
                                    onChange={(e) => details.setData('name', e.target.value)}
                                />
                                <InputError message={details.errors.name} />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="plan-sort">Display order</Label>
                                <Input
                                    id="plan-sort"
                                    inputMode="numeric"
                                    disabled={readOnly}
                                    value={details.data.sort_order}
                                    onChange={(e) => details.setData('sort_order', e.target.value)}
                                />
                                <InputError message={details.errors.sort_order} />
                            </div>
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="plan-description">Description</Label>
                            <textarea
                                id="plan-description"
                                className="field min-h-16 w-full !py-3"
                                disabled={readOnly}
                                maxLength={1000}
                                value={details.data.description}
                                onChange={(e) => details.setData('description', e.target.value)}
                            />
                            <InputError message={details.errors.description} />
                        </div>
                        <div className="grid gap-3 sm:grid-cols-3">
                            {!plan.customCapacity && (
                                <div className="space-y-1">
                                    <Label htmlFor="plan-capacity">Student capacity</Label>
                                    <Input
                                        id="plan-capacity"
                                        inputMode="numeric"
                                        disabled={readOnly}
                                        value={details.data.base_student_capacity}
                                        onChange={(e) => details.setData('base_student_capacity', e.target.value)}
                                    />
                                    <InputError message={details.errors.base_student_capacity} />
                                </div>
                            )}
                            <div className="space-y-1">
                                <Label htmlFor="plan-sms">SMS per term</Label>
                                <Input
                                    id="plan-sms"
                                    inputMode="numeric"
                                    placeholder="Not set"
                                    disabled={readOnly}
                                    value={details.data.sms_allowance_per_term}
                                    onChange={(e) => details.setData('sms_allowance_per_term', e.target.value)}
                                />
                                <InputError message={details.errors.sms_allowance_per_term} />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="plan-storage">Storage (MB)</Label>
                                <Input
                                    id="plan-storage"
                                    inputMode="numeric"
                                    placeholder="Not set"
                                    disabled={readOnly}
                                    value={details.data.storage_quota_mb}
                                    onChange={(e) => details.setData('storage_quota_mb', e.target.value)}
                                />
                                <InputError message={details.errors.storage_quota_mb} />
                                {plan.storageQuotaMb === null && (
                                    <p className="text-[10px] text-destructive">
                                        Not configured: schools on this plan cannot upload files until storage is set.
                                    </p>
                                )}
                            </div>
                        </div>
                        <p className="text-[10px] text-muted-foreground">Staff accounts are unlimited on every plan.</p>
                        {can.manage && (
                            <div className="flex justify-end">
                                <Button type="submit" disabled={details.processing}>
                                    Save details
                                </Button>
                            </div>
                        )}
                    </form>
                </Section>

                <Section
                    title="Features"
                    description="Entitlements are checked by feature, never by plan name. Core features are included in every plan."
                >
                    <form onSubmit={submit(features, 'put', `${base}/features`)}>
                        <ul className="grid gap-2 sm:grid-cols-2">
                            {featureCatalogue.map((feature) => (
                                <li key={feature.key}>
                                    <label className="flex items-center gap-2 text-xs">
                                        <input
                                            type="checkbox"
                                            disabled={readOnly || feature.core}
                                            checked={feature.core || features.data.features.includes(feature.key)}
                                            onChange={() => features.setData('features', toggle(features.data.features, feature.key))}
                                        />
                                        {feature.label}
                                        {feature.core && <span className="text-[10px] text-muted-foreground">(core)</span>}
                                    </label>
                                </li>
                            ))}
                        </ul>
                        <InputError message={features.errors.features} />
                        {can.manage && (
                            <div className="mt-4 flex justify-end">
                                <Button type="submit" disabled={features.processing}>
                                    Save features
                                </Button>
                            </div>
                        )}
                    </form>
                </Section>

                <Section title="Available add-ons" description="Add-ons schools on this plan may request.">
                    <form onSubmit={submit(availability, 'put', `${base}/addons`)}>
                        {addons.length === 0 ? (
                            <p className="text-xs text-muted-foreground">No add-ons in the catalogue yet.</p>
                        ) : (
                            <ul className="space-y-2">
                                {addons.map((addon) => (
                                    <li key={addon.id}>
                                        <label className="flex items-center gap-2 text-xs">
                                            <input
                                                type="checkbox"
                                                disabled={readOnly}
                                                checked={availability.data.addons.includes(addon.id)}
                                                onChange={() => availability.setData('addons', toggle(availability.data.addons, addon.id))}
                                            />
                                            {addon.name}
                                            {!addon.active && <span className="text-[10px] text-muted-foreground">(inactive)</span>}
                                        </label>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <InputError message={availability.errors.addons} />
                        {can.manage && addons.length > 0 && (
                            <div className="mt-4 flex justify-end">
                                <Button type="submit" disabled={availability.processing}>
                                    Save availability
                                </Button>
                            </div>
                        )}
                    </form>
                </Section>
            </div>

            <section className="panel section-gap">
                <h2 className="panel-title">Price history</h2>
                {priceHistory.length === 0 ? (
                    <p className="mt-3 text-xs text-muted-foreground">No price has been set for this plan.</p>
                ) : (
                    <div className="table-wrap mt-3">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Frequency</th>
                                    <th>Amount</th>
                                    <th>Effective from</th>
                                    <th>Replaced</th>
                                </tr>
                            </thead>
                            <tbody>
                                {priceHistory.map((price) => (
                                    <tr key={price.id}>
                                        <td>
                                            {titleCase(price.frequency)}
                                            {price.derived && <span className="ml-1 text-[10px] text-muted-foreground">(derived)</span>}
                                        </td>
                                        <td>{formatMoney(price.amount, price.currency)}</td>
                                        <td className="text-muted-foreground">{formatDate(price.effectiveFrom, true)}</td>
                                        <td className="text-muted-foreground">
                                            {price.supersededAt ? formatDate(price.supersededAt, true) : 'Current'}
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
