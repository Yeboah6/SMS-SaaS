import { Head } from '@inertiajs/react';

import { ItemForm } from '@/components/inventory/item-form';
import { PageHeader } from '@/components/shared/page-header';

export default function CreateItem({ options, canSetOpening, currency }) {
    return (
        <>
            <Head title="New item" />
            <PageHeader
                title="New item"
                description="Something the school stocks and sells: exercise books, textbooks, stationery and so on."
                breadcrumbs={[{ title: 'Inventory', href: '/school/inventory/items' }, { title: 'New item' }]}
            />
            <ItemForm
                options={options}
                currency={currency}
                canSetOpening={canSetOpening}
                url="/school/inventory/items"
                cancelHref="/school/inventory/items"
                submitLabel="Add item"
            />
        </>
    );
}
