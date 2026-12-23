import { Head, Link, useForm } from '@inertiajs/react';

import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export default function CreatePlatformUser({ roles }) {
    const form = useForm({ name: '', email: '', role: roles[roles.length - 1] ?? '' });

    const submit = (event) => {
        event.preventDefault();
        form.post('/platform/users');
    };

    return (
        <>
            <Head title="Add platform administrator" />
            <PageHeader
                title="Add platform administrator"
                description="They receive an email to choose their own password. If the email already has an account, only the role is added."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Platform users', href: '/platform/users' }, { title: 'Add' }]}
            />
            <form className="panel max-w-xl space-y-4" onSubmit={submit}>
                <div className="space-y-2">
                    <Label htmlFor="name">Full name</Label>
                    <Input id="name" required value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                    <InputError message={form.errors.name} />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="email">Email address</Label>
                    <Input
                        id="email"
                        type="email"
                        required
                        value={form.data.email}
                        onChange={(e) => form.setData('email', e.target.value)}
                    />
                    <InputError message={form.errors.email} />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="role">Role</Label>
                    <select
                        id="role"
                        className="field w-full"
                        value={form.data.role}
                        onChange={(e) => form.setData('role', e.target.value)}
                    >
                        {roles.map((role) => (
                            <option key={role}>{role}</option>
                        ))}
                    </select>
                    <p className="text-[11px] text-muted-foreground">Only roles you are allowed to grant are listed.</p>
                    <InputError message={form.errors.role} />
                </div>
                <div className="flex justify-end gap-2">
                    <Button asChild variant="outline">
                        <Link href="/platform/users">Cancel</Link>
                    </Button>
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? 'Adding…' : 'Add administrator'}
                    </Button>
                </div>
            </form>
        </>
    );
}
