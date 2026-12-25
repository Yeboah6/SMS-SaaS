import { Head, Link, useForm } from '@inertiajs/react';

import { SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';

/**
 * A stock adjustment: damaged, lost, a correction after a physical count, items returned. It is recorded in the
 * stock ledger with the quantity before and after, the reason and who made it. Stock cannot go below zero.
 */
export default function AdjustStock({ items, types, preselect }) {
    const form = useForm({
        inventory_item_id: items.some((i) => i.value === preselect) ? preselect : '',
        type: types[0]?.value ?? '',
        direction: 'decrease',
        quantity: '',
        unit_cost: '',
        reason: '',
    });
    const item = items.find((i) => i.value === form.data.inventory_item_id);
    const type = types.find((t) => t.value === form.data.type);
    const direction = type?.direction === 1 ? 'increase' : type?.direction === -1 ? 'decrease' : form.data.direction;
    const quantity = Number.parseInt(form.data.quantity, 10);
    const after = item && Number.isFinite(quantity) ? item.quantity + (direction === 'increase' ? quantity : -quantity) : null;

    const submit = (event) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, direction, unit_cost: direction === 'increase' ? data.unit_cost : '' }));
        form.post('/school/inventory/adjustments');
    };

    return (
        <>
            <Head title="Adjust stock" />
            <PageHeader
                title="Adjust stock"
                description="For stock that is damaged, lost, found in a count or returned. Purchases and sales change stock on their own."
                breadcrumbs={[
                    { title: 'Inventory', href: '/school/inventory/items' },
                    { title: 'Stock movements', href: '/school/inventory/movements' },
                    { title: 'Adjust' },
                ]}
            />
            <form onSubmit={submit} className="panel max-w-2xl space-y-5">
                <SelectField
                    id="item"
                    label="Item"
                    placeholder="Choose an item"
                    options={items}
                    value={form.data.inventory_item_id}
                    onChange={(v) => form.setData('inventory_item_id', v)}
                    error={form.errors.inventory_item_id}
                />
                <div className="grid gap-4 md:grid-cols-2">
                    <SelectField
                        id="type"
                        label="Reason type"
                        options={types}
                        value={form.data.type}
                        onChange={(v) => form.setData('type', v)}
                        error={form.errors.type}
                    />
                    {type?.direction === 0 ? (
                        <SelectField
                            id="direction"
                            label="Change"
                            options={[
                                { value: 'decrease', label: 'Remove stock' },
                                { value: 'increase', label: 'Add stock' },
                            ]}
                            value={form.data.direction}
                            onChange={(v) => form.setData('direction', v)}
                            error={form.errors.direction}
                        />
                    ) : (
                        <div className="space-y-2 text-sm">
                            <p className="font-medium">Change</p>
                            <p className="text-muted-foreground">{direction === 'increase' ? 'Adds stock' : 'Removes stock'}</p>
                        </div>
                    )}
                    <TextField
                        id="quantity"
                        label="Quantity"
                        required
                        type="number"
                        min={1}
                        value={form.data.quantity}
                        onChange={(v) => form.setData('quantity', v)}
                        error={form.errors.quantity}
                    />
                    {direction === 'increase' && (
                        <TextField
                            id="unit_cost"
                            label="Unit cost"
                            optional
                            inputMode="decimal"
                            value={form.data.unit_cost}
                            onChange={(v) => form.setData('unit_cost', v)}
                            error={form.errors.unit_cost}
                            hint={
                                item
                                    ? `Leave empty to use the current average cost (${item.averageCost}).`
                                    : 'Leave empty to use the current average cost.'
                            }
                        />
                    )}
                </div>
                {item && (
                    <p className={`text-sm ${after !== null && after < 0 ? 'text-destructive' : 'text-muted-foreground'}`}>
                        On hand now: {item.quantity} {item.unit}
                        {after !== null && ` · after this: ${after}${after < 0 ? ' (not enough stock)' : ''}`}
                    </p>
                )}
                <TextareaField
                    id="reason"
                    label="Reason"
                    maxLength={500}
                    rows={3}
                    value={form.data.reason}
                    onChange={(v) => form.setData('reason', v)}
                    error={form.errors.reason}
                    hint="Kept in the stock ledger and the audit log."
                />
                <div className="flex gap-2">
                    <Button type="submit" disabled={form.processing || (after !== null && after < 0)}>
                        {form.processing ? 'Saving…' : 'Record adjustment'}
                    </Button>
                    <Button asChild variant="outline">
                        <Link href="/school/inventory/movements">Cancel</Link>
                    </Button>
                </div>
            </form>
        </>
    );
}
