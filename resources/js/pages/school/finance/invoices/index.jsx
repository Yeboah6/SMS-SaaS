import { Head, Link } from '@inertiajs/react';
import { FilePlus2, Plus } from 'lucide-react';

import { Money, StudentCell } from '@/components/finance/shared';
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

export default function Invoices({ invoices, filters, options }) {
    const f = useFilters('/school/finance/invoices', filters);

    return (
        <>
            <Head title="Invoices" />
            <PageHeader
                title="Invoices"
                description="School-fee invoices, extra charges and sale invoices. Cancelled invoices stay on record."
                breadcrumbs={[{ title: 'School finance', href: '/school/finance' }, { title: 'Invoices' }]}
                actions={
                    <Can permission="finance.invoices.manage">
                        <Button asChild variant="outline">
                            <Link href="/school/finance/invoices/create">
                                <Plus className="size-4" /> Extra charge
                            </Link>
                        </Button>
                        <Button asChild>
                            <Link href="/school/finance/invoices/generate">
                                <FilePlus2 className="size-4" /> Generate invoices
                            </Link>
                        </Button>
                    </Can>
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <SearchBox value={f.values.search} onChange={f.set('search', 300)} placeholder="Invoice number or student" />
                    <FilterSelect label="All statuses" value={f.values.status} options={options.statuses} onChange={f.set('status')} />
                    <FilterSelect label="All kinds" value={f.values.kind} options={options.kinds} onChange={f.set('kind')} />
                    <FilterSelect label="All classes" value={f.values.class} options={options.classes} onChange={f.set('class')} />
                    <select
                        className="field !w-auto"
                        aria-label="Term"
                        value={f.values.term}
                        onChange={(e) => f.set('term')(e.target.value)}
                    >
                        <option value="">Any term</option>
                        {options.terms.map((t) => (
                            <option key={t.value} value={t.value}>
                                {t.label}
                            </option>
                        ))}
                    </select>
                </div>
                {invoices.data.length === 0 ? (
                    <EmptyState
                        title="No invoices found"
                        description="Generate invoices from the active fee structures, or add an extra charge for one student."
                    />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Invoice</th>
                                    <th>Student</th>
                                    <th>Period</th>
                                    <th>Due</th>
                                    <th className="text-right">Total</th>
                                    <th className="text-right">Balance</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {invoices.data.map((i) => (
                                    <tr key={i.id}>
                                        <td>
                                            <Link href={`/school/finance/invoices/${i.id}`} className="font-medium hover:text-primary">
                                                {i.number}
                                            </Link>
                                            <p className="text-xs text-muted-foreground">{i.kindLabel}</p>
                                        </td>
                                        <td>
                                            <StudentCell student={{ ...i.student, class: i.class }} />
                                        </td>
                                        <td className="text-xs">{i.term ?? '—'}</td>
                                        <td className="text-xs">{formatDate(i.dueDate)}</td>
                                        <td className="text-right">
                                            <Money value={i.total} currency={i.currency} />
                                        </td>
                                        <td className="text-right">
                                            <Money value={i.balance} currency={i.currency} />
                                        </td>
                                        <td>
                                            <StatusBadge value={i.status} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={invoices.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
