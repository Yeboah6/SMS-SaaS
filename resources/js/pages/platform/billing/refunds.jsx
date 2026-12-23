import { Head, router } from '@inertiajs/react';
import { BillingNav } from '@/components/billing/billing-nav';
import { RefundsTable } from '@/components/billing/tables';

import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

export default function BillingRefunds({ refunds, filters, statuses, canRefund }) {
    const f = useFilters('/platform/billing/refunds', filters);

    return (
        <>
            <Head title="Refunds" />
            <PageHeader
                title="Refunds"
                description="Refunds are requested from a payment's page and processed by the provider that took the payment. Refunds never change a school's subscription automatically."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Billing', href: '/platform/billing' }, { title: 'Refunds' }]}
            />
            <BillingNav />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <FilterSelect label="Status" value={f.values.status} options={statuses} onChange={f.set('status')} />
                </div>
                <div className="p-4">
                    <RefundsTable
                        refunds={refunds.data}
                        withSchool
                        renderAction={(refund) =>
                            canRefund &&
                            ['pending', 'processing'].includes(refund.status) &&
                            refund.providerRefundReference && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() =>
                                        router.post(`/platform/billing/refunds/${refund.id}/refresh`, {}, { preserveScroll: true })
                                    }
                                >
                                    Check status
                                </Button>
                            )
                        }
                    />
                </div>
                <Pagination meta={refunds.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
