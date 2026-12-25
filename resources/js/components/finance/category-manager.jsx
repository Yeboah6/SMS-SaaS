import { Head, useForm } from '@inertiajs/react';
import { Pencil, Plus } from 'lucide-react';

import { SelectField, TextField } from '@/components/forms/fields';
import { FormDialog } from '@/components/people/form-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useAuthorization } from '@/hooks/use-authorization';

function CategoryDialog({ category, statuses, baseUrl, withCode, trigger }) {
    const form = useForm({
        name: category?.name ?? '',
        ...(withCode ? { code: category?.code ?? '' } : {}),
        description: category?.description ?? '',
        status: category?.status ?? 'active',
    });

    const submit = (close) => {
        const options = { preserveScroll: true, onSuccess: () => (category ? close() : (form.reset(), close())) };

        if (category) {
            form.put(`${baseUrl}/${category.id}`, options);
        } else {
            form.post(baseUrl, options);
        }
    };

    return (
        <FormDialog
            trigger={trigger}
            title={category ? `Edit ${category.name}` : 'Add category'}
            submitLabel={category ? 'Save' : 'Add'}
            processing={form.processing}
            onSubmit={submit}
        >
            <TextField
                id="cat-name"
                label="Name"
                required
                maxLength={100}
                value={form.data.name}
                onChange={(v) => form.setData('name', v)}
                error={form.errors.name}
            />
            {withCode && (
                <TextField
                    id="cat-code"
                    label="Code"
                    optional
                    maxLength={20}
                    value={form.data.code}
                    onChange={(v) => form.setData('code', v.toUpperCase())}
                    error={form.errors.code}
                />
            )}
            <TextField
                id="cat-description"
                label="Description"
                optional
                maxLength={255}
                value={form.data.description}
                onChange={(v) => form.setData('description', v)}
                error={form.errors.description}
            />
            <SelectField
                id="cat-status"
                label="Status"
                options={statuses}
                value={form.data.status}
                onChange={(v) => form.setData('status', v)}
                error={form.errors.status}
                hint="Deactivate a category instead of deleting it: records that use it keep their history."
            />
        </FormDialog>
    );
}

/** A small lookup list (fee, expense or inventory categories) edited in dialogs. Categories are never deleted. */
export function CategoryManager({
    title,
    description,
    breadcrumbs,
    categories,
    statuses,
    baseUrl,
    permission,
    withCode = false,
    countLabel,
    countKey,
}) {
    const { can } = useAuthorization();
    const canManage = can(permission);

    return (
        <>
            <Head title={title} />
            <PageHeader
                title={title}
                description={description}
                breadcrumbs={breadcrumbs}
                actions={
                    canManage && (
                        <CategoryDialog
                            statuses={statuses}
                            baseUrl={baseUrl}
                            withCode={withCode}
                            trigger={
                                <Button>
                                    <Plus className="size-4" /> Add category
                                </Button>
                            }
                        />
                    )
                }
            />
            <section className="panel !p-0">
                {categories.length === 0 ? (
                    <EmptyState title="No categories yet" description="Add the categories the school uses." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    {withCode && <th>Code</th>}
                                    <th>Description</th>
                                    <th className="text-right">{countLabel}</th>
                                    <th>Status</th>
                                    {canManage && <th />}
                                </tr>
                            </thead>
                            <tbody>
                                {categories.map((c) => (
                                    <tr key={c.id}>
                                        <td className="font-medium">{c.name}</td>
                                        {withCode && <td className="font-mono text-xs">{c.code ?? '—'}</td>}
                                        <td className="text-xs text-muted-foreground">{c.description ?? '—'}</td>
                                        <td className="text-right tabular-nums">{c[countKey]}</td>
                                        <td>
                                            <StatusBadge value={c.status} />
                                        </td>
                                        {canManage && (
                                            <td className="text-right">
                                                <CategoryDialog
                                                    category={c}
                                                    statuses={statuses}
                                                    baseUrl={baseUrl}
                                                    withCode={withCode}
                                                    trigger={
                                                        <Button variant="ghost" size="sm" aria-label={`Edit ${c.name}`}>
                                                            <Pencil className="size-4" />
                                                        </Button>
                                                    }
                                                />
                                            </td>
                                        )}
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
