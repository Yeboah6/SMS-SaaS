import { Head, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { SelectField, TextField, Toggle } from '@/components/forms/fields';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';

export default function PeopleSettings({ values, examples, builtInRelationships }) {
    const form = useForm({
        ...values,
        admission_prefix: values.admission_prefix ?? '',
        admission_separator: values.admission_separator ?? '',
        staff_prefix: values.staff_prefix ?? '',
        identity_domain: values.identity_domain ?? '',
    });
    const [relationship, setRelationship] = useState('');
    const errors = form.errors;

    const submit = (event) => {
        event.preventDefault();
        form.put('/school/settings/people', { preserveScroll: true });
    };

    return (
        <>
            <Head title="People settings" />
            <PageHeader
                title="People settings"
                description="Numbering of students and staff, internal identities and parent relationship types."
                breadcrumbs={[{ title: 'Settings', href: '/school/settings' }, { title: 'People' }]}
            />
            <form className="max-w-4xl space-y-4" onSubmit={submit}>
                <section className="panel space-y-4">
                    <h2 className="panel-title">Admission numbers</h2>
                    <p className="text-xs text-muted-foreground">
                        Current format: {examples.admission}. Changes apply to new numbers only; existing admission numbers are never
                        changed.
                    </p>
                    <div className="grid gap-4 md:grid-cols-3">
                        <TextField
                            id="admission_prefix"
                            label="Prefix"
                            optional
                            maxLength={12}
                            value={form.data.admission_prefix}
                            onChange={(v) => form.setData('admission_prefix', v.toUpperCase())}
                            error={errors.admission_prefix}
                        />
                        <SelectField
                            id="admission_separator"
                            label="Separator"
                            options={[
                                { value: '/', label: '/' },
                                { value: '-', label: '-' },
                            ]}
                            placeholder="None"
                            value={form.data.admission_separator}
                            onChange={(v) => form.setData('admission_separator', v)}
                            error={errors.admission_separator}
                        />
                        <TextField
                            id="admission_digits"
                            label="Digits"
                            type="number"
                            min={3}
                            max={8}
                            value={String(form.data.admission_digits)}
                            onChange={(v) => form.setData('admission_digits', Number(v))}
                            error={errors.admission_digits}
                        />
                    </div>
                    <Toggle
                        id="admission_include_year"
                        label="Include the admission year"
                        description="Numbering restarts each year, e.g. ADM/2027/0001."
                        checked={form.data.admission_include_year}
                        onChange={(v) => form.setData('admission_include_year', v)}
                    />
                    <Toggle
                        id="allow_manual_admission_numbers"
                        label="Allow staff to enter admission numbers"
                        description="For schools moving existing numbers into the system. Typed numbers are still checked for format and uniqueness."
                        checked={form.data.allow_manual_admission_numbers}
                        onChange={(v) => form.setData('allow_manual_admission_numbers', v)}
                    />
                </section>

                <section className="panel space-y-4">
                    <h2 className="panel-title">Staff IDs</h2>
                    <p className="text-xs text-muted-foreground">Generated when no staff ID is typed. Current format: {examples.staff}.</p>
                    <div className="grid gap-4 md:grid-cols-3">
                        <TextField
                            id="staff_prefix"
                            label="Prefix"
                            optional
                            maxLength={12}
                            value={form.data.staff_prefix}
                            onChange={(v) => form.setData('staff_prefix', v.toUpperCase())}
                            error={errors.staff_prefix}
                        />
                        <TextField
                            id="staff_digits"
                            label="Digits"
                            type="number"
                            min={3}
                            max={8}
                            value={String(form.data.staff_digits)}
                            onChange={(v) => form.setData('staff_digits', Number(v))}
                            error={errors.staff_digits}
                        />
                    </div>
                </section>

                <section className="panel space-y-4">
                    <h2 className="panel-title">Internal staff identities</h2>
                    <p className="text-xs text-muted-foreground">
                        Teachers get an identity such as {examples.identity}. It identifies them inside the school system and is{' '}
                        <strong>not an email inbox</strong>: no mailbox is created and it cannot receive email. Changing the namespace
                        affects new identities only.
                    </p>
                    <TextField
                        id="identity_domain"
                        label="Namespace"
                        optional
                        placeholder="brightfutureacademy.school"
                        hint="Leave empty to use the default derived from the school name."
                        value={form.data.identity_domain}
                        onChange={(v) => form.setData('identity_domain', v.toLowerCase())}
                        error={errors.identity_domain}
                    />
                </section>

                <section className="panel space-y-4">
                    <h2 className="panel-title">Parent relationship types</h2>
                    <p className="text-xs text-muted-foreground">
                        Built in: {builtInRelationships.map((r) => r.label).join(', ')}. Add the school's own, for example uncle or aunt.
                    </p>
                    <div className="flex flex-wrap gap-2">
                        {form.data.relationship_types.map((r) => (
                            <span key={r} className="inline-flex items-center gap-1 rounded-full border px-3 py-1 text-xs">
                                {r}
                                <button
                                    type="button"
                                    aria-label={`Remove ${r}`}
                                    onClick={() =>
                                        form.setData(
                                            'relationship_types',
                                            form.data.relationship_types.filter((x) => x !== r),
                                        )
                                    }
                                >
                                    <Trash2 className="size-3" />
                                </button>
                            </span>
                        ))}
                    </div>
                    <div className="flex items-end gap-2">
                        <TextField
                            id="new-relationship"
                            label="New type"
                            value={relationship}
                            onChange={(v) => setRelationship(v.toLowerCase())}
                        />
                        <Button
                            type="button"
                            variant="outline"
                            disabled={relationship.trim().length < 2}
                            onClick={() => {
                                form.setData('relationship_types', [...new Set([...form.data.relationship_types, relationship.trim()])]);
                                setRelationship('');
                            }}
                        >
                            <Plus className="size-4" /> Add
                        </Button>
                    </div>
                    <InputError
                        message={
                            errors.relationship_types ?? Object.entries(errors).find(([k]) => k.startsWith('relationship_types.'))?.[1]
                        }
                    />
                </section>

                <div className="flex justify-end">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? 'Saving…' : 'Save settings'}
                    </Button>
                </div>
            </form>
        </>
    );
}
