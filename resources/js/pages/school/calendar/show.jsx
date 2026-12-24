import { Head, Link } from '@inertiajs/react';

import { Can } from '@/components/shared/can';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';
import { formatDate } from '@/utils/format';

export default function CalendarEventShow({ event }) {
    const action = useAction();
    const sameDay = event.startsOn === event.endsOn;

    return (
        <>
            <Head title={event.title} />
            <PageHeader
                title={event.title}
                description={sameDay ? formatDate(event.startsOn) : `${formatDate(event.startsOn)} – ${formatDate(event.endsOn)}`}
                breadcrumbs={[{ title: 'Calendar', href: `/school/calendar?month=${event.startsOn.slice(0, 7)}` }, { title: event.title }]}
                actions={
                    <Can permission="calendar.manage">
                        <Button variant="outline" asChild>
                            <Link href={`/school/calendar/${event.id}/edit`}>Edit</Link>
                        </Button>
                        <ConfirmDialog
                            trigger={<Button variant="outline">Remove</Button>}
                            title={`Remove ${event.title}?`}
                            description="The event is removed from the school calendar. This is recorded in the activity log."
                            confirmLabel="Remove event"
                            destructive
                            processing={action.processing}
                            error={action.error}
                            onConfirm={(_, close) => action.run(`/school/calendar/${event.id}`, {}, close, 'delete')}
                        />
                    </Can>
                }
            />
            <div className="panel max-w-3xl space-y-4">
                <dl className="grid gap-4 text-sm sm:grid-cols-2">
                    <div>
                        <dt className="text-xs text-muted-foreground">Type</dt>
                        <dd className="mt-1">
                            <StatusBadge value={event.eventType} />
                        </dd>
                    </div>
                    <div>
                        <dt className="text-xs text-muted-foreground">School closed</dt>
                        <dd className="mt-1 font-medium">{event.isSchoolClosed ? 'Yes – no registers on these days' : 'No'}</dd>
                    </div>
                    <div>
                        <dt className="text-xs text-muted-foreground">Academic year</dt>
                        <dd className="mt-1 font-medium">{event.academicYear ?? '—'}</dd>
                    </div>
                    <div>
                        <dt className="text-xs text-muted-foreground">Added by</dt>
                        <dd className="mt-1 font-medium">{event.createdBy ?? '—'}</dd>
                    </div>
                </dl>
                {event.description && <p className="text-sm whitespace-pre-line">{event.description}</p>}
            </div>
        </>
    );
}
