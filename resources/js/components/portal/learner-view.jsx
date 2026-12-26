import { Link, router, useForm } from '@inertiajs/react';
import { CreditCard, Download } from 'lucide-react';

import { Money } from '@/components/finance/shared';
import { SelectField, TextField } from '@/components/forms/fields';
import { TimetableGrid } from '@/components/portal/timetable-grid';
import { EmptyState } from '@/components/shared/empty-state';
import { InputError } from '@/components/shared/input-error';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';
import { TabList } from '@/components/shared/tab-list';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

const TAB_LABELS = {
    overview: 'Overview',
    attendance: 'Attendance',
    results: 'Results',
    'report-cards': 'Report cards',
    timetable: 'Timetable',
    fees: 'Fees',
};

export function AttendanceStats({ summary }) {
    if (!summary || summary.total === 0) {
        return <p className="text-sm text-muted-foreground">No attendance has been recorded yet this term.</p>;
    }

    return (
        <div className="grid gap-3 sm:grid-cols-3">
            <StatCard label="Attendance rate" value={summary.rate === null ? '—' : `${summary.rate}%`} featured />
            <StatCard label="Days attended" value={`${summary.attended} / ${summary.total}`} />
            <StatCard label="Days absent" value={summary.counts?.absent ?? 0} />
        </div>
    );
}

