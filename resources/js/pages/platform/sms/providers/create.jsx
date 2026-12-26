import { Head } from '@inertiajs/react';

import { ProviderForm } from '@/components/sms/provider-form';
import { PageHeader } from '@/components/shared/page-header';

export default function SmsProviderCreate({ drivers }) {
    return (
        <>
            <Head title="Add SMS provider" />
            <PageHeader
                title="Add SMS provider"
                description="The provider is saved switched off. Switch it on after its credentials are complete."
                breadcrumbs={[
                    { title: 'Platform' },
                    { title: 'SMS', href: '/platform/sms' },
                    { title: 'Providers', href: '/platform/sms/providers' },
                    { title: 'Add' },
                ]}
            />
            <section className="panel max-w-3xl">
                <ProviderForm drivers={drivers} action="/platform/sms/providers" />
            </section>
        </>
    );
}
