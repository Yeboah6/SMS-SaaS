import { Head } from '@inertiajs/react';
import { CalendarEventForm } from '@/components/academics/calendar-event-form';
import { PageHeader } from '@/components/shared/page-header';

export default function CreateCalendarEvent({ types }) {
    return (
        <>
            <Head title="Add calendar event" />
            <PageHeader
                title="Add calendar event"
                breadcrumbs={[{ title: 'Calendar', href: '/school/calendar' }, { title: 'Add event' }]}
            />
            <div className="panel max-w-3xl">
                <CalendarEventForm types={types} />
            </div>
        </>
    );
}
