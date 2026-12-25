import { Head } from '@inertiajs/react';

import { DiscountForm } from '@/components/finance/discount-form';
import { PageHeader } from '@/components/shared/page-header';

export default function EditDiscount({ discount, options, currency }) {
    return (
        <>
            <Head title={`Edit ${discount.name}`} />
            <PageHeader
                title={`Edit ${discount.name}`}
                description="A discount can be changed only while it waits for a decision."
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Discounts', href: '/school/finance/discounts' },
                    { title: discount.name, href: `/school/finance/discounts/${discount.id}` },
                    { title: 'Edit' },
                ]}
            />
            <DiscountForm
                initial={discount.form}
                student={discount.student}
                options={options}
                currency={currency}
                url={`/school/finance/discounts/${discount.id}`}
                method="put"
                cancelHref={`/school/finance/discounts/${discount.id}`}
                submitLabel="Save discount"
            />
        </>
    );
}
