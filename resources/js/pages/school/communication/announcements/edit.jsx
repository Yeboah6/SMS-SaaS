import { Head } from '@inertiajs/react';

import { AnnouncementForm } from '@/components/communication/announcement-form';
import { PageHeader } from '@/components/shared/page-header';

export default function AnnouncementEdit({ announcement, options }) {
    return (
        <>
            <Head title="Edit announcement" />
            <PageHeader
                title="Edit announcement"
                description={announcement.status === 'scheduled' ? 'Scheduled: changes apply when it is published.' : 'Draft.'}
                breadcrumbs={[
                    { title: 'Communication' },
                    { title: 'Announcements', href: '/school/communication/announcements' },
                    { title: announcement.title, href: `/school/communication/announcements/${announcement.id}` },
                    { title: 'Edit' },
                ]}
            />
            <AnnouncementForm
                announcement={announcement}
                options={options}
                action={`/school/communication/announcements/${announcement.id}`}
                method="put"
                submitLabel="Save changes"
            />
        </>
    );
}
