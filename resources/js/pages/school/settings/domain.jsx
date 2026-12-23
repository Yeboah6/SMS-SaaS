import { Head } from '@inertiajs/react';
import { DomainForm } from '@/components/school-settings/domain-form';

import { PageHeader } from '@/components/shared/page-header';

export default function DomainSettings({ domain }) {
    return (
        <>
            <Head title="School address" />
            <PageHeader
                title="School address"
                description="The web address your school's people use to sign in."
                breadcrumbs={[{ title: 'School' }, { title: 'Settings', href: '/school/settings' }, { title: 'School address' }]}
            />
            <div className="panel max-w-3xl">
                <DomainForm domain={domain} action="/school/settings/domain" />
            </div>
        </>
    );
}
