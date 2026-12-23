import { Head, Link, router, useForm } from '@inertiajs/react';

import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { formatDate, titleCase } from '@/utils/format';
import { Switch } from '@/components/ui/switch';

export default function SupportShow({ ticket, options, assignees, can }) {
    const form = useForm({ body: '', internal: false });
    const base = `/platform/support/${ticket.publicId}`;

    const reply = (event) => {
        event.preventDefault();
        form.post(`${base}/reply`, { preserveScroll: true, onSuccess: () => form.reset() });
    };

    return (
        <>
            <Head title={ticket.reference} />
            <PageHeader
                title={ticket.subject}
                description={`${ticket.reference} · ${titleCase(ticket.category)}`}
                breadcrumbs={[{ title: 'Platform' }, { title: 'Support', href: '/platform/support' }, { title: ticket.reference }]}
            />
            <div className="grid gap-4 lg:grid-cols-[1fr_320px]">
                <div className="space-y-4">
                    {ticket.messages.map((message) => (
                        <section key={message.id} className={`panel ${message.internal ? 'border-dashed' : ''}`}>
                            <div className="flex items-center justify-between text-[11px] text-muted-foreground">
                                <span>
                                    {message.author ?? 'Unknown'}{' '}
                                    {message.internal && <span className="pill muted ml-2">Internal note</span>}
                                </span>
                                <span>{formatDate(message.createdAt, true)}</span>
                            </div>
                            <p className="mt-3 text-xs leading-6 whitespace-pre-wrap">{message.body}</p>
                        </section>
                    ))}
                    {can.manage && (
                        <form className="panel space-y-3" onSubmit={reply}>
                            <label htmlFor="reply" className="panel-title">
                                Reply
                            </label>
                            <textarea
                                id="reply"
                                required
                                className="field min-h-28 w-full !py-3"
                                value={form.data.body}
                                onChange={(e) => form.setData('body', e.target.value)}
                            />
                            {form.errors.body && (
                                <p role="alert" className="text-xs text-destructive">
                                    {form.errors.body}
                                </p>
                            )}
                            <div className="flex items-center justify-between">
                                <label className="flex items-center gap-3 text-xs">
                                    <Switch checked={form.data.internal} onCheckedChange={(checked) => form.setData('internal', checked)} />
                                    Internal note (not visible to the school)
                                </label>
                                <Button type="submit" disabled={form.processing}>
                                    Add reply
                                </Button>
                            </div>
                        </form>
                    )}
                </div>
                <aside className="space-y-4">
                    <section className="panel text-xs">
                        <h2 className="panel-title">Details</h2>
                        <div className="mt-3 space-y-3">
                            <div className="flex justify-between">
                                <span className="text-muted-foreground">Status</span>
                                <StatusBadge value={ticket.status} />
                            </div>
                            <div className="flex justify-between">
                                <span className="text-muted-foreground">Priority</span>
                                <StatusBadge value={ticket.priority} />
                            </div>
                            <div className="flex justify-between gap-3">
                                <span className="text-muted-foreground">School</span>
                                {ticket.school ? (
                                    <Link className="text-primary" href={`/platform/schools/${ticket.school.publicId}`}>
                                        {ticket.school.name}
                                    </Link>
                                ) : (
                                    '—'
                                )}
                            </div>
                            <div className="flex justify-between">
                                <span className="text-muted-foreground">Created by</span>
                                <span>{ticket.createdBy ?? '—'}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-muted-foreground">Created</span>
                                <span>{formatDate(ticket.createdAt, true)}</span>
                            </div>
                        </div>
                    </section>
                    {can.manage && (
                        <section className="panel space-y-3 text-xs">
                            <h2 className="panel-title">Manage</h2>
                            <label className="block space-y-1">
                                <span className="text-muted-foreground">Status</span>
                                <select
                                    className="field w-full"
                                    value={ticket.status}
                                    onChange={(e) => router.patch(base, { status: e.target.value }, { preserveScroll: true })}
                                >
                                    {options.statuses.map((s) => (
                                        <option key={s} value={s}>
                                            {titleCase(s)}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="block space-y-1">
                                <span className="text-muted-foreground">Priority</span>
                                <select
                                    className="field w-full"
                                    value={ticket.priority}
                                    onChange={(e) => router.patch(base, { priority: e.target.value }, { preserveScroll: true })}
                                >
                                    {options.priorities.map((p) => (
                                        <option key={p} value={p}>
                                            {titleCase(p)}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="block space-y-1">
                                <span className="text-muted-foreground">Assigned to</span>
                                <select
                                    className="field w-full"
                                    value={ticket.assignee?.id ?? ''}
                                    onChange={(e) =>
                                        router.patch(`${base}/assign`, { assigned_to: e.target.value || null }, { preserveScroll: true })
                                    }
                                >
                                    <option value="">Unassigned</option>
                                    {assignees.map((person) => (
                                        <option key={person.id} value={person.id}>
                                            {person.name}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        </section>
                    )}
                </aside>
            </div>
        </>
    );
}
