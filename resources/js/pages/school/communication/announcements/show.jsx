import { Head, Link, router, useForm } from '@inertiajs/react';
import { Archive, CalendarClock, MessageSquare, Pencil, Send, Trash2 } from 'lucide-react';

import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';
import { formatDate } from '@/utils/format';

const REASON_LABELS = { staff: 'Staff', teacher: 'Teachers', parent: 'Parents', student: 'Students', everyone: 'Other members' };

function Preview({ preview }) {
    return (
        <section className="panel">
            <h2 className="panel-title">Who will receive it</h2>
            <p className="mt-1 text-xs text-muted-foreground">
                Worked out now from the audience and classes; checked again when it is published.
            </p>
            <p className="mt-3 text-3xl font-semibold">{preview.total}</p>
            <ul className="mt-2 grid gap-1 text-sm">
                {Object.entries(REASON_LABELS)
                    .filter(([key]) => preview[key] > 0)
                    .map(([key, label]) => (
                        <li key={key} className="flex justify-between">
                            <span className="text-muted-foreground">{label}</span>
                            <span className="tabular-nums">{preview[key]}</span>
                        </li>
                    ))}
            </ul>
            {preview.total === 0 && <p className="mt-2 text-xs text-destructive">Nobody matches yet. Change the audience or classes.</p>}
        </section>
    );
}

function Delivery({ delivery }) {
    const channel = (name) => delivery.channels[name] ?? {};

    return (
        <section className="panel">
            <div className="flex items-center justify-between">
                <h2 className="panel-title">Delivery</h2>
                {delivery.canViewLog && (
                    <Link href="/school/communication/deliveries" className="text-xs font-medium text-primary hover:underline">
                        Delivery log
                    </Link>
                )}
            </div>
            <div className="mt-3 grid gap-3 sm:grid-cols-2">
                <StatCard label="Recipients" value={delivery.recipients} featured />
                <StatCard label="Read in the portal" value={delivery.read} />
            </div>
            <dl className="mt-4 grid gap-1 text-sm">
                {[
                    ['In-app notices sent', channel('in_app').sent],
                    ['Emails sent', channel('email').sent],
                    ['Emails waiting in the queue', channel('email').queued],
                    ['Emails failed', channel('email').failed],
                    ['Skipped', (channel('email').skipped ?? 0) + (channel('in_app').skipped ?? 0)],
                ].map(([label, value]) => (
                    <div key={label} className="flex justify-between">
                        <dt className="text-muted-foreground">{label}</dt>
                        <dd className="tabular-nums">{value ?? 0}</dd>
                    </div>
                ))}
            </dl>
            <p className="mt-3 text-xs text-muted-foreground">
                Notices and emails are sent by the queue worker. An email counts as sent only when the mail server accepted it.
            </p>
        </section>
    );
}

function ScheduleForm({ id }) {
    const form = useForm({ publish_at: '' });

    return (
        <form
            className="flex flex-wrap items-end gap-2"
            onSubmit={(event) => {
                event.preventDefault();
                form.post(`/school/communication/announcements/${id}/schedule`, { preserveScroll: true });
            }}
        >
            <label className="grid gap-1 text-xs">
                <span className="text-muted-foreground">Publish at</span>
                <input
                    type="datetime-local"
                    className="field"
                    value={form.data.publish_at}
                    onChange={(event) => form.setData('publish_at', event.target.value)}
                />
            </label>
            <Button type="submit" variant="outline" disabled={!form.data.publish_at || form.processing}>
                <CalendarClock className="size-4" /> Schedule
            </Button>
            <InputError message={form.errors.publish_at ?? form.errors.audiences} className="w-full" />
        </form>
    );
}

