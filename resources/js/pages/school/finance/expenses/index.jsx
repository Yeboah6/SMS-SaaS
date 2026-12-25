import { Head, Link } from '@inertiajs/react';
import { FolderTree, Plus } from 'lucide-react';

import { Money } from '@/components/finance/shared';
import { PeriodFilter } from '@/components/finance/period-filter';
import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { SearchBox } from '@/components/shared/search-box';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

export default function Expenses({ expenses, approvedTotal, filters, options, currency }) {
    const f = useFilters('/school/finance/expenses', filters);

    return (
        <>
            <Head title="Expenses" />
            <PageHeader
                title="Expenses"
                description="Money the school spends. Only approved expenses count in reports; mistakes are voided with a reason, never deleted."
                breadcrumbs={[{ title: 'School finance', href: '/school/finance' }, { title: 'Expenses' }]}
                actions={
                    <>
                        <Button asChild variant="outline">
                            <Link href="/school/finance/expense-categories">
                                <FolderTree className="size-4" /> Categories
                            </Link>
                        </Button>
                        <Can permission="finance.expenses.manage">
                            <Button asChild>
                                <Link href="/school/finance/expenses/create">
                                    <Plus className="size-4" /> Record expense
                                </Link>
                            </Button>
                        </Can>
                    </>
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Reference, description or payee" />
                    <FilterSelect label="All statuses" value={f.values.status} options={options.statuses} onChange={f.set('status')} />
                    <FilterSelect
                        label="All categories"
                        value={f.values.category}
                        options={options.categories}
                        onChange={f.set('category')}
                    />
                    <PeriodFilter values={f.values} years={options.years} onChange={f.setMany} />
                </div>
                <p className="border-b px-4 py-2 text-xs text-muted-foreground">
                    Approved in this view: <Money className="font-semibold text-foreground" value={approvedTotal} currency={currency} />
                </p>
                {expenses.data.length === 0 ? (
                    <EmptyState title="No expenses found" description="Recorded expenses appear here with their approval status." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Expense</th>
                                    <th>Category</th>
                                    <th>Date</th>
                                    <th>Payee</th>
                                    <th className="text-right">Amount</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {expenses.data.map((e) => (
                                    <tr key={e.id}>
                                        <td>
                                            <Link href={`/school/finance/expenses/${e.id}`} className="font-medium hover:text-primary">
                                                {e.reference}
                                            </Link>
                                            <p className="max-w-xs truncate text-xs text-muted-foreground">{e.description}</p>
                                        </td>
                                        <td className="text-xs">{e.category ?? '—'}</td>
                                        <td className="text-xs">{formatDate(e.date)}</td>
                                        <td className="text-xs">{e.payee ?? '—'}</td>
                                        <td className="text-right">
                                            <Money value={e.amount} currency={e.currency} />
                                        </td>
                                        <td>
                                            <StatusBadge value={e.status} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={expenses.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
