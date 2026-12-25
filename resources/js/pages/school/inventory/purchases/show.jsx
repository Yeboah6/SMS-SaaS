import { Head, Link, useForm } from '@inertiajs/react';
import { PackageCheck, Pencil } from 'lucide-react';

import { SelectField, Toggle } from '@/components/forms/fields';
import { AttachmentsPanel } from '@/components/finance/attachments-panel';
import { ActionButton, Money, SimpleTable } from '@/components/finance/shared';
import { FormDialog } from '@/components/people/form-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

function ReceiveDialog({ purchase, canRecordExpense, expenseOptions }) {
    const offerExpense = canRecordExpense && expenseOptions;
    const form = useForm({
        record_expense: false,
        expense_category_id: expenseOptions?.categories[0]?.value ?? '',
        school_payment_method_id: '',
    });

    return (
        <FormDialog
            trigger={
                <Button>
                    <PackageCheck className="size-4" /> Receive
                </Button>
            }
            title={`Receive ${purchase.reference}?`}
            description={`Adds ${purchase.units} units to stock and updates each item's average cost. A received purchase cannot be changed.`}
            submitLabel="Receive stock"
            processing={form.processing}
            onSubmit={(close) => {
                form.transform((data) => (data.record_expense ? data : { record_expense: false }));
                form.post(`/school/inventory/purchases/${purchase.id}/receive`, { preserveScroll: true, onSuccess: close });
            }}
        >
            {offerExpense ? (
                <>
                    <Toggle
                        id="record_expense"
                        label="Record it as an expense"
                        description="Creates an expense for the purchase total. It still needs approval like any other expense."
                        checked={form.data.record_expense}
                        onChange={(v) => form.setData('record_expense', v)}
                        error={form.errors.record_expense}
                    />
                    {form.data.record_expense && (
                        <>
                            <SelectField
                                id="expense_category"
                                label="Expense category"
                                options={expenseOptions.categories}
                                value={form.data.expense_category_id}
                                onChange={(v) => form.setData('expense_category_id', v)}
                                error={form.errors.expense_category_id}
                            />
                            <SelectField
                                id="expense_method"
                                label="Paid by"
                                placeholder="Not recorded"
                                options={expenseOptions.methods}
                                value={form.data.school_payment_method_id}
                                onChange={(v) => form.setData('school_payment_method_id', v)}
                                error={form.errors.school_payment_method_id}
                            />
                        </>
                    )}
                </>
            ) : (
                <p className="text-xs text-muted-foreground">
                    Recording the cost as an expense needs the expense permission; finance staff can record it separately.
                </p>
            )}
        </FormDialog>
    );
}

export default function Purchase({ purchase, can, expenseOptions }) {
    const base = `/school/inventory/purchases/${purchase.id}`;
    const currency = purchase.currency;

    return (
        <>
            <Head title={`Purchase ${purchase.reference}`} />
            <PageHeader
                title={`Purchase ${purchase.reference}`}
                description={purchase.supplierName ?? 'No supplier recorded'}
                breadcrumbs={[
                    { title: 'Inventory', href: '/school/inventory/items' },
                    { title: 'Purchases', href: '/school/inventory/purchases' },
                    { title: purchase.reference },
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
                        {can.cancel && (
                            <ActionButton
                                url={`${base}/cancel`}
                                label="Cancel purchase"
                                size="default"
                                destructive
                                title={`Cancel ${purchase.reference}?`}
                                description="The draft stays on record as cancelled. No stock is added. Say why."
                            />
                        )}
                        {can.receive && (
                            <ReceiveDialog purchase={purchase} canRecordExpense={can.recordExpense} expenseOptions={expenseOptions} />
                        )}
                    </>
                }
            />
            <div className="grid gap-4 lg:grid-cols-3">
                <div className="space-y-4">
                    <Panel title="Purchase" actions={<StatusBadge value={purchase.status} />}>
                        <Row label="Date">{formatDate(purchase.date)}</Row>
                        <Row label="Supplier">
                            {purchase.supplier ? (
                                <Link href={`/school/suppliers/${purchase.supplier.id}`} className="text-primary hover:underline">
                                    {purchase.supplier.name}
                                </Link>
                            ) : (
                                '—'
                            )}
                        </Row>
                        <Row label="Supplier invoice">{purchase.supplierInvoice ?? '—'}</Row>
                        <Row label="Total">
                            <Money value={purchase.total} currency={currency} />
                        </Row>
                        <Row label="Recorded by">{purchase.recordedBy ?? '—'}</Row>
                        {purchase.receivedAt && (
                            <Row label="Received">
                                {formatDate(purchase.receivedAt, true)} · {purchase.receivedBy ?? '—'}
                            </Row>
                        )}
                        {purchase.expense && (
                            <Row label="Expense">
                                <Link href={`/school/finance/expenses/${purchase.expense.id}`} className="text-primary hover:underline">
                                    {purchase.expense.reference}
                                </Link>{' '}
                                <StatusBadge value={purchase.expense.status} />
                            </Row>
                        )}
                        {purchase.notes && <p className="mt-3 text-xs text-muted-foreground">{purchase.notes}</p>}
                        {purchase.cancelledAt && (
                            <p className="mt-3 text-xs text-destructive">
                                Cancelled {formatDate(purchase.cancelledAt, true)} by {purchase.cancelledBy ?? '—'}:{' '}
                                {purchase.cancellationReason}
                            </p>
                        )}
                    </Panel>
                </div>
                <div className="space-y-4 lg:col-span-2">
                    <Panel title="Items">
                        <SimpleTable
                            rows={purchase.lines}
                            rowKey="_"
                            columns={[
                                {
                                    key: 'item',
                                    label: 'Item',
                                    render: (l) =>
                                        l.item ? (
                                            <Link href={`/school/inventory/items/${l.item.id}`} className="font-medium hover:text-primary">
                                                {l.item.name} <span className="text-xs text-muted-foreground">{l.item.sku}</span>
                                            </Link>
                                        ) : (
                                            '—'
                                        ),
                                },
                                { key: 'quantity', label: 'Quantity', align: 'right' },
                                {
                                    key: 'unitCost',
                                    label: 'Unit cost',
                                    align: 'right',
                                    render: (l) => <Money value={l.unitCost} currency={currency} />,
                                },
                                {
                                    key: 'total',
                                    label: 'Line total',
                                    align: 'right',
                                    render: (l) => <Money value={l.total} currency={currency} />,
                                },
                            ]}
                            footer={
                                <tr>
                                    <td colSpan={3} className="text-right font-medium">
                                        Total
                                    </td>
                                    <td className="text-right font-semibold">
                                        <Money value={purchase.total} currency={currency} />
                                    </td>
                                </tr>
                            }
                        />
                    </Panel>
                    <AttachmentsPanel attachments={purchase.attachments} uploadUrl={`${base}/attachments`} canAttach={can.attach} />
                </div>
            </div>
        </>
    );
}
