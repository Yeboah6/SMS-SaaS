import { Head, Link } from '@inertiajs/react';

import { ItemForm } from '@/components/inventory/item-form';
import { PageHeader } from '@/components/shared/page-header';

export default function EditItem({ item, options, currency }) {
    return (
        <>
            <Head title={`Edit ${item.name}`} />
            <PageHeader
                title={`Edit ${item.name}`}
                description={
                    <>
                        On hand: {item.quantity}. The quantity changes only through purchases, sales and{' '}
                        <Link href="/school/inventory/adjustments/create" className="text-primary hover:underline">
                            stock adjustments
                        </Link>
                        .
                    </>
                }
                breadcrumbs={[
                    { title: 'Inventory', href: '/school/inventory/items' },
                    { title: item.name, href: `/school/inventory/items/${item.id}` },
                    { title: 'Edit' },
                ]}
            />
            <ItemForm
                initial={item.form}
                options={options}
                currency={currency}
                editing
                hasImage={item.hasImage}
                url={`/school/inventory/items/${item.id}`}
                cancelHref={`/school/inventory/items/${item.id}`}
                submitLabel="Save item"
            />
        </>
    );
}
