import { Head, useForm } from '@inertiajs/react';

import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';

export default function PlanCreate() {
    const form = useForm({
        code: '',
        name: '',
        description: '',
        has_custom_capacity: false,
        base_student_capacity: '',
        sms_allowance_per_term: '',
        storage_quota_mb: '',
    });

    const submit = (event) => {
        event.preventDefault();
        form.post('/platform/plans');
    };

    const field = (name, label, hint) => (
        <div className="space-y-1">
            <Label htmlFor={`plan-${name}`}>{label}</Label>
            <Input id={`plan-${name}`} value={form.data[name]} onChange={(e) => form.setData(name, e.target.value)} />
            {hint && <p className="text-[10px] text-muted-foreground">{hint}</p>}
            <InputError message={form.errors[name]} />
        </div>
    );

    return (
        <>
            <Head title="New plan" />
            <PageHeader
                title="New plan"
                description="New plans start inactive with the core features. Set features and prices, then activate the plan."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Plans and pricing', href: '/platform/plans' }, { title: 'New plan' }]}
            />
            <form onSubmit={submit} className="panel max-w-2xl space-y-4">
                <div className="grid gap-4 sm:grid-cols-2">
                    {field('code', 'Code', 'Lowercase letters, numbers and dashes. Cannot be changed later.')}
                    {field('name', 'Name')}
                </div>
                <div className="space-y-1">
                    <Label htmlFor="plan-description">Description</Label>
                    <textarea
                        id="plan-description"
                        className="field min-h-20 w-full !py-3"
                        maxLength={1000}
                        value={form.data.description}
                        onChange={(e) => form.setData('description', e.target.value)}
                    />
                    <InputError message={form.errors.description} />
                </div>
                <label className="flex items-center gap-3 text-xs">
                    <Switch
                        checked={form.data.has_custom_capacity}
                        onCheckedChange={(checked) => form.setData('has_custom_capacity', checked)}
                    />
                    Custom capacity (agreed per school, like Enterprise)
                </label>
                <div className="grid gap-4 sm:grid-cols-3">
                    {!form.data.has_custom_capacity && field('base_student_capacity', 'Student capacity')}
                    {field('sms_allowance_per_term', 'SMS allowance per term', 'Leave empty if not set yet.')}
                    {field(
                        'storage_quota_mb',
                        'Storage (MB)',
                        'Leave empty while it is not decided: storage is then not configured, and schools on this plan cannot upload files until it is set. Empty never means unlimited.',
                    )}
                </div>
                <div className="flex justify-end">
                    <Button type="submit" disabled={form.processing}>
                        Create plan
                    </Button>
                </div>
            </form>
        </>
    );
}
