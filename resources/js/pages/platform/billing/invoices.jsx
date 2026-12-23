import { Head } from '@inertiajs/react';
import { BillingNav } from '@/components/billing/billing-nav';
import { InvoicesTable } from '@/components/billing/tables';

import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { useFilters } from '@/hooks/use-filters';

export default function BillingInvoices({ invoices, filters, statuses }) {
    const f = useFilters('/platform/billing/invoices', filters);

    return (
        <>
            <Head title="Invoices" />
            <PageHeader
                title="Invoices"
                description="Invoices are issued automatically for every subscription payment request."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Billing', href: '/platform/billing' }, { title: 'Invoices' }]}
            />
            <BillingNav />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.q} onChange={f.set('q', 300)} placeholder="Search invoice number or school" />
                    <FilterSelect label="Status" value={f.values.status} options={statuses} onChange={f.set('status')} />
                </div>
                <div className="p-4">
                    <InvoicesTable invoices={invoices.data} side="platform" />
                </div>
                <Pagination meta={invoices.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
