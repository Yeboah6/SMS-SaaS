import { Head } from '@inertiajs/react';
import { BillingNav } from '@/components/billing/billing-nav';
import { PaymentsTable } from '@/components/billing/tables';

import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { useFilters } from '@/hooks/use-filters';

export default function BillingPayments({ payments, filters, statuses, providers }) {
    const f = useFilters('/platform/billing/payments', filters);

    return (
        <>
            <Head title="Transactions" />
            <PageHeader
                title="Transactions"
                description="Every payment, with its provider references and status."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Billing', href: '/platform/billing' }, { title: 'Transactions' }]}
            />
            <BillingNav />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.q} onChange={f.set('q', 300)} placeholder="Search reference, transaction id or school" />
                    <FilterSelect label="Status" value={f.values.status} options={statuses} onChange={f.set('status')} />
                    <FilterSelect label="Provider" value={f.values.provider} options={providers} onChange={f.set('provider')} />
                    <FilterSelect
                        label="Review"
                        value={f.values.review}
                        options={[
                            { value: 'review', label: 'Needs review' },
                            { value: 'resolved', label: 'Review closed' },
                        ]}
                        onChange={f.set('review')}
                    />
                </div>
                <div className="p-4">
                    <PaymentsTable payments={payments.data} side="platform" />
                </div>
                <Pagination meta={payments.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
