import { Head, Link } from '@inertiajs/react';

import { PageErrors } from '@/components/academics/page-errors';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';
import { useFilters } from '@/hooks/use-filters';

export default function ReportCards({ examination, cards, classes, filters, can }) {
    const f = useFilters(`/school/examinations/${examination.id}/report-cards`, filters);
    const action = useAction();
    const drafts = classes.reduce((n, c) => n + c.draft, 0);

    return (
        <>
            <Head title={`Report cards · ${examination.name}`} />
            <PageHeader
                title={`Report cards · ${examination.name}`}
                description={`${examination.term}. Drafts are for remarks; publishing a card freezes its content. Withdrawn versions are kept as history.`}
                breadcrumbs={[
                    { title: 'Examinations', href: '/school/examinations' },
                    { title: examination.name, href: `/school/examinations/${examination.id}` },
                    { title: 'Report cards' },
                ]}
                actions={
                    can.publish &&
                    drafts > 0 && (
                        <ConfirmDialog
                            trigger={<Button>Publish all drafts ({drafts})</Button>}
                            title="Publish every draft report card?"
                            description="Each card's content (results, attendance and remarks) is frozen when published. Make sure remarks are written first."
                            confirmLabel="Publish"
                            processing={action.processing}
                            error={action.error}
                            onConfirm={(_, close) => action.run(`/school/examinations/${examination.id}/report-cards/publish`, {}, close)}
                        />
                    )
                }
            />
            <PageErrors />
            {!examination.published && (
                <div className="panel mb-4 text-sm text-muted-foreground">
                    The results of this examination are not published, so there are no current report cards.
                </div>
            )}
            {classes.length > 0 && (
                <section className="panel mb-5 !p-0">
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Class</th>
                                    <th>Draft</th>
                                    <th>Published</th>
                                    {can.publish && <th className="text-right">Actions</th>}
                                </tr>
                            </thead>
                            <tbody>
                                {classes.map((c) => (
                                    <tr key={c.value}>
                                        <td className="font-medium">{c.label}</td>
                                        <td>{c.draft}</td>
                                        <td>{c.published}</td>
                                        {can.publish && (
                                            <td className="text-right">
                                                {c.draft > 0 && (
                                                    <ConfirmDialog
                                                        trigger={
                                                            <Button size="sm" variant="outline">
                                                                Publish {c.label}
                                                            </Button>
                                                        }
                                                        title={`Publish the report cards of ${c.label}?`}
                                                        description="The content of each card is frozen when published."
                                                        confirmLabel="Publish"
                                                        processing={action.processing}
                                                        error={action.error}
                                                        onConfirm={(_, close) =>
                                                            action.run(
                                                                `/school/examinations/${examination.id}/report-cards/publish`,
                                                                { school_class_id: c.value },
                                                                close,
                                                            )
                                                        }
                                                    />
                                                )}
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}
            <section className="panel !p-0">
                <div className="flex flex-wrap items-center gap-2 border-b p-4">
                    <FilterSelect label="All classes" value={f.values.class} options={classes} onChange={f.set('class')} />
                    <FilterSelect
                        label="All statuses"
                        value={f.values.status}
                        options={[
                            { value: 'draft', label: 'Draft' },
                            { value: 'published', label: 'Published' },
                        ]}
                        onChange={f.set('status')}
                    />
                </div>
                {cards.data.length === 0 ? (
                    <EmptyState title="No report cards" />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Student</th>
                                    <th>Class</th>
                                    <th>Class teacher remark</th>
                                    <th>Head remark</th>
                                    <th>Version</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {cards.data.map((c) => (
                                    <tr key={c.id}>
                                        <td>
                                            <Link href={`/school/report-cards/${c.id}`} className="font-medium hover:text-primary">
                                                {c.student}
                                            </Link>
                                            <span className="block text-xs text-muted-foreground">{c.admissionNumber}</span>
                                        </td>
                                        <td>{c.class}</td>
                                        <td>
                                            {c.hasClassTeacherRemark ? 'Written' : <span className="text-muted-foreground">Not yet</span>}
                                        </td>
                                        <td>{c.hasHeadRemark ? 'Written' : <span className="text-muted-foreground">Not yet</span>}</td>
                                        <td>{c.version}</td>
                                        <td>
                                            <StatusBadge value={c.status} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={cards.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
