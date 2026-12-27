import { Head, Link } from '@inertiajs/react';
import {
    Boxes,
    CalendarCheck,
    ExternalLink,
    FileBarChart,
    GraduationCap,
    LayoutDashboard,
    MessageSquare,
    Users,
    UserSquare2,
    Wallet,
} from 'lucide-react';
import { useMemo, useState } from 'react';

import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { SearchBox } from '@/components/shared/search-box';
import { Button } from '@/components/ui/button';

const ICONS = {
    management: LayoutDashboard,
    students: Users,
    academics: GraduationCap,
    attendance: CalendarCheck,
    finance: Wallet,
    inventory: Boxes,
    staff: UserSquare2,
    communication: MessageSquare,
};

/**
 * Phase 14 reporting workspace: every report the user may open, by category, searchable. The list comes from the
 * server (ReportCatalogue::directory) and only holds reports the user's permissions allow; reports that live on an
 * existing page (finance, inventory, Phase 10 academic reports) link there.
 */
export default function ReportDirectory({ categories }) {
    const [query, setQuery] = useState('');
    const [category, setCategory] = useState('');
    const needle = query.trim().toLowerCase();

    const shown = useMemo(
        () =>
            categories
                .filter((c) => category === '' || c.key === category)
                .map((c) => ({
                    ...c,
                    reports: c.reports.filter(
                        (r) => needle === '' || r.title.toLowerCase().includes(needle) || r.description.toLowerCase().includes(needle),
                    ),
                }))
                .filter((c) => c.reports.length > 0),
        [categories, category, needle],
    );

    return (
        <>
            <Head title="Reports and analytics" />
            <PageHeader
                title="Reports and analytics"
                description="Worked out from the school's own records when you open them. You see the reports your role allows."
                breadcrumbs={[{ title: 'School' }, { title: 'Reports and analytics' }]}
            />
            {categories.length === 0 ? (
                <EmptyState
                    title="No reports available"
                    description="Your role does not include any report. Ask an administrator if you need one."
                />
            ) : (
                <>
                    <div className="mb-4 flex flex-wrap items-center gap-2">
                        <div className="w-full sm:w-72">
                            <SearchBox value={query} onChange={setQuery} placeholder="Search reports" />
                        </div>
                        <div role="group" aria-label="Report category" className="flex flex-wrap gap-1.5">
                            <Button size="sm" variant={category === '' ? 'default' : 'outline'} onClick={() => setCategory('')}>
                                All
                            </Button>
                            {categories.map((c) => (
                                <Button
                                    key={c.key}
                                    size="sm"
                                    variant={category === c.key ? 'default' : 'outline'}
                                    aria-pressed={category === c.key}
                                    onClick={() => setCategory(c.key)}
                                >
                                    {c.title}
                                </Button>
                            ))}
                        </div>
                    </div>
                    {shown.length === 0 ? (
                        <EmptyState title="No matching reports" description="Try another word or category." />
                    ) : (
                        <div className="space-y-6">
                            {shown.map((c) => {
                                const Icon = ICONS[c.key] ?? FileBarChart;

                                return (
                                    <section key={c.key} aria-labelledby={`category-${c.key}`}>
                                        <div className="mb-3 flex items-center gap-2">
                                            <span className="grid size-8 place-items-center rounded-xl bg-accent text-primary">
                                                <Icon className="size-4" aria-hidden="true" />
                                            </span>
                                            <div>
                                                <h2 id={`category-${c.key}`} className="panel-title">
                                                    {c.title}
                                                </h2>
                                                <p className="text-xs text-muted-foreground">{c.description}</p>
                                            </div>
                                        </div>
                                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                            {c.reports.map((r) => (
                                                <Link
                                                    key={r.href}
                                                    href={r.href}
                                                    className="panel block transition-colors hover:border-primary"
                                                >
                                                    <div className="flex items-start justify-between gap-2">
                                                        <p className="font-medium">{r.title}</p>
                                                        {!r.exportable && (
                                                            <ExternalLink
                                                                className="mt-0.5 size-3.5 shrink-0 text-muted-foreground"
                                                                aria-label="Opens its own page"
                                                            />
                                                        )}
                                                    </div>
                                                    <p className="mt-1 text-xs text-muted-foreground">{r.description}</p>
                                                </Link>
                                            ))}
                                        </div>
                                    </section>
                                );
                            })}
                        </div>
                    )}
                </>
            )}
        </>
    );
}
