import { Head } from '@inertiajs/react';
import { CalendarEventForm } from '@/components/academics/calendar-event-form';
import { PageHeader } from '@/components/shared/page-header';

export default function EditCalendarEvent({ event, types }) {
    return (
        <>
            <Head title={`Edit ${event.title}`} />
            <PageHeader
                title={`Edit ${event.title}`}
                breadcrumbs={[
                    { title: 'Calendar', href: '/school/calendar' },
                    { title: event.title, href: `/school/calendar/${event.id}` },
                    { title: 'Edit' },
                ]}
            />
            <div className="panel max-w-3xl">
                <CalendarEventForm event={event} types={types} />
            </div>
        </>
    );
}
