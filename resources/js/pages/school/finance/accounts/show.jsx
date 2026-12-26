import { Head, Link, router } from '@inertiajs/react';
import { BellRing, Download, Plus } from 'lucide-react';
import { useState } from 'react';

import { Money, SimpleTable } from '@/components/finance/shared';
import { Can } from '@/components/shared/can';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';
import { TabList } from '@/components/shared/tab-list';
import { Panel } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useAction } from '@/hooks/use-action';
import { formatDate } from '@/utils/format';

const TABS = ['Statement', 'Invoices', 'Payments', 'Discounts and scholarships', 'Purchases'];

function Statement({ student, statement, period, currency }) {
    const [range, setRange] = useState(period);
    const apply = (next) => {
        setRange(next);
        router.get(`/school/finance/accounts/${student.id}`, Object.fromEntries(Object.entries(next).filter(([, v]) => v)), {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        });
    };
    const pdf = `/school/finance/accounts/${student.id}/statement?${new URLSearchParams(Object.fromEntries(Object.entries(range).filter(([, v]) => v))).toString()}`;
    const link = (row) => {
        if (!row.id) {
            return row.reference;
        }
        const base = row.type === 'invoice' || row.type === 'cancellation' ? 'invoices' : 'payments';

        return (
            <Link href={`/school/finance/${base}/${row.id}`} className="font-medium hover:text-primary">
                {row.reference}
            </Link>
        );
    };

    return (
        <Panel
            title="Statement"
            actions={
                <Button asChild variant="outline" size="sm">
                    <a href={pdf} target="_blank" rel="noreferrer">
                        <Download className="size-4" /> PDF
                    </a>
                </Button>
            }
        >
            <div className="mb-3 flex flex-wrap items-center gap-2">
                <Input
                    type="date"
                    aria-label="From"
                    className="!w-auto"
                    value={range.from}
                    onChange={(e) => apply({ ...range, from: e.target.value })}
                />
                <Input
                    type="date"
                    aria-label="To"
                    className="!w-auto"
                    value={range.to}
                    onChange={(e) => apply({ ...range, to: e.target.value })}
                />
                {range.from && (
                    <span className="text-xs text-muted-foreground">
                        Brought forward: <Money value={statement.opening} currency={currency} />
                    </span>
                )}
            </div>
            <SimpleTable
                rows={statement.rows}
                rowKey="_"
                empty={{ title: 'No entries', description: 'Invoices, payments and refunds in this period appear here.' }}
                columns={[
                    { key: 'date', label: 'Date', render: (r) => formatDate(r.date) },
                    { key: 'reference', label: 'Reference', render: link },
                    { key: 'description', label: 'Description' },
                    {
                        key: 'debit',
                        label: 'Charged',
                        align: 'right',
                        render: (r) => (r.debit ? <Money value={r.debit} currency={currency} /> : ''),
                    },
                    {
                        key: 'credit',
                        label: 'Paid or credited',
                        align: 'right',
                        render: (r) => (r.credit ? <Money value={r.credit} currency={currency} /> : ''),
                    },
                    { key: 'balance', label: 'Balance', align: 'right', render: (r) => <Money value={r.balance} currency={currency} /> },
                ]}
                footer={
                    <tr>
                        <td colSpan={5} className="text-right font-medium">
                            Closing balance
                        </td>
                        <td className="text-right font-semibold">
                            <Money value={statement.closing} currency={currency} />
                        </td>
                    </tr>
                }
            />
            {statement.awaitingProvider.length > 0 && (
                <div className="mt-4">
                    <p className="mb-2 text-xs text-muted-foreground">
                        Refunds awaiting the payment provider. They have been requested but are not yet confirmed as made, so they are not
                        in the balance above.
                    </p>
                    <SimpleTable
                        rows={statement.awaitingProvider}
                        rowKey="reference"
                        columns={[
                            { key: 'reference', label: 'Refund' },
                            { key: 'recordedOn', label: 'Recorded', render: (r) => formatDate(r.recordedOn) },
                            {
                                key: 'payment',
                                label: 'Payment',
                                render: (r) =>
                                    r.payment ? (
                                        <Link href={`/school/finance/payments/${r.payment.id}`} className="font-medium hover:text-primary">
                                            {r.payment.receipt}
                                        </Link>
                                    ) : (
                                        '—'
                                    ),
                            },
                            { key: 'reason', label: 'Reason' },
                            { key: 'status', label: 'Status', render: () => <StatusBadge value="awaiting_provider" /> },
                            {
                                key: 'amount',
                                label: 'Amount',
                                align: 'right',
                                render: (r) => <Money value={r.amount} currency={currency} />,
                            },
                        ]}
                    />
                </div>
            )}
        </Panel>
    );
}

