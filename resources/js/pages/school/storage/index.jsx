import { Head } from '@inertiajs/react';

import { formatBytes, PurchaseTable, StorageMeter } from '@/components/sms/panels';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { ProgressBar } from '@/components/shared/progress-bar';
import { AddonRequestDialog } from '@/components/subscriptions/plan-request-dialog';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

/** File storage used by the school against its plan and storage add-ons. Totals only; no file is listed here. */
export default function StorageIndex({ storage, recent, storageAddons, purchases, currency, can }) {
    const largest = Math.max(1, ...storage.byCategory.map((c) => c.bytes));

    return (
        <>
            <Head title="Storage" />
            <PageHeader
                title="Storage"
                description="Documents, photos, attachments and imports the school has uploaded. Uploads that do not fit are refused."
                breadcrumbs={[{ title: 'Administration' }, { title: 'Storage' }]}
                actions={
                    can.buy &&
                    storageAddons.length > 0 && (
                        <AddonRequestDialog
                            trigger={<Button>Add storage</Button>}
                            url="/school/subscription/addons"
                            addons={storageAddons}
                            currency={currency}
                        />
                    )
                }
            />

            <div className="grid gap-4 lg:grid-cols-[1fr_1fr]">
                <section className="panel">
                    <h2 className="panel-title mb-3">Used</h2>
                    <StorageMeter storage={storage} />
                </section>
                <section className="panel text-sm">
                    <h2 className="panel-title mb-3">Quota</h2>
                    {!storage.configured ? (
                        <p className="text-xs text-muted-foreground">
                            No storage allowance is configured for this school, so new uploads are refused. Documents, photos and
                            attachments already stored can still be opened and downloaded.
                        </p>
                    ) : (
                        <dl className="space-y-1">
                            <div className="flex justify-between">
                                <dt className="text-muted-foreground">Included in the plan</dt>
                                <dd>{storage.baseMb === null ? '—' : formatBytes(storage.baseMb * 1048576)}</dd>
                            </div>
                            <div className="flex justify-between">
                                <dt className="text-muted-foreground">Storage add-ons</dt>
                                <dd>{storage.subscriptionActive ? formatBytes(storage.addonMb * 1048576) : 'not in force'}</dd>
                            </div>
                            <div className="flex justify-between font-medium">
                                <dt>Total</dt>
                                <dd>{formatBytes(storage.quotaBytes)}</dd>
                            </div>
                        </dl>
                    )}
                    {!storage.subscriptionActive && storage.configured && (
                        <p className="mt-3 text-xs text-muted-foreground">
                            The subscription is not active, so only the plan’s own storage counts. Files already stored are kept.
                        </p>
                    )}
                </section>
            </div>

            <section className="panel section-gap">
                <h2 className="panel-title mb-3">By kind of file</h2>
                {storage.byCategory.length === 0 ? (
                    <EmptyState title="Nothing stored yet" description="Uploaded documents, photos and attachments are counted here." />
                ) : (
                    <ul className="space-y-3">
                        {storage.byCategory.map((c) => (
                            <li key={c.category} className="text-sm">
                                <div className="mb-1 flex justify-between gap-2">
                                    <span>{c.label}</span>
                                    <span className="text-xs text-muted-foreground">
                                        {formatBytes(c.bytes)} · {c.files.toLocaleString('en-GB')} files
                                    </span>
                                </div>
                                <ProgressBar value={(c.bytes / largest) * 100} label={c.label} />
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <section className="panel section-gap !p-0">
                <h2 className="panel-title p-4">Recent uploads</h2>
                {recent.length === 0 ? (
                    <EmptyState title="No uploads yet" description="Files appear here as they are uploaded." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Kind</th>
                                    <th className="text-right">Size</th>
                                    <th>Uploaded by</th>
                                    <th>When</th>
                                </tr>
                            </thead>
                            <tbody>
                                {recent.map((r) => (
                                    <tr key={r.id}>
                                        <td>
                                            {r.category}
                                            {r.removedAt && (
                                                <p className="text-xs text-muted-foreground">Removed {formatDate(r.removedAt)}</p>
                                            )}
                                        </td>
                                        <td className="text-right tabular-nums">{formatBytes(r.bytes)}</td>
                                        <td>{r.uploadedBy ?? '—'}</td>
                                        <td className="text-xs">{formatDate(r.uploadedAt, true)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>

            <section className="panel section-gap !p-0">
                <h2 className="panel-title p-4">Storage add-ons</h2>
                <PurchaseTable rows={purchases} can={{ pay: can.pay, withdraw: can.withdraw }} empty="No storage has been added." />
            </section>
        </>
    );
}
