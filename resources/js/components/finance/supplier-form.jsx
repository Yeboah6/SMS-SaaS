import { Link, useForm } from '@inertiajs/react';

import { SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { Button } from '@/components/ui/button';

/** Suppliers are deactivated rather than deleted, so purchase and expense history keeps them. */
export function SupplierForm({ initial, statuses, url, method = 'post', cancelHref, submitLabel }) {
    const form = useForm({ name: '', contact_person: '', phone: '', email: '', address: '', notes: '', status: 'active', ...initial });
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
                    id="contact_person"
                    label="Contact person"
                    optional
                    maxLength={150}
                    value={form.data.contact_person}
                    onChange={(v) => form.setData('contact_person', v)}
                    error={form.errors.contact_person}
                />
                <TextField
                    id="phone"
                    label="Phone"
                    optional
                    type="tel"
                    maxLength={32}
                    value={form.data.phone}
                    onChange={(v) => form.setData('phone', v)}
                    error={form.errors.phone}
                />
                <TextField
                    id="email"
                    label="Email"
                    optional
                    type="email"
                    maxLength={255}
                    value={form.data.email}
                    onChange={(v) => form.setData('email', v)}
                    error={form.errors.email}
                />
                <TextField
                    id="address"
                    label="Address"
                    optional
                    maxLength={255}
                    className="md:col-span-2"
                    value={form.data.address}
                    onChange={(v) => form.setData('address', v)}
                    error={form.errors.address}
                />
                <SelectField
                    id="status"
                    label="Status"
                    options={statuses}
                    value={form.data.status}
                    onChange={(v) => form.setData('status', v)}
                    error={form.errors.status}
                />
            </div>
            <TextareaField
                id="notes"
                label="Notes"
                optional
                maxLength={500}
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
