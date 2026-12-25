import { Head } from '@inertiajs/react';

import { PurchaseForm } from '@/components/inventory/purchase-form';
import { PageHeader } from '@/components/shared/page-header';

export default function CreatePurchase({ options, today, currency }) {
    return (
        <>
            <Head title="New purchase" />
            <PageHeader
                title="New purchase"
                description="Saved as a draft. Stock is added only when you mark it received."
                breadcrumbs={[
                    { title: 'Inventory', href: '/school/inventory/items' },
                    { title: 'Purchases', href: '/school/inventory/purchases' },
                    { title: 'New' },
                ]}
            />
            <PurchaseForm
                options={options}
                today={today}
                currency={currency}
                url="/school/inventory/purchases"
                cancelHref="/school/inventory/purchases"
                submitLabel="Save draft"
            />
        </>
    );
}
