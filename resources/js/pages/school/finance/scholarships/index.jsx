import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { reductionLabel, SimpleTable } from '@/components/finance/shared';
import { Can } from '@/components/shared/can';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';

export default function Scholarships({ scholarships, currency }) {
    return (
        <>
            <Head title="Scholarships" />
            <PageHeader
                title="Scholarships"
                description="Scholarship schemes and the students awarded them. Each award is approved separately and has its own period."
                breadcrumbs={[{ title: 'School finance', href: '/school/finance' }, { title: 'Scholarships' }]}
                actions={
                    <Can permission="finance.scholarships.manage">
                        <Button asChild>
                            <Link href="/school/finance/scholarships/create">
                                <Plus className="size-4" /> New scholarship
                            </Link>
                        </Button>
                    </Can>
                }
            />
            <section className="panel">
                <SimpleTable
                    rows={scholarships}
                    empty={{ title: 'No scholarships', description: 'Create a scholarship, then award it to students.' }}
                    columns={[
                        {
                            key: 'name',
                            label: 'Scholarship',
                            render: (s) => (
                                <>
                                    <Link href={`/school/finance/scholarships/${s.id}`} className="font-medium hover:text-primary">
                                        {s.name}
                                    </Link>
                                    {s.sponsor && <p className="text-xs text-muted-foreground">{s.sponsor}</p>}
                                </>
                            ),
                        },
                        {
                            key: 'value',
                            label: 'Covers',
                            render: (s) => `${reductionLabel(s.type, s.value, currency)} of ${s.category ?? 'all fees'}`,
                        },
                        { key: 'approved', label: 'Awarded', align: 'right' },
                        { key: 'pending', label: 'Waiting', align: 'right' },
                        { key: 'status', label: 'Status', render: (s) => <StatusBadge value={s.status} /> },
                    ]}
                />
            </section>
        </>
    );
}
