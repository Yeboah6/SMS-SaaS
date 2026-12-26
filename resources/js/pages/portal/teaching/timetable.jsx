import { Head } from '@inertiajs/react';

import { TimetableGrid } from '@/components/portal/timetable-grid';
import { PageHeader } from '@/components/shared/page-header';

/** Teacher portal: the teacher's own lessons this term, by week or by day. */
export default function TeachingTimetable({ timetable }) {
    return (
        <>
            <Head title="My timetable" />
            <PageHeader
                title="My timetable"
                description="Your lessons this term."
                breadcrumbs={[{ title: 'Portal', href: '/portal' }, { title: 'My timetable' }]}
            />
            <section className="panel">
                <TimetableGrid timetable={timetable} today={timetable?.today} />
            </section>
        </>
    );
}
