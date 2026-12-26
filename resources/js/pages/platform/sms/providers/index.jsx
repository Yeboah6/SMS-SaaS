import { Head, Link } from '@inertiajs/react';

import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

/** Configured SMS providers. None is chosen for the platform automatically: an operator switches one on. */
export default function SmsProviders({ providers, drivers, can }) {
    const realAdapters = drivers.filter((d) => !d.test);

    return (
        <>
            <Head title="SMS providers" />
            <PageHeader
                title="SMS providers"
                description="The provider that is switched on and set as default sends every school's texts."
                breadcrumbs={[{ title: 'Platform' }, { title: 'SMS', href: '/platform/sms' }, { title: 'Providers' }]}
                actions={
                    can.manage && (
                        <Button asChild>
                            <Link href="/platform/sms/providers/create">Add provider</Link>
                        </Button>
                    )
                }
            />
            {realAdapters.length === 0 && (
                <p className="mb-4 text-xs text-muted-foreground">
                    No live provider adapter is installed yet: only the test adapter, which sends nothing. A live provider needs its adapter
                    and credentials from a provider chosen by the business.
                </p>
            )}
            <section className="panel !p-0">
                {providers.length === 0 ? (
                    <EmptyState
                        title="No provider configured"
                        description="Until a provider is added and switched on, no SMS can be sent."
                    />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Provider</th>
                                    <th>Status</th>
                                    <th>Sender ID</th>
                                    <th>Delivery reports</th>
                                    <th>Credentials</th>
                                    <th>Updated</th>
                                </tr>
                            </thead>
                            <tbody>
                                {providers.map((p) => (
                                    <tr key={p.id}>
                                        <td>
                                            <Link
                                                href={`/platform/sms/providers/${p.id}`}
                                                className="font-medium text-primary hover:underline"
                                            >
                                                {p.name}
                                            </Link>
                                            <p className="text-xs text-muted-foreground">{p.driverLabel}</p>
                                        </td>
                                        <td>
                                            <StatusBadge value={p.isActive ? 'active' : 'inactive'} />
                                            {p.isDefault && <p className="mt-1 text-xs font-medium">Default</p>}
                                        </td>
                                        <td>{p.senderId ?? '—'}</td>
                                        <td className="text-xs">{p.deliveryReports ? 'On' : 'Off'}</td>
                                        <td className="text-xs">
                                            {p.missingCredentials.length === 0 ? 'Complete' : `Missing: ${p.missingCredentials.join(', ')}`}
                                        </td>
                                        <td className="text-xs">{formatDate(p.updatedAt, true)}</td>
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
