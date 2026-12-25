import { Head, Link } from '@inertiajs/react';
import { Pencil } from 'lucide-react';

import { ActionButton, DecisionButtons, IndependenceNote, reductionLabel, StudentCell } from '@/components/finance/shared';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

export default function Discount({ discount, can, independence, currency }) {
    const base = `/school/finance/discounts/${discount.id}`;

    return (
        <>
            <Head title={discount.name} />
            <PageHeader
                title={discount.name}
                description={reductionLabel(discount.type, discount.value, currency)}
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Discounts', href: '/school/finance/discounts' },
                    { title: discount.name },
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
                        {can.decide && <DecisionButtons base={base} noun="discount" />}
                        {can.revoke && (
                            <ActionButton
                                url={`${base}/revoke`}
                                label="Revoke"
                                size="default"
                                destructive
                                field="note"
                                title="Revoke this discount?"
                                description="It stops applying to invoices generated from now on. Invoices already issued keep it."
                            />
                        )}
                    </>
                }
            />
            <div className="grid gap-4 lg:grid-cols-2">
                <Panel title="Discount" actions={<StatusBadge value={discount.status} />}>
                    <Row label="For">
                        {discount.student ? <StudentCell student={discount.student} /> : `${discount.class} (whole class)`}
                    </Row>
                    <Row label="Value">{reductionLabel(discount.type, discount.value, currency)}</Row>
                    <Row label="Fees">{discount.category ?? 'All fees'}</Row>
                    <Row label="Period">
                        {discount.term ?? 'Whole year'} · {discount.year}
                    </Row>
                    <Row label="Applied on">
                        {discount.applied} invoice line{discount.applied === 1 ? '' : 's'}
                    </Row>
                </Panel>
                <Panel title="Request and decision">
                    <Row label="Requested by">{discount.requestedBy ?? '—'}</Row>
                    <Row label="Requested">{formatDate(discount.requestedAt, true)}</Row>
                    <Row label="Decided by">{discount.decidedBy ?? '—'}</Row>
                    <Row label="Decided">{discount.decidedAt ? formatDate(discount.decidedAt, true) : '—'}</Row>
                    <div className="mt-3 space-y-2 text-sm">
                        <p>
                            <span className="text-muted-foreground">Reason: </span>
                            {discount.reason}
                        </p>
                        {discount.decisionNote && (
                            <p>
                                <span className="text-muted-foreground">Decision note: </span>
                                {discount.decisionNote}
                            </p>
                        )}
                    </div>
                    {discount.status === 'pending' && !can.decide && <IndependenceNote conflict={independence} noun="discount" />}
                </Panel>
            </div>
        </>
    );
}
