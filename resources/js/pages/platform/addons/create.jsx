import { Head, useForm } from '@inertiajs/react';

import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export default function AddonCreate({ types, blockSize }) {
    const form = useForm({ code: '', name: '', description: '', type: types[0]?.value ?? '', unit_quantity: '', max_per_purchase: '' });
    const type = types.find((t) => t.value === form.data.type);
    const capacity = form.data.type === 'student_capacity';

    const submit = (event) => {
        event.preventDefault();
        form.post('/platform/addons');
    };

    return (
        <>
            <Head title="New add-on" />
            <PageHeader
                title="New add-on"
                description="New add-ons start inactive. Set a price and choose the plans that offer it, then activate it."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Usage and add-ons', href: '/platform/addons' }, { title: 'New add-on' }]}
            />
            <form onSubmit={submit} className="panel max-w-2xl space-y-4">
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="space-y-1">
                        <Label htmlFor="addon-code">Code</Label>
                        <Input id="addon-code" value={form.data.code} onChange={(e) => form.setData('code', e.target.value)} />
                        <p className="text-[10px] text-muted-foreground">Lowercase letters, numbers and dashes.</p>
                        <InputError message={form.errors.code} />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="addon-name">Name</Label>
                        <Input id="addon-name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                        <InputError message={form.errors.name} />
                    </div>
                </div>
                <div className="space-y-1">
                    <Label htmlFor="addon-type">Type</Label>
                    <select
                        id="addon-type"
                        className="field w-full"
                        value={form.data.type}
                        onChange={(e) => form.setData('type', e.target.value)}
                    >
                        {types.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label} ({option.recurring ? 'recurring' : 'one-time'})
                            </option>
                        ))}
                    </select>
                    <InputError message={form.errors.type} />
                </div>
                {type?.unitLabel && (
                    <div className="space-y-1">
                        <Label htmlFor="addon-units">Units per purchase ({type.unitLabel})</Label>
                        <Input
                            id="addon-units"
                            inputMode="numeric"
                            disabled={capacity}
                            placeholder={capacity ? String(blockSize) : ''}
                            value={capacity ? String(blockSize) : form.data.unit_quantity}
                            onChange={(e) => form.setData('unit_quantity', e.target.value)}
                        />
                        {capacity && (
                            <p className="text-[10px] text-muted-foreground">Student capacity is always sold in blocks of {blockSize}.</p>
                        )}
                        <InputError message={form.errors.unit_quantity} />
                    </div>
                )}
                <div className="space-y-1">
                    <Label htmlFor="addon-max">Most per request (optional)</Label>
                    <Input
                        id="addon-max"
                        inputMode="numeric"
                        placeholder="No limit below 1000"
                        value={form.data.max_per_purchase}
                        onChange={(e) => form.setData('max_per_purchase', e.target.value)}
                    />
                    <InputError message={form.errors.max_per_purchase} />
                </div>
                <div className="space-y-1">
                    <Label htmlFor="addon-description">Description</Label>
                    <textarea
                        id="addon-description"
                        className="field min-h-20 w-full !py-3"
                        maxLength={1000}
                        value={form.data.description}
                        onChange={(e) => form.setData('description', e.target.value)}
                    />
                    <InputError message={form.errors.description} />
                </div>
                <div className="flex justify-end">
                    <Button type="submit" disabled={form.processing}>
                        Create add-on
                    </Button>
                </div>
            </form>
        </>
    );
}