export function ExamList({ papers }) {
    if (!papers?.length) {
        return <p className="text-sm text-muted-foreground">No examination papers are scheduled.</p>;
    }

    return (
        <ul className="divide-y">
            {papers.map((p) => (
                <li key={p.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                    <div className="min-w-0">
                        <p className="truncate font-medium">{p.subject}</p>
                        <p className="text-xs text-muted-foreground">
                            {p.examination}
                            {p.class ? ` · ${p.class}` : ''}
                            {p.venue ? ` · ${p.venue}` : ''}
                        </p>
                    </div>
                    <span className="shrink-0 text-xs text-muted-foreground">
                        {formatDate(p.date)}
                        {p.startsAt ? ` · ${p.startsAt}` : ''}
                    </span>
                </li>
            ))}
        </ul>
    );
}

function Overview({ overview, showFees, base }) {
    return (
        <div className="grid gap-5 xl:grid-cols-2">
            <section className="panel">
                <h2 className="panel-title mb-3">Attendance this term</h2>
                <AttendanceStats summary={overview.attendance} />
            </section>
            {showFees && overview.fees && (
                <section className="panel">
                    <div className="mb-3 flex items-center justify-between">
                        <h2 className="panel-title">Fees</h2>
                        <Link href={`${base}?tab=fees`} className="text-xs font-medium text-primary hover:underline">
                            Invoices and receipts
                        </Link>
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <StatCard
                            label="Balance"
                            value={<Money value={overview.fees.balance} currency={overview.fees.currency} />}
                            featured
                        />
                        <StatCard
                            label="Overdue"
                            value={<Money value={overview.fees.overdue} currency={overview.fees.currency} />}
                            hint={`${overview.fees.openInvoices} unpaid invoice(s)`}
                        />
                    </div>
                </section>
            )}
            <section className="panel">
                <h2 className="panel-title mb-2">Coming examinations</h2>
                <ExamList papers={overview.examinations} />
            </section>
        </div>
    );
}

function Attendance({ attendance }) {
    return (
        <div className="grid gap-5">
            <section className="panel">
                <h2 className="panel-title mb-3">{attendance.term ? `Attendance in ${attendance.term}` : 'Attendance'}</h2>
                <AttendanceStats summary={attendance.summary} />
            </section>
            <section className="panel !p-0">
                <h2 className="panel-title p-5 pb-0">Recent registers</h2>
                {attendance.recent.length === 0 ? (
                    <EmptyState title="No registers yet" />
                ) : (
                    <div className="table-wrap mt-3">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Mark</th>
                                </tr>
                            </thead>
                            <tbody>
                                {attendance.recent.map((row) => (
                                    <tr key={row.id}>
                                        <td>{formatDate(row.date)}</td>
                                        <td>
                                            <StatusBadge value={row.status} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>
        </div>
    );
}

function Results({ results }) {
    if (results.length === 0) {
        return <EmptyState title="No published results" description="Results appear here once the school publishes them." />;
    }

    return (
        <div className="grid gap-5">
            {results.map((exam) => (
                <section key={exam.id} className="panel !p-0">
                    <div className="flex flex-wrap items-center justify-between gap-2 p-5 pb-0">
                        <div>
                            <h2 className="panel-title">{exam.name}</h2>
                            <p className="text-xs text-muted-foreground">
                                {[exam.term, exam.year, exam.class].filter(Boolean).join(' · ')}
                            </p>
                        </div>
                        {exam.average !== null && <span className="pill">Average {exam.average}</span>}
                    </div>
                    <div className="table-wrap mt-3">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Subject</th>
                                    <th className="text-right">Score</th>
                                    <th>Grade</th>
                                    <th>Remark</th>
                                    {exam.subjects.some((s) => s.position !== null) && <th className="text-right">Position</th>}
                                </tr>
                            </thead>
                            <tbody>
                                {exam.subjects.map((s) => (
                                    <tr key={s.subject}>
                                        <td className="font-medium">{s.subject}</td>
                                        <td className="text-right tabular-nums">{s.exempt ? 'Exempt' : (s.score ?? '—')}</td>
                                        <td>{s.grade ?? '—'}</td>
                                        <td className="text-xs text-muted-foreground">{s.remark ?? ''}</td>
                                        {exam.subjects.some((x) => x.position !== null) && (
                                            <td className="text-right">{s.position ?? '—'}</td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            ))}
        </div>
    );
}

function ReportCards({ cards, base }) {
    if (cards.length === 0) {
        return <EmptyState title="No report cards" description="Report cards appear here once the school publishes them." />;
    }

    return (
        <section className="panel !p-0">
            <div className="table-wrap">
                <table className="data-table">
                    <thead>
                        <tr>
                            <th>Examination</th>
                            <th>Class</th>
                            <th>Published</th>
                            <th />
                        </tr>
                    </thead>
                    <tbody>
                        {cards.map((card) => (
                            <tr key={card.id}>
                                <td>
                                    <p className="font-medium">{card.examination}</p>
                                    <p className="text-xs text-muted-foreground">{card.term}</p>
                                </td>
                                <td>{card.class}</td>
                                <td>{formatDate(card.publishedAt)}</td>
                                <td className="text-right">
                                    <Button size="sm" variant="outline" asChild>
                                        <a href={`${base}/report-cards/${card.id}`}>
                                            <Download className="size-4" /> PDF
                                        </a>
                                    </Button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

function PayOnline({ payOnline, payUrl, currency }) {
    const form = useForm({ provider: payOnline.providers[0]?.value ?? '', email: payOnline.email ?? '', allocations: [] });
    const chosen = Object.fromEntries(form.data.allocations.map((a) => [a.invoice_id, a.amount]));
    const setAmount = (id, amount) =>
        form.setData(
            'allocations',
            amount === null
                ? form.data.allocations.filter((a) => a.invoice_id !== id)
                : [...form.data.allocations.filter((a) => a.invoice_id !== id), { invoice_id: id, amount }],
        );

    if (payOnline.providers.length === 0) {
        return (
            <section className="panel text-sm text-muted-foreground">
                Online payment is not available for this school. Please pay at the school or as the school's payment instructions describe.
            </section>
        );
    }

    if (payOnline.invoices.length === 0) {
        return null;
    }

    return (
        <form
            className="panel space-y-4"
            onSubmit={(event) => {
                event.preventDefault();
                form.post(payUrl, { preserveScroll: true });
            }}
        >
            <div>
                <h2 className="panel-title">Pay online</h2>
                <p className="mt-1 text-xs text-muted-foreground">
                    You pay on the payment provider's secure page. The school records the payment only after the provider confirms it.
                </p>
            </div>
            <ul className="divide-y rounded-xl border">
                {payOnline.invoices.map((invoice) => (
                    <li key={invoice.id} className="flex flex-wrap items-center gap-3 p-3 text-sm">
                        <label className="flex flex-1 items-center gap-2">
                            <input
                                type="checkbox"
                                checked={chosen[invoice.id] !== undefined}
                                onChange={(event) => setAmount(invoice.id, event.target.checked ? invoice.balance : null)}
                            />
                            <span className="font-medium">{invoice.number}</span>
                            <span className="text-xs text-muted-foreground">due {formatDate(invoice.dueDate)}</span>
                        </label>
                        <span className="text-xs text-muted-foreground">
                            Balance <Money value={invoice.balance} currency={currency} />
                        </span>
                        {chosen[invoice.id] !== undefined && (
                            <input
                                className="field w-32"
                                aria-label={`Amount for ${invoice.number}`}
                                value={chosen[invoice.id]}
                                inputMode="decimal"
                                onChange={(event) => setAmount(invoice.id, event.target.value)}
                            />
                        )}
                    </li>
                ))}
            </ul>
            <InputError message={form.errors.allocations ?? Object.entries(form.errors).find(([k]) => k.startsWith('allocations.'))?.[1]} />
            <div className="grid gap-4 sm:grid-cols-2">
                {payOnline.providers.length > 1 && (
                    <SelectField
                        id="provider"
                        label="Pay with"
                        value={form.data.provider}
                        options={payOnline.providers}
                        onChange={(v) => form.setData('provider', v)}
                        error={form.errors.provider}
                    />
                )}
                <TextField
                    id="email"
                    label="Email for the payment receipt"
                    type="email"
                    value={form.data.email}
                    onChange={(v) => form.setData('email', v)}
                    error={form.errors.email}
                />
            </div>
            <Button type="submit" disabled={form.processing || form.data.allocations.length === 0}>
                <CreditCard className="size-4" /> Continue to payment
            </Button>
        </form>
    );
}

function Fees({ fees, base, payOnline }) {
    const { summary, invoices, payments } = fees;

    return (
        <div className="grid gap-5">
            <div className="grid gap-3 sm:grid-cols-3">
                <StatCard label="Balance" value={<Money value={summary.balance} currency={summary.currency} />} featured />
                <StatCard label="Overdue" value={<Money value={summary.overdue} currency={summary.currency} />} />
                <StatCard
                    label="Paid"
                    value={<Money value={summary.paid} currency={summary.currency} />}
                    hint={`of ${summary.invoiced} invoiced`}
                />
            </div>
            {payOnline && <PayOnline payOnline={payOnline} payUrl={`${base}/payments`} currency={summary.currency} />}
            <section className="panel !p-0">
                <h2 className="panel-title p-5 pb-0">Invoices</h2>
                {invoices.length === 0 ? (
                    <EmptyState title="No invoices" />
                ) : (
                    <div className="table-wrap mt-3">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Invoice</th>
                                    <th>Due</th>
                                    <th className="text-right">Total</th>
                                    <th className="text-right">Balance</th>
                                    <th>Status</th>
                                    <th />
                                </tr>
                            </thead>
                            <tbody>
                                {invoices.map((i) => (
                                    <tr key={i.id}>
                                        <td>
                                            <p className="font-medium">{i.number}</p>
                                            <p className="text-xs text-muted-foreground">{[i.term, i.year].filter(Boolean).join(' · ')}</p>
                                        </td>
                                        <td>{formatDate(i.dueDate)}</td>
                                        <td className="text-right">
                                            <Money value={i.total} currency={summary.currency} />
                                        </td>
                                        <td className="text-right">
                                            <Money value={i.balance} currency={summary.currency} />
                                        </td>
                                        <td>
                                            <StatusBadge value={i.overdue ? 'overdue' : i.status} />
                                        </td>
                                        <td className="text-right">
                                            <a href={`${base}/invoices/${i.id}`} className="text-xs text-primary hover:underline">
                                                PDF
                                            </a>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>
            <section className="panel !p-0">
                <h2 className="panel-title p-5 pb-0">Payments</h2>
                {payments.length === 0 ? (
                    <EmptyState title="No payments" />
                ) : (
                    <div className="table-wrap mt-3">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Receipt</th>
                                    <th>Date</th>
                                    <th>Method</th>
                                    <th className="text-right">Amount</th>
                                    <th>Status</th>
                                    <th />
                                </tr>
                            </thead>
                            <tbody>
                                {payments.map((p) => (
                                    <tr key={p.id}>
                                        <td className="font-medium">{p.receipt}</td>
                                        <td>{formatDate(p.date)}</td>
                                        <td>
                                            {p.method}
                                            {p.online ? ' (online)' : ''}
                                        </td>
                                        <td className="text-right">
                                            <Money value={p.amount} currency={summary.currency} />
                                        </td>
                                        <td>
                                            <StatusBadge value={p.status} />
                                        </td>
                                        <td className="text-right">
                                            <a href={`${base}/receipts/${p.id}`} className="text-xs text-primary hover:underline">
                                                Receipt
                                            </a>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>
        </div>
    );
}

/**
 * One student's record in the parent portal (a child) or the student portal (the student's own): profile, then one
 * tab at a time, loaded from the server (`?tab=`). Only published results and report cards are ever sent.
 */
export function LearnerView({ base, tab, showFees, profile, overview, attendance, results, reportCards, timetable, fees, payOnline }) {
    const tabs = Object.keys(TAB_LABELS).filter((key) => key !== 'fees' || showFees);
    const open = (label) => {
        const key = Object.keys(TAB_LABELS).find((k) => TAB_LABELS[k] === label);
        router.get(base, key === 'overview' ? {} : { tab: key }, { preserveScroll: true, preserveState: true });
    };

    return (
        <>
            <section className="panel mb-5 flex flex-wrap items-center gap-x-8 gap-y-2 text-sm">
                <div>
                    <p className="text-xs text-muted-foreground">Admission number</p>
                    <p className="font-medium">{profile.admissionNumber}</p>
                </div>
                <div>
                    <p className="text-xs text-muted-foreground">Class</p>
                    <p className="font-medium">{profile.class ?? 'Not enrolled'}</p>
                </div>
                <div>
                    <p className="text-xs text-muted-foreground">Academic year</p>
                    <p className="font-medium">{profile.year ?? '—'}</p>
                </div>
                <div>
                    <p className="text-xs text-muted-foreground">Status</p>
                    <StatusBadge value={profile.status} />
                </div>
            </section>
            <div className="mb-5">
                <TabList label="Sections" tabs={tabs.map((k) => TAB_LABELS[k])} value={TAB_LABELS[tab]} onChange={open} />
            </div>
            {tab === 'overview' && overview && <Overview overview={overview} showFees={showFees} base={base} />}
            {tab === 'attendance' && attendance && <Attendance attendance={attendance} />}
            {tab === 'results' && results && <Results results={results} />}
            {tab === 'report-cards' && reportCards && <ReportCards cards={reportCards} base={base} />}
            {tab === 'timetable' && (
                <section className="panel">
                    <TimetableGrid timetable={timetable} today={new Date().getDay() || 7} />
                </section>
            )}
            {tab === 'fees' && fees && <Fees fees={fees} base={base} payOnline={payOnline} />}
        </>
    );
}
