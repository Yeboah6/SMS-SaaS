import { Head } from '@inertiajs/react';

import { PurchaseTable } from '@/components/sms/panels';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { useFilters } from '@/hooks/use-filters';

/** Every add-on purchase request across schools, with its invoice, payment and status. */
export default function AddonPurchases({ purchases, filters, types, statuses }) {
    const f = useFilters('/platform/addons/purchases', filters);

    return (
        <>
            <Head title="Add-on purchases" />
            <PageHeader
                title="Add-on purchases"
                description="Requests from schools. An add-on counts only after its payment was verified with the provider."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Usage and add-ons', href: '/platform/addons' }, { title: 'Purchases' }]}
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <FilterSelect label="All types" value={f.values.type} options={types} onChange={f.set('type')} />
                    <FilterSelect label="All statuses" value={f.values.status} options={statuses} onChange={f.set('status')} />
                </div>
                <PurchaseTable rows={purchases.data} showSchool empty="No add-on has been requested yet." />
                <Pagination meta={purchases.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
