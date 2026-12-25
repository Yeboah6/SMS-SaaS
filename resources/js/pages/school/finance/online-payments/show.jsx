import { Head, Link, router } from '@inertiajs/react';
import { ExternalLink, RefreshCw } from 'lucide-react';
import { useState } from 'react';

import { Money, SimpleTable, StudentCell } from '@/components/finance/shared';
import { Can } from '@/components/shared/can';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

export default function Checkout({ checkout }) {
    const [checking, setChecking] = useState(false);
    const final = ['successful', 'failed', 'expired'].includes(checkout.status);
    const refresh = () =>
        router.post(
            `/school/finance/online-payments/${checkout.id}/refresh`,
            {},
            { preserveScroll: true, onStart: () => setChecking(true), onFinish: () => setChecking(false) },
        );

    return (
        <>
            <Head title={`Checkout ${checkout.reference}`} />
            <PageHeader
                title={`Checkout ${checkout.reference}`}
                description={`${checkout.provider} hosted checkout`}
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Online payments', href: '/school/finance/online-payments' },
                    { title: checkout.reference },
                ]}
                actions={
                    <>
                        {checkout.checkoutUrl && (
                            <Button asChild>
                                <a href={checkout.checkoutUrl} target="_blank" rel="noreferrer noopener">
                                    <ExternalLink className="size-4" /> Open payment page
                                </a>
                            </Button>
                        )}
                        {!final && (
                            <Can permission="finance.payments.view">
                                <Button variant="outline" onClick={refresh} disabled={checking}>
                                    <RefreshCw className="size-4" /> {checking ? 'Checking…' : 'Check with provider'}
                                </Button>
                            </Can>
                        )}
                    </>
                }
            />
            <div className="grid gap-4 lg:grid-cols-3">
                <Panel title="Checkout" actions={<StatusBadge value={checkout.status} />}>
                    <div className="mb-3">
                        <StudentCell student={checkout.student} />
                    </div>
                    <Row label="Amount">
                        <Money value={checkout.amount} currency={checkout.currency} />
                    </Row>
                    <Row label="Started">{formatDate(checkout.startedAt, true)}</Row>
                    <Row label="Started by">{checkout.startedBy ?? '—'}</Row>
                    <Row label="Provider status">{checkout.providerStatus ?? '—'}</Row>
                    <Row label="Last checked">{checkout.lastCheckedAt ? formatDate(checkout.lastCheckedAt, true) : '—'}</Row>
                    <Row label="Verified">{checkout.verifiedAt ? formatDate(checkout.verifiedAt, true) : '—'}</Row>
                    {checkout.payment && (
                        <Row label="Receipt">
                            <Link href={`/school/finance/payments/${checkout.payment.id}`} className="text-primary hover:underline">
                                {checkout.payment.receipt}
                            </Link>
                        </Row>
                    )}
                    {checkout.failureReason && <p className="mt-3 text-xs text-destructive">{checkout.failureReason}</p>}
                </Panel>
                <div className="space-y-4 lg:col-span-2">
                    <Panel title="Invoices being paid">
                        <SimpleTable
                            rows={checkout.allocations}
                            rowKey="invoiceId"
                            columns={[
                                {
                                    key: 'invoice',
                                    label: 'Invoice',
                                    render: (a) => (
                                        <Link href={`/school/finance/invoices/${a.invoiceId}`} className="font-medium hover:text-primary">
                                            {a.invoice}
                                        </Link>
                                    ),
                                },
                                {
                                    key: 'amount',
                                    label: 'Amount',
                                    align: 'right',
                                    render: (a) => <Money value={a.amount} currency={checkout.currency} />,
                                },
                            ]}
                        />
                    </Panel>
                    <p className="text-xs text-muted-foreground">
                        The status shown here comes from the provider, checked by the server. Paying on the provider&apos;s page is
                        confirmed automatically when the provider notifies the school, or within about fifteen minutes by the scheduled
                        check.
                    </p>
                </div>
            </div>
        </>
    );
}
