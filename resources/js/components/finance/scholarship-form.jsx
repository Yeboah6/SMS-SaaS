import { Link, useForm } from '@inertiajs/react';

import { SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { Button } from '@/components/ui/button';

/** A scholarship scheme (what it covers). Students are awarded it separately, each award approved on its own. */
export function ScholarshipForm({ initial, options, currency, url, method = 'post', cancelHref, submitLabel }) {
    const form = useForm({
        name: '',
        sponsor: '',
        coverage_type: 'percentage',
        value: '',
        fee_category_id: '',
        description: '',
        status: 'active',
        ...initial,
    });
    const submit = (event) => {
        event.preventDefault();
        form[method](url);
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
                    id="sponsor"
                    label="Sponsor"
                    optional
                    maxLength={150}
                    value={form.data.sponsor}
                    onChange={(v) => form.setData('sponsor', v)}
                    error={form.errors.sponsor}
                />
                <SelectField
                    id="coverage_type"
                    label="Covers"
                    options={options.types}
                    value={form.data.coverage_type}
                    onChange={(v) => form.setData('coverage_type', v)}
                    error={form.errors.coverage_type}
                />
                <TextField
                    id="value"
                    label={form.data.coverage_type === 'percentage' ? 'Percentage' : `Amount (${currency})`}
                    required
                    inputMode="decimal"
                    value={form.data.value}
                    onChange={(v) => form.setData('value', v)}
                    error={form.errors.value}
                    hint="A scholarship never takes an invoice below zero."
                />
                <SelectField
                    id="fee_category_id"
                    label="Fee category"
                    placeholder="All fees"
                    options={options.categories}
                    value={form.data.fee_category_id}
                    onChange={(v) => form.setData('fee_category_id', v)}
                    error={form.errors.fee_category_id}
                />
                <SelectField
                    id="status"
                    label="Status"
                    options={options.statuses}
                    value={form.data.status}
                    onChange={(v) => form.setData('status', v)}
                    error={form.errors.status}
                />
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
