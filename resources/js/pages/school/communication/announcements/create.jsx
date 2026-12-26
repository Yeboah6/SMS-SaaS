import { Head } from '@inertiajs/react';

import { AnnouncementForm } from '@/components/communication/announcement-form';
import { PageHeader } from '@/components/shared/page-header';

export default function AnnouncementCreate({ options }) {
    return (
        <>
            <Head title="New announcement" />
            <PageHeader
                title="New announcement"
                description="Saved as a draft first. You can check who will receive it before publishing."
                breadcrumbs={[
                    { title: 'Communication' },
                    { title: 'Announcements', href: '/school/communication/announcements' },
                    { title: 'New' },
                ]}
            />
            <AnnouncementForm options={options} action="/school/communication/announcements" submitLabel="Save draft" />
        </>
    );
}
