import { Head } from '@inertiajs/react';

import { LearnerView } from '@/components/portal/learner-view';
import { PageHeader } from '@/components/shared/page-header';

/** Student portal: the signed-in student's own record. */
export default function MyRecord(props) {
    return (
        <>
            <Head title="My record" />
            <PageHeader
                title={props.profile.name}
                description="Your attendance, published results, report cards and timetable."
                breadcrumbs={[{ title: 'Portal', href: '/portal' }, { title: 'My record' }]}
            />
            <LearnerView base="/portal/my" {...props} />
        </>
    );
}
