import { Head, Link, router } from '@inertiajs/react';
import { ExternalLink, RefreshCw } from 'lucide-react';

import { Money } from '@/components/finance/shared';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

/** A fee payment the guardian started online: continue to the provider, or check whether it was confirmed. */
export default function PortalPayment({ checkout }) {
    return (
        <>
            <Head title="Online payment" />
            <PageHeader
                title="Online payment"
                description={`${checkout.reference} · started ${formatDate(checkout.startedAt, true)}`}
                breadcrumbs={[
                    { title: 'Portal', href: '/portal' },
                    { title: checkout.student.name, href: `/portal/children/${checkout.student.id}?tab=fees` },
                    { title: 'Online payment' },
                ]}
            />
            <section className="panel max-w-2xl space-y-4">
                <div className="flex flex-wrap items-center gap-3">
                    <StatusBadge value={checkout.status} />
                    <span className="text-2xl font-semibold">
                        <Money value={checkout.amount} currency={checkout.currency} />
                    </span>
                    <span className="text-xs text-muted-foreground">via {checkout.provider}</span>
                </div>
                <ul className="divide-y rounded-xl border text-sm">
                    {checkout.allocations.map((a) => (
                        <li key={a.invoice} className="flex justify-between p-3">
                            <span>{a.invoice}</span>
                            <Money value={a.amount} currency={checkout.currency} />
                        </li>
                    ))}
                </ul>
                {checkout.status === 'pending' && (
                    <p className="text-sm text-muted-foreground">
                        Pay on the provider&apos;s secure page. When you come back, the school checks the payment with the provider before
                        recording it.
                    </p>
                )}
                {checkout.receipt && (
                    <p className="text-sm">
                        Payment recorded. Receipt{' '}
                        <a
                            href={`/portal/children/${checkout.student.id}/receipts/${checkout.receipt.id}`}
                            className="text-primary hover:underline"
                        >
                            {checkout.receipt.number}
                        </a>
                        .
                    </p>
                )}
                <div className="flex flex-wrap gap-2">
                    {checkout.checkoutUrl && (
                        <Button asChild>
                            <a href={checkout.checkoutUrl} rel="noopener noreferrer">
                                <ExternalLink className="size-4" /> Continue to payment
                            </a>
                        </Button>
                    )}
                    {['pending', 'initializing', 'failed'].includes(checkout.status) && (
                        <Button
                            variant="outline"
                            onClick={() => router.post(`/portal/payments/${checkout.id}/refresh`, {}, { preserveScroll: true })}
                        >
                            <RefreshCw className="size-4" /> Check payment status
                        </Button>
                    )}
                    <Button variant="ghost" asChild>
                        <Link href={`/portal/children/${checkout.student.id}?tab=fees`}>Back to fees</Link>
                    </Button>
                </div>
            </section>
        </>
    );
}