/** One announcement for the people who write and send them. */
export default function AnnouncementShow({ announcement: a, preview, delivery, can }) {
    const action = useAction();
    const url = `/school/communication/announcements/${a.id}`;

    return (
        <>
            <Head title={a.title} />
            <PageHeader
                title={a.title}
                description={`${a.categoryLabel} · created by ${a.createdBy ?? 'unknown'} on ${formatDate(a.createdAt)}`}
                breadcrumbs={[
                    { title: 'Communication' },
                    { title: 'Announcements', href: '/school/communication/announcements' },
                    { title: a.title },
                ]}
                actions={
                    <div className="flex flex-wrap gap-2">
                        {can.edit && (
                            <Button variant="outline" asChild>
                                <Link href={`${url}/edit`}>
                                    <Pencil className="size-4" /> Edit
                                </Link>
                            </Button>
                        )}
                        {can.delete && (
                            <ConfirmDialog
                                trigger={
                                    <Button variant="outline">
                                        <Trash2 className="size-4" /> Delete
                                    </Button>
                                }
                                title="Delete this draft?"
                                description="The draft is removed. Published announcements are archived instead."
                                confirmLabel="Delete draft"
                                destructive
                                processing={action.processing}
                                error={action.error}
                                onConfirm={(_, close) => action.run(url, {}, close, 'delete')}
                            />
                        )}
                        {can.text && (
                            <Button asChild variant="outline">
                                <Link href={`/school/sms/bulk/create?announcement=${a.id}`}>
                                    <MessageSquare className="size-4" /> Send by SMS
                                </Link>
                            </Button>
                        )}
                        {can.archive && (
                            <ConfirmDialog
                                trigger={
                                    <Button variant="outline">
                                        <Archive className="size-4" /> Archive
                                    </Button>
                                }
                                title="Archive this announcement?"
                                description="Recipients will no longer see it in their portal. It stays here for the record."
                                confirmLabel="Archive"
                                processing={action.processing}
                                error={action.error}
                                onConfirm={(_, close) => action.run(`${url}/archive`, {}, close)}
                            />
                        )}
                        {can.publish && (
                            <ConfirmDialog
                                trigger={
                                    <Button>
                                        <Send className="size-4" /> Publish now
                                    </Button>
                                }
                                title="Publish this announcement?"
                                description={`It goes to ${preview?.total ?? 0} people now${a.sendEmail ? ', and emails are queued' : ''}. A published announcement cannot be edited.`}
                                confirmLabel="Publish"
                                processing={action.processing}
                                error={action.error}
                                onConfirm={(_, close) => action.run(`${url}/publish`, {}, close)}
                            />
                        )}
                    </div>
                }
            />
            <div className="grid gap-5 xl:grid-cols-[1fr_360px]">
                <section className="panel">
                    <div className="mb-4 flex flex-wrap items-center gap-2">
                        <StatusBadge value={a.status} />
                        {a.important && <Badge variant="danger">Important</Badge>}
                        {a.sendEmail && <Badge variant="muted">Also by email</Badge>}
                    </div>
                    <div className="text-sm leading-relaxed whitespace-pre-line">{a.body}</div>
                    <dl className="mt-6 grid gap-3 border-t pt-4 text-sm sm:grid-cols-2">
                        <div>
                            <dt className="text-xs text-muted-foreground">Audience</dt>
                            <dd>{a.audiences.join(', ')}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-muted-foreground">Classes</dt>
                            <dd>{a.targets.length ? a.targets.join(', ') : 'Whole school'}</dd>
                        </div>
                        {a.status === 'scheduled' && (
                            <div>
                                <dt className="text-xs text-muted-foreground">Scheduled for</dt>
                                <dd>{formatDate(a.publishAt, true)}</dd>
                            </div>
                        )}
                        {a.publishedAt && (
                            <div>
                                <dt className="text-xs text-muted-foreground">Published</dt>
                                <dd>
                                    {formatDate(a.publishedAt, true)}
                                    {a.publishedBy ? ` by ${a.publishedBy}` : ''}
                                </dd>
                            </div>
                        )}
                        {a.archivedAt && (
                            <div>
                                <dt className="text-xs text-muted-foreground">Archived</dt>
                                <dd>
                                    {formatDate(a.archivedAt, true)}
                                    {a.archivedBy ? ` by ${a.archivedBy}` : ''}
                                </dd>
                            </div>
                        )}
                    </dl>
                    {can.publish && (
                        <div className="mt-6 border-t pt-4">
                            {a.status === 'scheduled' ? (
                                <Button variant="outline" onClick={() => router.post(`${url}/unschedule`, {}, { preserveScroll: true })}>
                                    Remove the schedule
                                </Button>
                            ) : (
                                <ScheduleForm id={a.id} />
                            )}
                        </div>
                    )}
                </section>
                <div className="space-y-5">
                    {preview && <Preview preview={preview} />}
                    {delivery && <Delivery delivery={delivery} />}
                </div>
            </div>
        </>
    );
}
