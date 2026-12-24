import { Head, useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { PageErrors } from '@/components/academics/page-errors';
import { SelectField, TextField } from '@/components/forms/fields';
import { FormDialog } from '@/components/people/form-dialog';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';

const STATUSES = [
    { value: 'active', label: 'Active' },
    { value: 'inactive', label: 'Inactive' },
];

function TypeDialog({ type }) {
    const form = useForm({ name: type?.name ?? '', description: type?.description ?? '', status: type?.status ?? 'active' });

    return (
        <FormDialog
            trigger={
                type ? (
                    <Button size="sm" variant="outline">
                        Edit
                    </Button>
                ) : (
                    <Button>
                        <Plus className="size-4" /> Add type
                    </Button>
                )
            }
            title={type ? `Edit ${type.name}` : 'Add examination type'}
            submitLabel={type ? 'Save' : 'Add type'}
            processing={form.processing}
            onSubmit={(close) =>
                type
                    ? form.put(`/school/examinations/types/${type.id}`, { preserveScroll: true, onSuccess: close })
                    : form.post('/school/examinations/types', {
                          preserveScroll: true,
                          onSuccess: () => {
                              form.reset();
                              close();
                          },
                      })
            }
        >
            <TextField
                id={`type-name-${type?.id ?? 'new'}`}
                label="Name"
                required
                maxLength={100}
                placeholder="End of term"
                value={form.data.name}
                onChange={(v) => form.setData('name', v)}
                error={form.errors.name}
            />
            <TextField
                id={`type-description-${type?.id ?? 'new'}`}
                label="Description"
                optional
                maxLength={255}
                value={form.data.description}
                onChange={(v) => form.setData('description', v)}
                error={form.errors.description}
            />
            {type && (
                <SelectField
                    id={`type-status-${type.id}`}
                    label="Status"
                    options={STATUSES}
                    value={form.data.status}
                    onChange={(v) => form.setData('status', v)}
                    error={form.errors.status}
                />
            )}
        </FormDialog>
    );
}

export default function ExaminationTypes({ types }) {
    const action = useAction();

    return (
        <>
            <Head title="Examination types" />
            <PageHeader
                title="Examination types"
                description="The kinds of examination your school runs, for example mid-term, end of term or mock. A type in use can be made inactive but not deleted."
                breadcrumbs={[{ title: 'Examinations', href: '/school/examinations' }, { title: 'Types' }]}
                actions={<TypeDialog />}
            />
            <PageErrors only={['type']} />
            <section className="panel !p-0">
                {types.length === 0 ? (
                    <EmptyState title="No examination types" description="Add at least one type before creating an examination." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    <th>Description</th>
                                    <th>Examinations</th>
                                    <th>Status</th>
                                    <th className="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {types.map((t) => (
                                    <tr key={t.id}>
                                        <td className="font-medium">{t.name}</td>
                                        <td>{t.description ?? '—'}</td>
                                        <td>{t.examinations}</td>
                                        <td>
                                            <StatusBadge value={t.status} />
                                        </td>
                                        <td className="text-right whitespace-nowrap">
                                            <div className="inline-flex gap-2">
                                                <TypeDialog type={t} />
                                                {t.examinations === 0 && (
                                                    <ConfirmDialog
                                                        trigger={
                                                            <Button size="sm" variant="outline">
                                                                Delete
                                                            </Button>
                                                        }
                                                        title={`Delete ${t.name}?`}
                                                        description="No examination uses this type."
                                                        confirmLabel="Delete"
                                                        destructive
                                                        processing={action.processing}
                                                        error={action.error}
                                                        onConfirm={(_, close) =>
                                                            action.run(`/school/examinations/types/${t.id}`, {}, close, 'delete')
                                                        }
                                                    />
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>
        </>
    );
}
