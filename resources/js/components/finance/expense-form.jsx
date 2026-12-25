import { Link, useForm } from '@inertiajs/react';

import { SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { Button } from '@/components/ui/button';

const EMPTY = {
    expense_category_id: '',
    description: '',
    amount: '',
    expense_date: '',
    academic_term_id: '',
    school_payment_method_id: '',
    transaction_reference: '',
    supplier_id: '',
    payee: '',
    notes: '',
};

/** Create and edit form for an expense. An expense can be changed only while it waits for approval. */
export function ExpenseForm({ initial, options, today, currency, url, method = 'post', cancelHref, submitLabel }) {
    const form = useForm({ ...EMPTY, expense_date: today, expense_category_id: options.categories[0]?.value ?? '', ...initial });
    const submit = (event) => {
        event.preventDefault();
        form[method](url);
    };

    return (
        <form onSubmit={submit} className="panel max-w-3xl space-y-5">
            <TextField
                id="description"
                label="Description"
                required
                maxLength={255}
                value={form.data.description}
                onChange={(v) => form.setData('description', v)}
                error={form.errors.description}
            />
            <div className="grid gap-4 md:grid-cols-2">
                <SelectField
                    id="expense_category_id"
                    label="Category"
                    placeholder={options.categories.length === 0 ? 'No categories yet' : undefined}
                    options={options.categories}
                    value={form.data.expense_category_id}
                    onChange={(v) => form.setData('expense_category_id', v)}
                    error={form.errors.expense_category_id}
                    hint={options.categories.length === 0 ? 'Add expense categories first.' : undefined}
                />
                <TextField
                    id="amount"
                    label={`Amount (${currency})`}
                    required
                    inputMode="decimal"
                    placeholder="0.00"
                    value={form.data.amount}
                    onChange={(v) => form.setData('amount', v)}
                    error={form.errors.amount}
                />
                <TextField
                    id="expense_date"
                    label="Date"
                    type="date"
                    required
                    max={today}
                    value={form.data.expense_date}
                    onChange={(v) => form.setData('expense_date', v)}
                    error={form.errors.expense_date}
                />
                <SelectField
                    id="academic_term_id"
                    label="Term"
                    placeholder="Worked out from the date"
                    options={options.terms}
                    value={form.data.academic_term_id}
                    onChange={(v) => form.setData('academic_term_id', v)}
                    error={form.errors.academic_term_id}
                />
                <SelectField
                    id="school_payment_method_id"
                    label="Paid by"
                    placeholder="Not recorded"
                    options={options.methods}
                    value={form.data.school_payment_method_id}
                    onChange={(v) => form.setData('school_payment_method_id', v)}
                    error={form.errors.school_payment_method_id}
                />
                <TextField
                    id="transaction_reference"
                    label="Transaction reference"
                    optional
                    maxLength={100}
                    value={form.data.transaction_reference}
                    onChange={(v) => form.setData('transaction_reference', v)}
                    error={form.errors.transaction_reference}
                />
                <SelectField
                    id="supplier_id"
                    label="Supplier"
                    placeholder="None"
                    options={options.suppliers}
                    value={form.data.supplier_id}
                    onChange={(v) => form.setData('supplier_id', v)}
                    error={form.errors.supplier_id}
                />
                <TextField
                    id="payee"
                    label="Payee"
                    optional
                    maxLength={150}
                    value={form.data.payee}
                    onChange={(v) => form.setData('payee', v)}
                    error={form.errors.payee}
                    hint="If the money did not go to a listed supplier."
                />
            </div>
            <TextareaField
                id="notes"
                label="Notes"
                optional
                maxLength={1000}
                rows={3}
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
