import { Head } from '@inertiajs/react';
import { GradingForm } from '@/components/school-settings/grading-form';
import { PageHeader } from '@/components/shared/page-header';

export default function CreateGradingSystem() {
    return (
        <>
            <Head title="New grading system" />
            <PageHeader
                title="New grading system"
                breadcrumbs={[
                    { title: 'Settings', href: '/school/settings' },
                    { title: 'Grading', href: '/school/settings/grading' },
                    { title: 'New' },
                ]}
            />
            <div className="panel max-w-5xl">
                <GradingForm cancelHref="/school/settings/grading" />
            </div>
        </>
    );
}