/** Sends the guardians a reminder of the balance: in the app, and by email where they allow it. */
function ReminderButton({ student, reminder, summary }) {
    const action = useAction();
    const nothingOwed = summary.openInvoices === 0;

    return (
        <ConfirmDialog
            trigger={
                <Button variant="outline" disabled={nothingOwed || reminder.recipients === 0}>
                    <BellRing className="size-4" /> Send reminder
                </Button>
            }
            title="Send a fee reminder?"
            description={`${reminder.recipients} guardian${reminder.recipients === 1 ? '' : 's'} with portal access will be reminded of the balance. Each family receives at most one reminder a day.`}
            confirmLabel="Send reminder"
            processing={action.processing}
            error={action.error}
            onConfirm={(_, close) => action.run(`/school/finance/accounts/${student.id}/remind`, {}, close)}
        />
    );
}

export default function Account({ student, summary, statement, period, invoices, payments, reductions, purchases, reminder }) {
    const [tab, setTab] = useState(TABS[0]);
    const currency = summary.currency;

    return (
        <>
            <Head title={`${student.name} · Account`} />
            <PageHeader
                title={student.name}
                description={`${student.admissionNumber}${student.class ? ` · ${student.class}` : ''}`}
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Student accounts', href: '/school/finance/accounts' },
                    { title: student.name },
                ]}
                actions={
                    <>
                        {reminder && <ReminderButton student={student} reminder={reminder} summary={summary} />}
                        <Can permission="finance.invoices.manage">
                            <Button asChild variant="outline">
                                <Link href={`/school/finance/invoices/create?student=${student.id}`}>New invoice</Link>
                            </Button>
                        </Can>
                        <Can permission="finance.payments.record">
                            <Button asChild>
                                <Link href={`/school/finance/payments/create?student=${student.id}`}>
                                    <Plus className="size-4" /> Record payment
                                </Link>
                            </Button>
                        </Can>
                    </>
                }
            />
            <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <StatCard
                    label="Owed"
                    value={<Money value={summary.balance} currency={currency} />}
                    hint={`${summary.openInvoices} open invoice${summary.openInvoices === 1 ? '' : 's'}`}
                    featured
                />
                <StatCard label="Overdue" value={<Money value={summary.overdue} currency={currency} />} />
                <StatCard
                    label="Invoiced"
                    value={<Money value={summary.invoiced} currency={currency} />}
                    hint={`After ${currency} ${summary.reductions} in discounts and scholarships`}
                />
                <StatCard
                    label="Paid"
                    value={<Money value={summary.paid} currency={currency} />}
                    hint={
                        summary.refundsAwaitingProvider !== '0.00'
                            ? `Net of completed refunds and reversals. ${currency} ${summary.refundsAwaitingProvider} in refunds awaits the provider.`
                            : 'Net of refunds and reversals'
                    }
                />
            </div>
            <TabList tabs={TABS} value={tab} onChange={setTab} label="Account sections" />
            <div className="mt-4">
                {tab === 'Statement' && <Statement student={student} statement={statement} period={period} currency={currency} />}
                {tab === 'Invoices' && (
                    <Panel title="Invoices">
                        <SimpleTable
                            rows={invoices}
                            empty={{ title: 'No invoices' }}
                            columns={[
                                {
                                    key: 'number',
                                    label: 'Invoice',
                                    render: (i) => (
                                        <Link href={`/school/finance/invoices/${i.id}`} className="font-medium hover:text-primary">
                                            {i.number}
                                        </Link>
                                    ),
                                },
                                { key: 'term', label: 'Period', render: (i) => `${i.kindLabel}${i.term ? ` · ${i.term}` : ''}` },
                                { key: 'class', label: 'Class' },
                                { key: 'dueDate', label: 'Due', render: (i) => formatDate(i.dueDate) },
                                {
                                    key: 'total',
                                    label: 'Total',
                                    align: 'right',
                                    render: (i) => <Money value={i.total} currency={currency} />,
                                },
                                {
                                    key: 'balance',
                                    label: 'Balance',
                                    align: 'right',
                                    render: (i) => <Money value={i.balance} currency={currency} />,
                                },
                                { key: 'status', label: 'Status', render: (i) => <StatusBadge value={i.status} /> },
                            ]}
                        />
                    </Panel>
                )}
                {tab === 'Payments' && (
                    <Panel title="Payments">
                        <SimpleTable
                            rows={payments}
                            empty={{ title: 'No payments' }}
                            columns={[
                                {
                                    key: 'receipt',
                                    label: 'Receipt',
                                    render: (p) => (
                                        <Link href={`/school/finance/payments/${p.id}`} className="font-medium hover:text-primary">
                                            {p.receipt}
                                        </Link>
                                    ),
                                },
                                { key: 'date', label: 'Date', render: (p) => formatDate(p.date) },
                                { key: 'method', label: 'Method' },
                                {
                                    key: 'amount',
                                    label: 'Amount',
                                    align: 'right',
                                    render: (p) => <Money value={p.amount} currency={currency} />,
                                },
                                {
                                    key: 'refunded',
                                    label: 'Refunded',
                                    align: 'right',
                                    render: (p) => <Money value={p.refunded} currency={currency} />,
                                },
                                { key: 'status', label: 'Status', render: (p) => <StatusBadge value={p.status} /> },
                            ]}
                        />
                    </Panel>
                )}
                {tab === 'Discounts and scholarships' && (
                    <Panel title="Discounts and scholarships">
                        <SimpleTable
                            rows={reductions}
                            empty={{ title: 'None', description: 'Discounts and scholarship awards for this student appear here.' }}
                            columns={[
                                {
                                    key: 'name',
                                    label: 'Name',
                                    render: (r) =>
                                        r.link ? (
                                            <Link href={r.link} className="font-medium hover:text-primary">
                                                {r.name}
                                            </Link>
                                        ) : (
                                            r.name
                                        ),
                                },
                                { key: 'type', label: 'Type', render: (r) => (r.type === 'discount' ? 'Discount' : 'Scholarship') },
                                { key: 'value', label: 'Value' },
                                { key: 'period', label: 'Period' },
                                { key: 'status', label: 'Status', render: (r) => <StatusBadge value={r.status} /> },
                            ]}
                        />
                    </Panel>
                )}
                {tab === 'Purchases' && (
                    <Panel title="Purchases from the school store">
                        <SimpleTable
                            rows={purchases}
                            empty={{ title: 'No purchases' }}
                            columns={[
                                {
                                    key: 'reference',
                                    label: 'Sale',
                                    render: (s) => (
                                        <Link href={`/school/inventory/sales/${s.id}`} className="font-medium hover:text-primary">
                                            {s.reference}
                                        </Link>
                                    ),
                                },
                                { key: 'date', label: 'Date', render: (s) => formatDate(s.date) },
                                { key: 'units', label: 'Items', align: 'right' },
                                {
                                    key: 'total',
                                    label: 'Total',
                                    align: 'right',
                                    render: (s) => <Money value={s.total} currency={currency} />,
                                },
                                { key: 'status', label: 'Status', render: (s) => <StatusBadge value={s.status} /> },
                            ]}
                        />
                    </Panel>
                )}
            </div>
        </>
    );
}
