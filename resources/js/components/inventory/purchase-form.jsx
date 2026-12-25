import { Link, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';

import { rowErrors, SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { lineTotal, Money, sumAmounts } from '@/components/finance/shared';
import { InputError } from '@/components/shared/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

const LINE = { inventory_item_id: '', quantity: '1', unit_cost: '' };

/** A purchase order: supplier and lines. Saving keeps it as a draft; stock is added only when it is received. */
export function PurchaseForm({ initial, options, today, currency, url, method = 'post', cancelHref, submitLabel }) {
    const form = useForm({
        supplier_id: '',
        purchase_date: today,
        supplier_invoice_number: '',
        notes: '',
        items: [{ ...LINE }],
        ...initial,
    });
    const setLine = (index, changes) =>
        form.setData(
            'items',
            form.data.items.map((line, i) => (i === index ? { ...line, ...changes } : line)),
        );
    const chooseItem = (index, value) => {
        const item = options.items.find((i) => i.value === value);
        const line = form.data.items[index];
        setLine(index, { inventory_item_id: value, unit_cost: line.unit_cost || item?.cost || '' });
    };
    const total = sumAmounts(form.data.items.map((line) => lineTotal(line.quantity, line.unit_cost)));
    const submit = (event) => {
        event.preventDefault();
        form[method](url);
    };

    return (
        <form onSubmit={submit} className="panel space-y-5">
            <div className="grid gap-4 md:grid-cols-3">
                <SelectField
                    id="supplier"
                    label="Supplier"
                    placeholder="Not recorded"
                    options={options.suppliers}
                    value={form.data.supplier_id}
                    onChange={(v) => form.setData('supplier_id', v)}
                    error={form.errors.supplier_id}
                />
                <TextField
                    id="purchase_date"
                    label="Purchase date"
                    type="date"
                    required
                    max={today}
                    value={form.data.purchase_date}
                    onChange={(v) => form.setData('purchase_date', v)}
                    error={form.errors.purchase_date}
                />
                <TextField
                    id="supplier_invoice_number"
                    label="Supplier invoice number"
                    optional
                    maxLength={60}
                    value={form.data.supplier_invoice_number}
                    onChange={(v) => form.setData('supplier_invoice_number', v)}
                    error={form.errors.supplier_invoice_number}
                />
            </div>

            <div className="table-wrap">
                <table className="data-table">
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th className="text-right">Quantity</th>
                            <th className="text-right">Unit cost ({currency})</th>
                            <th className="text-right">Line total</th>
                            <th />
                        </tr>
                    </thead>
                    <tbody>
                        {form.data.items.map((line, index) => {
                            const errors = rowErrors(form.errors, 'items', index);

                            return (
                                <tr key={index}>
                                    <td className="min-w-56">
                                        <select
                                            className="field"
                                            aria-label={`Item on line ${index + 1}`}
                                            value={line.inventory_item_id}
                                            onChange={(e) => chooseItem(index, e.target.value)}
                                        >
                                            <option value="">Choose an item</option>
                                            {options.items.map((item) => (
                                                <option key={item.value} value={item.value}>
                                                    {item.label}
                                                </option>
                                            ))}
                                        </select>
                                        <InputError message={errors.inventory_item_id} />
                                    </td>
                                    <td className="text-right">
                                        <Input
                                            type="number"
                                            min={1}
                                            className="ml-auto !w-24 text-right"
                                            aria-label={`Quantity on line ${index + 1}`}
                                            value={line.quantity}
                                            onChange={(e) => setLine(index, { quantity: e.target.value })}
                                        />
                                        <InputError message={errors.quantity} />
                                    </td>
                                    <td className="text-right">
                                        <Input
                                            inputMode="decimal"
                                            className="ml-auto !w-28 text-right"
                                            aria-label={`Unit cost on line ${index + 1}`}
                                            value={line.unit_cost}
                                            onChange={(e) => setLine(index, { unit_cost: e.target.value })}
                                        />
                                        <InputError message={errors.unit_cost} />
                                    </td>
                                    <td className="text-right">
                                        <Money value={lineTotal(line.quantity, line.unit_cost)} currency={currency} />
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
                    <tfoot>
                        <tr>
                            <td colSpan={3} className="text-right font-medium">
                                Total
                            </td>
                            <td className="text-right font-semibold">
                                <Money value={total} currency={currency} />
                            </td>
                            <td />
                        </tr>
                    </tfoot>
                </table>
            </div>
            <InputError message={form.errors.items} />
            {options.items.length === 0 && (
                <p className="text-xs text-muted-foreground">Add items to the catalogue before recording a purchase.</p>
            )}
            <Button type="button" variant="outline" size="sm" onClick={() => form.setData('items', [...form.data.items, { ...LINE }])}>
                <Plus className="size-4" /> Add line
            </Button>

            <TextareaField
                id="notes"
                label="Notes"
                optional
                maxLength={1000}
                rows={2}
                value={form.data.notes}
                onChange={(v) => form.setData('notes', v)}
                error={form.errors.notes}
            />
            <div className="flex gap-2">
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : submitLabel}
                </Button>
                <Button asChild variant="outline">
                    <Link href={cancelHref}>Cancel</Link>
                </Button>
            </div>
        </form>
    );
}
