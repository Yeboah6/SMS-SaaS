import { Head, Link, useForm } from '@inertiajs/react';
import { Pencil, Plus } from 'lucide-react';

import { SelectField, TextField, Toggle } from '@/components/forms/fields';
import { FormDialog } from '@/components/people/form-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { useAuthorization } from '@/hooks/use-authorization';

function MethodDialog({ method, types, trigger }) {
    const form = useForm({
        name: method?.name ?? '',
        ...(method ? {} : { type: types[0]?.value ?? 'cash' }),
        requires_reference: method?.requiresReference ?? false,
        is_active: method?.isActive ?? true,
    });

    const submit = (close) => {
        const options = { preserveScroll: true, onSuccess: () => (method ? close() : (form.reset(), close())) };

        if (method) {
            form.put(`/school/finance/settings/methods/${method.id}`, options);
        } else {
            form.post('/school/finance/settings/methods', options);
        }
    };

    return (
        <FormDialog
            trigger={trigger}
            title={method ? `Edit ${method.name}` : 'Add payment method'}
            submitLabel={method ? 'Save' : 'Add'}
            processing={form.processing}
            onSubmit={submit}
        >
            <TextField
                id="method-name"
                label="Name"
                required
                maxLength={60}
                value={form.data.name}
                onChange={(v) => form.setData('name', v)}
                error={form.errors.name}
            />
            {!method && (
                <SelectField
                    id="method-type"
                    label="Kind"
                    options={types}
                    value={form.data.type}
                    onChange={(v) => form.setData('type', v)}
                    error={form.errors.type}
                />
            )}
            <Toggle
                id="method-reference"
                label="Transaction reference required"
                description="Staff must enter the Mobile Money, bank or cheque reference when recording a payment."
                checked={form.data.requires_reference}
                onChange={(v) => form.setData('requires_reference', v)}
                error={form.errors.requires_reference}
            />
            <Toggle
                id="method-active"
                label="Active"
                checked={form.data.is_active}
                onChange={(v) => form.setData('is_active', v)}
                error={form.errors.is_active}
            />
        </FormDialog>
    );
}

/** Payment methods and fee policy. Numbering, receipt text and currency are part of the school settings. */
export default function FinanceSettings({ methods, types, policy, online, currency }) {
    const { can } = useAuthorization();
    const form = useForm({ allow_credit_sales: policy.allow_credit_sales, default_due_days: String(policy.default_due_days) });

    const save = (event) => {
        event.preventDefault();
        form.put('/school/finance/settings/policy', { preserveScroll: true });
    };

    return (
        <>
            <Head title="Finance settings" />
            <PageHeader
                title="Finance settings"
                description={`How the school takes and records fees. Amounts are in ${currency}. Invoice and receipt numbering, the receipt footer and payment instructions are in the school settings.`}
                breadcrumbs={[{ title: 'School finance', href: '/school/finance' }, { title: 'Settings' }]}
                actions={
                    can('school.settings.manage') && (
                        <Button asChild variant="outline">
                            <Link href="/school/settings/finance">Numbering and receipts</Link>
                        </Button>
                    )
                }
            />
            <div className="grid gap-4 lg:grid-cols-2">
                <Panel
                    title="Payment methods"
                    actions={
                        <MethodDialog
                            types={types}
                            trigger={
                                <Button size="sm">
                                    <Plus className="size-4" /> Add method
                                </Button>
                            }
                        />
                    }
                >
                    <ul className="divide-y">
                        {methods.map((m) => (
                            <li key={m.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                                <div>
                                    <p className="font-medium">{m.name}</p>
                                    <p className="text-xs text-muted-foreground">
                                        {m.typeLabel}
                                        {m.requiresReference ? ' · reference required' : ''}
                                    </p>
                                </div>
                                <div className="flex items-center gap-2">
                                    <StatusBadge value={m.isActive ? 'active' : 'inactive'} />
                                    <MethodDialog
                                        method={m}
                                        types={types}
                                        trigger={
                                            <Button variant="ghost" size="sm" aria-label={`Edit ${m.name}`}>
                                                <Pencil className="size-4" />
                                            </Button>
                                        }
                                    />
                                </div>
                            </li>
                        ))}
                    </ul>
                </Panel>

                <div className="space-y-4">
                    <Panel title="Fee policy">
                        <form onSubmit={save} className="space-y-4">
                            <TextField
                                id="due-days"
                                label="Days to pay"
                                type="number"
                                min={0}
                                max={365}
                                value={form.data.default_due_days}
                                onChange={(v) => form.setData('default_due_days', v)}
                                error={form.errors.default_due_days}
                                hint="Used for invoices whose fee structure has no due date of its own."
                            />
                            <Toggle
                                id="credit-sales"
                                label="Allow credit sales"
                                description="Books and supplies may be sold without immediate payment; the amount goes on the student's account."
                                checked={form.data.allow_credit_sales}
                                onChange={(v) => form.setData('allow_credit_sales', v)}
                                error={form.errors.allow_credit_sales}
                            />
                            <Button type="submit" disabled={form.processing}>
                                {form.processing ? 'Saving…' : 'Save'}
                            </Button>
                        </form>
                    </Panel>
                    <Panel title="Online fee payments">
                        {online.providers.length > 0 ? (
                            <p className="text-xs text-muted-foreground">
                                Parents can pay online through {online.providers.map((p) => p.label).join(' or ')}. The money settles to the
                                school's own account with the provider.
                            </p>
                        ) : (
                            <p className="text-xs text-muted-foreground">
                                {online.linked.length > 0
                                    ? 'The school’s settlement account is linked, but the payment provider is not available right now.'
                                    : 'Not set up. Online fee payments need the school’s own settlement account with the payment provider, which the platform team links on request. Until then, record payments at the counter.'}
                            </p>
                        )}
                    </Panel>
                </div>
            </div>
        </>
    );
}
