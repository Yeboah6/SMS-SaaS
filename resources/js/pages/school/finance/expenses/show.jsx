import { Head, Link } from '@inertiajs/react';
import { Pencil } from 'lucide-react';

import { AttachmentsPanel } from '@/components/finance/attachments-panel';
import { ActionButton, DecisionButtons, IndependenceNote, Money } from '@/components/finance/shared';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

export default function Expense({ expense, can, independence }) {
    const base = `/school/finance/expenses/${expense.id}`;

    return (
        <>
            <Head title={`Expense ${expense.reference}`} />
            <PageHeader
                title={`Expense ${expense.reference}`}
                description={expense.description}
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Expenses', href: '/school/finance/expenses' },
                    { title: expense.reference },
                ]}
                actions={
                    <>
                        {can.edit && (
                            <Button asChild variant="outline">
                                <Link href={`${base}/edit`}>
                                    <Pencil className="size-4" /> Edit
                                </Link>
                            </Button>
                        )}
                        {can.decide && <DecisionButtons base={base} noun="expense" />}
                        {can.void && (
                            <ActionButton
                                url={`${base}/void`}
                                label="Void"
                                size="default"
                                destructive
                                title={`Void expense ${expense.reference}?`}
                                description="It stays on record as void and stops counting in reports. Say why."
                            />
                        )}
                    </>
                }
            />
            <div className="grid gap-4 lg:grid-cols-3">
                <Panel title="Expense" actions={<StatusBadge value={expense.status} />}>
                    <Row label="Amount">
                        <Money value={expense.amount} currency={expense.currency} />
                    </Row>
                    <Row label="Date">{formatDate(expense.date)}</Row>
                    <Row label="Category">{expense.category ?? '—'}</Row>
                    <Row label="Period">{expense.period ?? '—'}</Row>
                    <Row label="Paid by">{expense.method ?? '—'}</Row>
                    <Row label="Reference">{expense.transactionReference ?? '—'}</Row>
                    <Row label="Supplier">
                        {expense.supplier ? (
                            <Link href={`/school/suppliers/${expense.supplier.id}`} className="text-primary hover:underline">
                                {expense.supplier.name}
                            </Link>
                        ) : (
                            '—'
                        )}
                    </Row>
                    <Row label="Payee">{expense.payee ?? '—'}</Row>
                    {expense.purchase && (
                        <Row label="Stock purchase">
                            <Link href={`/school/inventory/purchases/${expense.purchase.id}`} className="text-primary hover:underline">
                                {expense.purchase.reference}
                            </Link>
                        </Row>
                    )}
                    {expense.notes && <p className="mt-3 text-xs text-muted-foreground">{expense.notes}</p>}
                </Panel>
                <div className="space-y-4 lg:col-span-2">
                    <Panel title="History">
                        <Row label="Recorded by">{expense.recordedBy ?? '—'}</Row>
                        <Row label="Recorded">{formatDate(expense.recordedAt, true)}</Row>
                        <Row label="Decided by">{expense.decidedBy ?? '—'}</Row>
                        <Row label="Decided">{expense.decidedAt ? formatDate(expense.decidedAt, true) : '—'}</Row>
                        {expense.decisionNote && <p className="mt-3 text-xs">Decision note: {expense.decisionNote}</p>}
                        {expense.voidedAt && (
                            <p className="mt-3 text-xs text-destructive">
                                Voided {formatDate(expense.voidedAt, true)} by {expense.voidedBy ?? '—'}: {expense.voidReason}
                            </p>
                        )}
                        {expense.status === 'pending' && !can.decide && <IndependenceNote conflict={independence} noun="expense" />}
                    </Panel>
                    <AttachmentsPanel attachments={expense.attachments} uploadUrl={`${base}/attachments`} canAttach={can.attach} />
                </div>
            </div>
        </>
    );
}
