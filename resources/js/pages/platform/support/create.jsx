import { Head, Link, useForm } from '@inertiajs/react';

import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { titleCase } from '@/utils/format';

export default function CreateTicket({ options, schools, assignees }) {
    const form = useForm({ subject: '', body: '', category: 'general', priority: 'normal', school: '', assigned_to: '' });

    const submit = (event) => {
        event.preventDefault();
        form.post('/platform/support');
    };

    return (
        <>
            <Head title="New support ticket" />
            <PageHeader
                title="New support ticket"
                breadcrumbs={[{ title: 'Platform' }, { title: 'Support', href: '/platform/support' }, { title: 'New ticket' }]}
            />
            <form className="panel max-w-2xl space-y-4" onSubmit={submit}>
                <div className="space-y-2">
                    <Label htmlFor="subject">Subject</Label>
                    <Input id="subject" required value={form.data.subject} onChange={(e) => form.setData('subject', e.target.value)} />
                    <InputError message={form.errors.subject} />
                </div>
                <div className="grid gap-4 md:grid-cols-2">
                    <div className="space-y-2">
                        <Label htmlFor="school">School (optional)</Label>
                        <select
                            id="school"
                            className="field w-full"
                            value={form.data.school}
                            onChange={(e) => form.setData('school', e.target.value)}
                        >
                            <option value="">No school</option>
                            {schools.map((school) => (
                                <option key={school.publicId} value={school.publicId}>
                                    {school.name}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.school} />
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="assigned_to">Assign to</Label>
                        <select
                            id="assigned_to"
                            className="field w-full"
                            value={form.data.assigned_to}
                            onChange={(e) => form.setData('assigned_to', e.target.value)}
                        >
                            <option value="">Unassigned</option>
                            {assignees.map((person) => (
                                <option key={person.id} value={person.id}>
                                    {person.name}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.assigned_to} />
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="category">Category</Label>
                        <select
                            id="category"
                            className="field w-full"
                            value={form.data.category}
                            onChange={(e) => form.setData('category', e.target.value)}
                        >
                            {options.categories.map((c) => (
                                <option key={c} value={c}>
                                    {titleCase(c)}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="priority">Priority</Label>
                        <select
                            id="priority"
                            className="field w-full"
                            value={form.data.priority}
                            onChange={(e) => form.setData('priority', e.target.value)}
                        >
                            {options.priorities.map((p) => (
                                <option key={p} value={p}>
                                    {titleCase(p)}
                                </option>
                            ))}
                        </select>
                    </div>
                </div>
                <div className="space-y-2">
                    <Label htmlFor="body">Description</Label>
                    <textarea
                        id="body"
                        required
                        className="field min-h-32 w-full !py-3"
                        value={form.data.body}
                        onChange={(e) => form.setData('body', e.target.value)}
                    />
                    <InputError message={form.errors.body} />
                </div>
                <div className="flex justify-end gap-2">
                    <Button asChild variant="outline">
                        <Link href="/platform/support">Cancel</Link>
                    </Button>
                    <Button type="submit" disabled={form.processing}>
                        Create ticket
                    </Button>
                </div>
            </form>
        </>
    );
}
