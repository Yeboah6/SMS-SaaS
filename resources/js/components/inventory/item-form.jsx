import { Link, useForm } from '@inertiajs/react';

import { Field, SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { Button } from '@/components/ui/button';

const EMPTY = {
    inventory_category_id: '',
    name: '',
    sku: '',
    description: '',
    unit: 'piece',
    purchase_price: '',
    selling_price: '',
    minimum_stock: '0',
    reorder_level: '0',
    supplier_id: '',
    status: 'active',
};

/**
 * Item details. The quantity on hand is never edited here: it changes only through received purchases, sales and
 * stock adjustments, each recorded in the stock ledger. A new item may get an opening quantity (recorded as a
 * movement) when the user may adjust stock.
 */
export function ItemForm({
    initial,
    options,
    currency,
    url,
    editing = false,
    canSetOpening = false,
    hasImage = false,
    cancelHref,
    submitLabel,
}) {
    const form = useForm({
        ...EMPTY,
        inventory_category_id: options.categories[0]?.value ?? '',
        ...initial,
        image: null,
        ...(editing ? { _method: 'put' } : canSetOpening ? { opening_quantity: '' } : {}),
    });
    const submit = (event) => {
        event.preventDefault();
        form.post(url, { forceFormData: true });
    };

    return (
        <form onSubmit={submit} className="panel max-w-3xl space-y-5">
            <div className="grid gap-4 md:grid-cols-2">
                <TextField
                    id="name"
                    label="Name"
                    required
                    maxLength={150}
                    value={form.data.name}
                    onChange={(v) => form.setData('name', v)}
                    error={form.errors.name}
                />
                <TextField
                    id="sku"
                    label="Item code (SKU)"
                    required
                    maxLength={40}
                    value={form.data.sku}
                    onChange={(v) => form.setData('sku', v.toUpperCase())}
                    error={form.errors.sku}
                    hint="Letters, numbers, dots, dashes. Unique in the school."
                />
                <SelectField
                    id="category"
                    label="Category"
                    options={options.categories}
                    value={form.data.inventory_category_id}
                    onChange={(v) => form.setData('inventory_category_id', v)}
                    error={form.errors.inventory_category_id}
                />
                <TextField
                    id="unit"
                    label="Unit"
                    required
                    maxLength={30}
                    value={form.data.unit}
                    onChange={(v) => form.setData('unit', v)}
                    error={form.errors.unit}
                    hint="piece, pack, ream, copy…"
                />
                <TextField
                    id="purchase_price"
                    label={`Usual purchase price (${currency})`}
                    required
                    inputMode="decimal"
                    value={form.data.purchase_price}
                    onChange={(v) => form.setData('purchase_price', v)}
                    error={form.errors.purchase_price}
                />
                <TextField
                    id="selling_price"
                    label={`Selling price (${currency})`}
                    required
                    inputMode="decimal"
                    value={form.data.selling_price}
                    onChange={(v) => form.setData('selling_price', v)}
                    error={form.errors.selling_price}
                />
                <TextField
                    id="minimum_stock"
                    label="Minimum stock"
                    required
                    type="number"
                    min={0}
                    value={form.data.minimum_stock}
                    onChange={(v) => form.setData('minimum_stock', v)}
                    error={form.errors.minimum_stock}
                />
                <TextField
                    id="reorder_level"
                    label="Reorder level"
                    required
                    type="number"
                    min={0}
                    value={form.data.reorder_level}
                    onChange={(v) => form.setData('reorder_level', v)}
                    error={form.errors.reorder_level}
                    hint="Shown as low stock at or below this quantity."
                />
                <SelectField
                    id="supplier"
                    label="Usual supplier"
                    placeholder="None"
                    options={options.suppliers}
                    value={form.data.supplier_id}
                    onChange={(v) => form.setData('supplier_id', v)}
                    error={form.errors.supplier_id}
                />
                <SelectField
                    id="status"
                    label="Status"
                    options={options.statuses}
                    value={form.data.status}
                    onChange={(v) => form.setData('status', v)}
                    error={form.errors.status}
                />
                {!editing && canSetOpening && (
                    <TextField
                        id="opening_quantity"
                        label="Opening quantity"
                        optional
                        type="number"
                        min={0}
                        value={form.data.opening_quantity}
                        onChange={(v) => form.setData('opening_quantity', v)}
                        error={form.errors.opening_quantity}
                        hint="Stock already in the store, recorded as an opening stock movement at the purchase price."
                    />
                )}
                <Field
                    id="image"
                    label="Image"
                    optional
                    error={form.errors.image}
                    hint={
                        hasImage
                            ? 'Choose a file to replace the current image. JPG, PNG or WebP up to 2 MB.'
                            : 'JPG, PNG or WebP up to 2 MB.'
                    }
                >
                    <input
                        id="image"
                        type="file"
                        accept="image/jpeg,image/png,image/webp"
                        className="field"
                        onChange={(e) => form.setData('image', e.target.files?.[0] ?? null)}
                    />
                </Field>
            </div>
            <TextareaField
                id="description"
                label="Description"
                optional
                maxLength={500}
                rows={3}
                value={form.data.description}
                onChange={(v) => form.setData('description', v)}
                error={form.errors.description}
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
