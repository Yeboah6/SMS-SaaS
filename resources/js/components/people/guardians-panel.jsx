import { Link, router, useForm } from '@inertiajs/react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { SelectField, TextField, Toggle } from '@/components/forms/fields';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { InputError } from '@/components/shared/input-error';
import { Badge } from '@/components/ui/badge';
import { TabList } from '@/components/shared/tab-list';
import { Button } from '@/components/ui/button';
import { FormDialog } from './form-dialog';

const flags = [
    ['is_primary', 'Primary contact', 'The first person the school contacts. A student has at most one.'],
    ['is_emergency_contact', 'Emergency contact', ''],
    ['can_pickup', 'Authorised to pick up the student', ''],
    ['receives_academic', 'Receives academic communication', ''],
    ['receives_financial', 'Receives financial communication', ''],
];

function LinkFlags({ data, set }) {
    return (
        <div className="grid gap-2">
            {flags.map(([key, label, description]) => (
                <Toggle
                    key={key}
                    id={key}
                    label={label}
                    description={description || undefined}
                    checked={data[key]}
                    onChange={(v) => set(key, v)}
                />
            ))}
        </div>
    );
}

/** Parents linked to a student, with relationship and contact preferences. No account is created for a parent. */
export function GuardiansPanel({ studentId, guardians, relationships, canManage, canCreate }) {
    const base = `/school/students/${studentId}/guardians`;

    return (
        <section className="panel space-y-4">
            <div className="flex items-center justify-between gap-3">
                <div>
                    <h2 className="panel-title">Parents and guardians</h2>
                    <p className="text-xs text-muted-foreground">Contact records only. No parent account is created.</p>
                </div>
                {canManage && <LinkGuardianDialog base={base} relationships={relationships} canCreate={canCreate} />}
            </div>
            {guardians.length === 0 ? (
                <p className="text-xs text-muted-foreground">No parent or guardian linked yet.</p>
            ) : (
                <ul className="divide-y">
                    {guardians.map((g) => (
                        <li key={g.id} className="flex flex-wrap items-start justify-between gap-3 py-3 text-sm">
                            <div className="min-w-0 space-y-1">
                                <p className="font-medium">
                                    <Link href={`/school/parents/${g.id}`} className="hover:text-primary">
                                        {g.name}
                                    </Link>{' '}
                                    <span className="text-xs text-muted-foreground">
                                        ({relationships.find((r) => r.value === g.relationship)?.label ?? g.relationship})
                                    </span>
                                </p>
                                <p className="text-xs text-muted-foreground">{[g.phone, g.email].filter(Boolean).join(' · ')}</p>
                                <div className="flex flex-wrap gap-1">
                                    {g.isPrimary && <Badge>Primary</Badge>}
                                    {g.isEmergencyContact && <Badge variant="warning">Emergency</Badge>}
                                    {g.canPickup && <Badge variant="muted">Pick-up</Badge>}
                                    {g.receivesAcademic && <Badge variant="muted">Academic</Badge>}
                                    {g.receivesFinancial && <Badge variant="muted">Financial</Badge>}
                                </div>
                            </div>
                            {canManage && (
                                <div className="flex gap-1">
                                    <EditLinkDialog base={base} guardian={g} relationships={relationships} />
                                    <ConfirmDialog
                                        trigger={
                                            <Button size="sm" variant="outline" aria-label={`Remove ${g.name}`}>
                                                <Trash2 className="size-4" />
                                            </Button>
                                        }
                                        title="Remove from this student"
                                        description="The parent record is kept; only the link to this student is removed."
                                        confirmLabel="Remove"
                                        destructive
                                        onConfirm={(_, close) =>
                                            router.delete(`${base}/${g.id}`, { preserveScroll: true, onSuccess: close })
                                        }
                                    />
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function EditLinkDialog({ base, guardian, relationships }) {
    const form = useForm({
        relationship: guardian.relationship,
        is_primary: guardian.isPrimary,
        is_emergency_contact: guardian.isEmergencyContact,
        can_pickup: guardian.canPickup,
        receives_academic: guardian.receivesAcademic,
        receives_financial: guardian.receivesFinancial,
        notes: guardian.notes ?? '',
    });

    return (
        <FormDialog
            trigger={
                <Button size="sm" variant="outline" aria-label={`Edit ${guardian.name}`}>
                    <Pencil className="size-4" />
                </Button>
            }
            title={`Relationship with ${guardian.name}`}
            submitLabel="Save"
            processing={form.processing}
            onSubmit={(close) => form.put(`${base}/${guardian.id}`, { preserveScroll: true, onSuccess: close })}
        >
            <SelectField
                id="edit-relationship"
                label="Relationship"
                options={relationships}
                value={form.data.relationship}
                onChange={(v) => form.setData('relationship', v)}
                error={form.errors.relationship}
            />
            <LinkFlags data={form.data} set={(key, value) => form.setData((previous) => ({ ...previous, [key]: value }))} />
            <TextField
                id="edit-link-notes"
                label="Notes"
                optional
                maxLength={500}
                value={form.data.notes}
                onChange={(v) => form.setData('notes', v)}
                error={form.errors.notes}
            />
        </FormDialog>
    );
}

function LinkGuardianDialog({ base, relationships, canCreate }) {
    const [mode, setMode] = useState('existing');
    const [query, setQuery] = useState('');
    const [results, setResults] = useState([]);
    const form = useForm({
        guardian_id: '',
        guardian: { first_name: '', last_name: '', phone: '', email: '' },
        confirm_duplicate: false,
        relationship: relationships[0]?.value ?? 'guardian',
        is_primary: false,
        is_emergency_contact: true,
        can_pickup: true,
        receives_academic: true,
        receives_financial: true,
        notes: '',
    });
    const errors = form.errors;

    useEffect(() => {
        if (mode !== 'existing' || query.trim().length < 2) {
            setResults([]);
            return;
        }

        const timer = setTimeout(() => {
            fetch(`/school/parents/lookup?q=${encodeURIComponent(query.trim())}`, { headers: { Accept: 'application/json' } })
                .then((response) => (response.ok ? response.json() : { results: [] }))
                .then((data) => setResults(data.results))
                .catch(() => setResults([]));
        }, 300);

        return () => clearTimeout(timer);
    }, [query, mode]);

    const submit = (close) => {
        form.transform((data) => (mode === 'existing' ? { ...data, guardian: undefined } : { ...data, guardian_id: undefined }));
        form.post(base, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setQuery('');
                close();
            },
        });
    };

    return (
        <FormDialog
            trigger={
                <Button size="sm">
                    <Plus className="size-4" /> Add parent
                </Button>
            }
            title="Add parent or guardian"
            description="Link a parent already known to the school (for example a sibling's parent), or record a new one."
            submitLabel="Link parent"
            processing={form.processing}
            onSubmit={submit}
        >
            {canCreate && (
                <TabList
                    tabs={['Existing parent', 'New parent']}
                    value={mode === 'existing' ? 'Existing parent' : 'New parent'}
                    onChange={(name) => setMode(name === 'Existing parent' ? 'existing' : 'new')}
                />
            )}
            {mode === 'existing' ? (
                <div className="space-y-2">
                    <TextField id="guardian-search" label="Search by name, phone or email" value={query} onChange={setQuery} />
                    <ul className="max-h-40 divide-y overflow-y-auto rounded-xl border">
                        {results.map((g) => (
                            <li key={g.id}>
                                <button
                                    type="button"
                                    className={`w-full px-3 py-2 text-left text-sm ${form.data.guardian_id === g.id ? 'bg-accent text-primary' : ''}`}
                                    onClick={() => form.setData('guardian_id', g.id)}
                                >
                                    {g.name} <span className="text-xs text-muted-foreground">{g.phone}</span>
                                </button>
                            </li>
                        ))}
                        {query.trim().length >= 2 && results.length === 0 && (
                            <li className="px-3 py-2 text-xs text-muted-foreground">No match.</li>
                        )}
                    </ul>
                    <InputError message={errors.guardian_id ?? errors.guardian} />
                </div>
            ) : (
                <div className="grid gap-3 md:grid-cols-2">
                    <TextField
                        id="g-first"
                        label="First name"
                        required
                        value={form.data.guardian.first_name}
                        onChange={(v) => form.setData('guardian', { ...form.data.guardian, first_name: v })}
                        error={errors['guardian.first_name']}
                    />
                    <TextField
                        id="g-last"
                        label="Last name"
                        required
                        value={form.data.guardian.last_name}
                        onChange={(v) => form.setData('guardian', { ...form.data.guardian, last_name: v })}
                        error={errors['guardian.last_name']}
                    />
                    <TextField
                        id="g-phone"
                        label="Phone"
                        required
                        type="tel"
                        value={form.data.guardian.phone}
                        onChange={(v) => form.setData('guardian', { ...form.data.guardian, phone: v })}
                        error={errors['guardian.phone'] ?? errors.phone}
                    />
                    <TextField
                        id="g-email"
                        label="Email"
                        optional
                        type="email"
                        value={form.data.guardian.email}
                        onChange={(v) => form.setData('guardian', { ...form.data.guardian, email: v })}
                        error={errors['guardian.email']}
                    />
                    {errors.phone && (
                        <Toggle
                            id="confirm_duplicate"
                            label="This is a different person"
                            description="Create a separate parent record anyway."
                            checked={form.data.confirm_duplicate}
                            onChange={(v) => form.setData('confirm_duplicate', v)}
                        />
                    )}
                </div>
            )}
            <SelectField
                id="relationship"
                label="Relationship"
                options={relationships}
                value={form.data.relationship}
                onChange={(v) => form.setData('relationship', v)}
                error={errors.relationship}
            />
            <LinkFlags data={form.data} set={(key, value) => form.setData((previous) => ({ ...previous, [key]: value }))} />
        </FormDialog>
    );
}
