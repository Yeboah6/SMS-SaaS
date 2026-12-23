import { Head, router, useForm } from '@inertiajs/react';

import { BillingNav } from '@/components/billing/billing-nav';
import { PaymentsTable, RefundsTable, WebhookEventsTable } from '@/components/billing/tables';

import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDate, formatMoney } from '@/utils/format';

function Lookup({ providers, result }) {
    const form = useForm({ provider: providers[0]?.name ?? '', reference: '' });
    const submit = (event) => {
        event.preventDefault();
        form.post('/platform/billing/reconciliation/lookup', { preserveScroll: true });
    };

    return (
        <Panel title="Look up a provider transaction">
            <form onSubmit={submit} className="flex flex-wrap items-end gap-3">
                <div className="space-y-2">
                    <Label htmlFor="lookup-provider">Provider</Label>
                    <select
                        id="lookup-provider"
                        className="field"
                        value={form.data.provider}
                        onChange={(e) => form.setData('provider', e.target.value)}
                    >
                        {providers.map((p) => (
                            <option key={p.name} value={p.name}>
                                {p.label}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="min-w-[260px] flex-1 space-y-2">
                    <Label htmlFor="lookup-reference">Reference (PAY-…-n)</Label>
                    <Input id="lookup-reference" value={form.data.reference} onChange={(e) => form.setData('reference', e.target.value)} />
                </div>
                <Button type="submit" disabled={form.processing || form.data.reference === ''}>
                    {form.processing ? 'Looking up…' : 'Look up'}
                </Button>
            </form>
            <InputError message={form.errors.reference ?? form.errors.provider} />
            <p className="mt-2 text-[11px] text-muted-foreground">
                Read-only: compares the provider's record with ours. Use "Verify with provider" on a payment to apply a confirmed result.
            </p>

            {result && (
                <div className="mt-4 grid gap-4 md:grid-cols-2">
                    <div>
                        <h3 className="mb-2 text-xs font-medium">{result.provider}</h3>
                        {result.remote ? (
                            <>
                                <Row label="Status">{result.remote.providerStatus ?? '—'}</Row>
                                <Row label="Amount">
                                    {result.remote.amount ? formatMoney(result.remote.amount, result.remote.currency ?? 'GHS') : '—'}
                                </Row>
                                <Row label="Transaction">{result.remote.transactionId ?? '—'}</Row>
                                <Row label="Paid">{formatDate(result.remote.paidAt, true)}</Row>
                            </>
                        ) : (
                            <p className="text-xs text-muted-foreground">
                                The provider has no transaction with reference {result.reference}.
                            </p>
                        )}
                    </div>
                    <div>
                        <h3 className="mb-2 text-xs font-medium">Our records</h3>
                        {result.local ? (
                            <>
                                <Row label="Attempt">{result.local.attemptStatus}</Row>
                                <Row label="Payment">
                                    {result.local.paymentId ? (
                                        <a
                                            href={`/platform/billing/payments/${result.local.paymentId}`}
                                            className="text-primary hover:underline"
                                        >
                                            {result.local.payment}
                                        </a>
                                    ) : (
                                        '—'
                                    )}
                                </Row>
                                <Row label="Amount">
                                    {result.local.amount ? formatMoney(result.local.amount, result.local.currency ?? 'GHS') : '—'}
                                </Row>
                                {Object.entries(result.checks).map(([check, ok]) => (
                                    <Row key={check} label={`${check} matches`}>
                                        {ok ? <Badge variant="success">Yes</Badge> : <Badge variant="danger">No</Badge>}
                                    </Row>
                                ))}
                            </>
                        ) : (
                            <p className="text-xs text-muted-foreground">No local payment attempt uses this reference (unmatched).</p>
                        )}
                    </div>
                </div>
            )}
        </Panel>
    );
}

export default function BillingReconciliation({ review, pending, failed, duplicates, events, openRefunds, providers, lookup, can }) {
    return (
        <>
            <Head title="Reconciliation" />
            <PageHeader
                title="Reconciliation"
                description="Payments that need attention, provider events that did not match, and tools to compare our records with the provider's. Nothing here can mark a payment as paid by hand."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Billing', href: '/platform/billing' }, { title: 'Reconciliation' }]}
            />
            <BillingNav />
            <div className="grid gap-4">
                {can.reconcile && <Lookup providers={providers} result={lookup} />}
                <Panel title="Needs review">
                    <PaymentsTable payments={review} side="platform" />
                </Panel>
                <Panel title="Waiting on the provider for a while">
                    <PaymentsTable payments={pending} side="platform" />
                </Panel>
                <Panel title="Paid more than once">
                    <PaymentsTable payments={duplicates} side="platform" />
                </Panel>
                <Panel title="Failed, expired or reversed (30 days)">
                    <PaymentsTable payments={failed} side="platform" />
                </Panel>
                <Panel title="Provider events needing attention">
                    <WebhookEventsTable
                        events={events}
                        renderAction={(event) =>
                            can.reconcile &&
                            event.signatureValid &&
                            ['failed', 'unmatched'].includes(event.status) && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() =>
                                        router.post(`/platform/billing/webhook-events/${event.id}/retry`, {}, { preserveScroll: true })
                                    }
                                >
                                    Process again
                                </Button>
                            )
                        }
                    />
                </Panel>
                <Panel title="Open refunds">
                    <RefundsTable refunds={openRefunds} withSchool />
                </Panel>
            </div>
        </>
    );
}
