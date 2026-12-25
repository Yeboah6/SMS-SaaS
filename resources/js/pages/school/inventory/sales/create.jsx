import { Head, Link, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';

import { rowErrors, SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { fromCents, lineTotal, Money, sumAmounts, toCents } from '@/components/finance/shared';
import { StudentPicker } from '@/components/finance/student-picker';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

/**
 * Sells items to a student at their catalogue prices. The server checks stock again under a lock, so two people
 * selling the last copy at once cannot both succeed. The sale is invoiced to the student's account and, when paid,
 * receipted like any other payment.
 */
export default function NewSale({ student: initialStudent, items, methods, allowCredit, canDiscount, preselect, today, currency }) {
    const [student, setStudent] = useState(initialStudent);
    const form = useForm({
        student_id: initialStudent?.id ?? '',
        sale_date: today,
        items: [{ inventory_item_id: items.some((i) => i.value === preselect) ? preselect : '', quantity: '1' }],
        discount_amount: '',
        payment: 'paid',
        amount_paid: '',
        school_payment_method_id: methods[0]?.value ?? '',
        transaction_reference: '',
        notes: '',
    });
    const find = (id) => items.find((i) => i.value === id);
    const setLine = (index, changes) =>
        form.setData(
            'items',
            form.data.items.map((line, i) => (i === index ? { ...line, ...changes } : line)),
        );
    const subtotal = sumAmounts(form.data.items.map((line) => lineTotal(line.quantity, find(line.inventory_item_id)?.price ?? '0')));
    const total = fromCents(Math.max(0, toCents(subtotal) - toCents(form.data.discount_amount)));
    const credit = form.data.payment === 'credit';
    const takesMoney = !credit || toCents(form.data.amount_paid) > 0;
    const method = methods.find((m) => m.value === form.data.school_payment_method_id);

    const submit = (event) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            amount_paid: credit ? data.amount_paid : '',
            school_payment_method_id: takesMoney ? data.school_payment_method_id : '',
            transaction_reference: takesMoney ? data.transaction_reference : '',
            discount_amount: canDiscount ? data.discount_amount : '',
        }));
        form.post('/school/inventory/sales');
    };

    return (
        <>
            <Head title="New sale" />
            <PageHeader
                title="New sale"
                description="Items sold to a student at the catalogue price. The sale appears on the student's account."
                breadcrumbs={[
                    { title: 'Inventory', href: '/school/inventory/items' },
                    { title: 'Sales', href: '/school/inventory/sales' },
                    { title: 'New' },
                ]}
            />
            <form onSubmit={submit} className="grid gap-4 lg:grid-cols-3">
                <div className="space-y-4">
                    <div className="panel space-y-4">
                        <StudentPicker
                            value={student}
                            onChange={(s) => {
                                setStudent(s);
                                form.setData('student_id', s?.id ?? '');
                            }}
                            error={form.errors.student_id}
                        />
                        <TextField
                            id="sale_date"
                            label="Date"
                            type="date"
                            required
                            max={today}
                            value={form.data.sale_date}
                            onChange={(v) => form.setData('sale_date', v)}
                            error={form.errors.sale_date}
                        />
                    </div>
                </div>
                <div className="panel space-y-5 lg:col-span-2">
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Item</th>
                                    <th className="text-right">In stock</th>
                                    <th className="text-right">Quantity</th>
                                    <th className="text-right">Price</th>
                                    <th className="text-right">Total</th>
                                    <th />
                                </tr>
                            </thead>
                            <tbody>
                                {form.data.items.map((line, index) => {
                                    const item = find(line.inventory_item_id);
                                    const errors = rowErrors(form.errors, 'items', index);
                                    const over = item && Number.parseInt(line.quantity, 10) > item.quantity;

                                    return (
                                        <tr key={index}>
                                            <td className="min-w-56">
                                                <select
                                                    className="field"
                                                    aria-label={`Item on line ${index + 1}`}
                                                    value={line.inventory_item_id}
                                                    onChange={(e) => setLine(index, { inventory_item_id: e.target.value })}
                                                >
                                                    <option value="">Choose an item</option>
                                                    {items.map((option) => (
                                                        <option key={option.value} value={option.value} disabled={option.quantity === 0}>
                                                            {option.label}
                                                            {option.quantity === 0 ? ' (out of stock)' : ''}
                                                        </option>
                                                    ))}
                                                </select>
                                                <InputError message={errors.inventory_item_id} />
                                            </td>
                                            <td className="text-right tabular-nums text-xs">
                                                {item ? `${item.quantity} ${item.unit}` : '—'}
                                            </td>
                                            <td className="text-right">
                                                <Input
                                                    type="number"
                                                    min={1}
                                                    max={item?.quantity}
                                                    className="ml-auto !w-20 text-right"
                                                    aria-label={`Quantity on line ${index + 1}`}
                                                    aria-invalid={over || undefined}
                                                    value={line.quantity}
                                                    onChange={(e) => setLine(index, { quantity: e.target.value })}
                                                />
                                                <InputError message={errors.quantity ?? (over ? 'More than in stock' : undefined)} />
                                            </td>
                                            <td className="text-right">{item ? <Money value={item.price} currency={currency} /> : '—'}</td>
                                            <td className="text-right">
                                                <Money value={lineTotal(line.quantity, item?.price ?? '0')} currency={currency} />
                                            </td>
                                            <td className="text-right">
                                                {form.data.items.length > 1 && (
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        aria-label={`Remove line ${index + 1}`}
                                                        onClick={() =>
                                                            form.setData(
                                                                'items',
                                                                form.data.items.filter((_, i) => i !== index),
                                                            )
                                                        }
                                                    >
                                                        <Trash2 className="size-4" />
                                                    </Button>
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    <InputError message={form.errors.items} />
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => form.setData('items', [...form.data.items, { inventory_item_id: '', quantity: '1' }])}
                    >
                        <Plus className="size-4" /> Add item
                    </Button>

                    <div className="grid gap-4 md:grid-cols-2">
                        <div className="space-y-1 text-sm">
                            <p>
                                Subtotal: <Money value={subtotal} currency={currency} />
                            </p>
                            <p className="text-base font-semibold">
                                Total: <Money value={total} currency={currency} />
                            </p>
                        </div>
                        {canDiscount && (
                            <TextField
                                id="discount"
                                label={`Discount (${currency})`}
                                optional
                                inputMode="decimal"
                                value={form.data.discount_amount}
                                onChange={(v) => form.setData('discount_amount', v)}
                                error={form.errors.discount_amount}
                            />
                        )}
                    </div>

                    <fieldset className="space-y-3">
                        <legend className="text-sm font-medium">Payment</legend>
                        <div className="flex flex-wrap gap-4 text-sm">
                            <label className="inline-flex items-center gap-2">
                                <input
                                    type="radio"
                                    name="payment"
                                    className="accent-[var(--primary)]"
                                    checked={!credit}
                                    onChange={() => form.setData('payment', 'paid')}
                                />
                                Paid in full now
                            </label>
                            {allowCredit && (
                                <label className="inline-flex items-center gap-2">
                                    <input
                                        type="radio"
                                        name="payment"
                                        className="accent-[var(--primary)]"
                                        checked={credit}
                                        onChange={() => form.setData('payment', 'credit')}
                                    />
                                    On the student&apos;s account (credit)
                                </label>
                            )}
                        </div>
                        <InputError message={form.errors.payment} />
                        <div className="grid gap-4 md:grid-cols-2">
                            {credit && (
                                <TextField
                                    id="amount_paid"
                                    label="Paid now"
                                    optional
                                    inputMode="decimal"
                                    value={form.data.amount_paid}
                                    onChange={(v) => form.setData('amount_paid', v)}
                                    error={form.errors.amount_paid}
                                    hint="The rest stays on the student's account."
                                />
                            )}
                            {takesMoney && (
                                <>
                                    <SelectField
                                        id="method"
                                        label="Method"
                                        options={methods}
                                        value={form.data.school_payment_method_id}
                                        onChange={(v) => form.setData('school_payment_method_id', v)}
                                        error={form.errors.school_payment_method_id}
                                    />
                                    <TextField
                                        id="reference"
                                        label="Transaction reference"
                                        optional={!method?.requiresReference}
                                        maxLength={100}
                                        value={form.data.transaction_reference}
                                        onChange={(v) => form.setData('transaction_reference', v)}
                                        error={form.errors.transaction_reference}
                                    />
                                </>
                            )}
                        </div>
                    </fieldset>
                    <TextareaField
                        id="notes"
                        label="Notes"
                        optional
                        maxLength={500}
                        rows={2}
                        value={form.data.notes}
                        onChange={(v) => form.setData('notes', v)}
                        error={form.errors.notes}
                    />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing || !student}>
                            {form.processing ? 'Recording…' : 'Complete sale'}
                        </Button>
                        <Button asChild variant="outline">
                            <Link href="/school/inventory/sales">Cancel</Link>
                        </Button>
                    </div>
                </div>
            </form>
        </>
    );
}
