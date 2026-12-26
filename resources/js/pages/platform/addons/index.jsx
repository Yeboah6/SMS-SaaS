import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';

import { Button } from '@/components/ui/button';
import { formatMoney, titleCase } from '@/utils/format';

export default function AddonsIndex({ addons, blockSize, can }) {
    return (
        <>
            <Head title="Usage and add-ons" />
            <PageHeader
                title="Usage and add-ons"
                description={`Extra student capacity (blocks of ${blockSize}), SMS top-ups, storage and services schools can add to their plan.`}
                breadcrumbs={[{ title: 'Platform' }, { title: 'Usage and add-ons' }]}
                actions={
                    <div className="flex flex-wrap gap-2">
                        <Button asChild variant="outline">
                            <Link href="/platform/addons/purchases">Purchases</Link>
                        </Button>
                        {can.manage && (
                            <Button asChild>
                                <Link href="/platform/addons/create">
                                    <Plus />
                                    New add-on
                                </Link>
                            </Button>
                        )}
                    </div>
                }
            />

            <section className="panel !p-0">
                {addons.length === 0 ? (
                    <EmptyState title="No add-ons yet" description="Create add-ons schools can purchase alongside their plan." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Add-on</th>
                                    <th>Type</th>
                                    <th>Unit</th>
                                    <th>Prices</th>
                                    <th>Plans</th>
                                    <th>Active purchases</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {addons.map((addon) => {
                                    const prices = Object.entries(addon.prices);

                                    return (
                                        <tr key={addon.publicId}>
                                            <td>
                                                <Link
                                                    href={`/platform/addons/${addon.publicId}`}
                                                    className="font-medium hover:text-primary"
                                                >
                                                    {addon.name}
                                                </Link>
                                                <p className="mt-1 font-mono text-[10px] text-muted-foreground">{addon.code}</p>
                                            </td>
                                            <td>
                                                {addon.typeLabel}
                                                <p className="mt-1 text-[10px] text-muted-foreground">
                                                    {addon.recurring ? 'Recurring' : 'One-time'}
                                                </p>
                                            </td>
                                            <td>
                                                {addon.unitQuantity && addon.unitLabel
                                                    ? `${addon.unitQuantity.toLocaleString('en-GB')} ${addon.unitLabel}`
                                                    : '—'}
                                            </td>
                                            <td>
                                                {prices.length === 0 ? (
                                                    <span className="text-muted-foreground">Not set</span>
                                                ) : (
                                                    prices.map(([key, amount]) => (
                                                        <p key={key}>
                                                            {titleCase(key)}: {formatMoney(amount)}
                                                        </p>
                                                    ))
                                                )}
                                            </td>
                                            <td className="text-muted-foreground">
                                                {addon.plans.length ? addon.plans.join(', ') : 'None'}
                                            </td>
                                            <td>{addon.activePurchases}</td>
                                            <td>
                                                <StatusBadge value={addon.active ? 'active' : 'inactive'} />
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>
        </>
    );
}
