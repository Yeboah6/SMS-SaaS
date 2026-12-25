import { Head } from '@inertiajs/react';

import { DiscountForm } from '@/components/finance/discount-form';
import { PageHeader } from '@/components/shared/page-header';

export default function CreateDiscount({ options, currency }) {
    return (
        <>
            <Head title="New discount" />
            <PageHeader
                title="New discount"
                description="It applies once approved by someone else with approval rights, to invoices generated after that."
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Discounts', href: '/school/finance/discounts' },
                    { title: 'New' },
                ]}
            />
            <DiscountForm
                options={options}
                currency={currency}
                url="/school/finance/discounts"
                cancelHref="/school/finance/discounts"
                submitLabel="Record discount"
            />
        </>
    );
}
