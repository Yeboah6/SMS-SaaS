import { Head } from '@inertiajs/react';
import { GradingForm } from '@/components/school-settings/grading-form';

import { PageHeader } from '@/components/shared/page-header';

export default function EditGradingSystem({ system }) {
    return (
        <>
            <Head title={`Edit ${system.name}`} />
            <PageHeader
                title={`Edit ${system.name}`}
                breadcrumbs={[
                    { title: 'Settings', href: '/school/settings' },
                    { title: 'Grading', href: '/school/settings/grading' },
                    { title: system.name, href: `/school/settings/grading/${system.publicId}` },
                    { title: 'Edit' },
                ]}
            />
            <div className="panel max-w-5xl">
                <GradingForm system={system} cancelHref={`/school/settings/grading/${system.publicId}`} />
            </div>
        </>
    );
}
