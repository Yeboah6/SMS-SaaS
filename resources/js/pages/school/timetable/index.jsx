import { Head, Link, router, useForm } from '@inertiajs/react';
import { Copy, Plus, Printer, Settings2 } from 'lucide-react';
import { useState } from 'react';

import { LessonDialog } from '@/components/academics/lesson-dialog';
import { PageErrors } from '@/components/academics/page-errors';
import { TermSelect } from '@/components/academics/term-select';
import { LessonCard, TimetableGrid } from '@/components/academics/timetable-grid';
import { Field } from '@/components/forms/fields';
import { FormDialog } from '@/components/people/form-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Segmented } from '@/components/shared/segmented';
import { Button } from '@/components/ui/button';

const VIEWS = { Class: 'class', Teacher: 'teacher', Room: 'room' };

function CopyDialog({ years, term }) {
    const form = useForm({ from_term_id: '', to_term_id: term.value });

    return (
        <FormDialog
            trigger={
                <Button variant="outline">
                    <Copy className="size-4" /> Copy from a term
                </Button>
            }
            title={`Copy lessons into ${term.label}`}
            description="Copies every lesson of another term into this term, which must have no lessons yet. Lessons that are no longer valid are skipped."
            submitLabel="Copy lessons"
            processing={form.processing}
            onSubmit={(close) => form.post('/school/timetable/copy', { preserveScroll: true, onSuccess: close })}
        >
            <Field id="from_term_id" label="Copy from" error={form.errors.from_term_id ?? form.errors.academic_term_id}>
                <TermSelect
                    id="from_term_id"
                    years={years}
                    value={form.data.from_term_id}
                    onChange={(v) => form.setData('from_term_id', v)}
                />
            </Field>
        </FormDialog>
    );
}

export default function Timetable({ term, view, filters, title, grid, years, classes, teachers, roomsList, hasPeriods, options, can }) {
    const [dialog, setDialog] = useState(null);
    const params = (patch) => Object.fromEntries(Object.entries({ ...filters, view, ...patch }).filter(([, v]) => v !== '' && v !== null));
    const go = (patch) => router.get('/school/timetable', params(patch), { preserveScroll: true });
    const streams = classes.find((c) => c.value === filters.class)?.streams ?? [];
    const selector = {
        class: { options: classes, key: 'class', label: 'Choose a class' },
        teacher: { options: teachers, key: 'teacher', label: 'Choose a teacher' },
        room: { options: roomsList, key: 'room', label: 'Choose a room' },
    }[view];

    const openNew = (day, period) =>
        setDialog({
            lesson: null,
            initial: {
                weekday: String(day.day),
                timetable_period_id: period.id,
                school_class_id: view === 'class' ? filters.class : '',
                class_stream_id: view === 'class' ? filters.stream : '',
                subject_id: '',
                staff_member_id: view === 'teacher' ? filters.teacher : '',
                timetable_room_id: view === 'room' ? filters.room : '',
                notes: '',
            },
        });
    const openLesson = (lesson) =>
        setDialog({ lesson, initial: { weekday: String(lesson.day), timetable_period_id: lesson.periodId, ...lesson.form } });

    return (
        <>
            <Head title="Timetable" />
            <PageHeader
                title="Timetable"
                description={`${term ? `${term.label} · ${term.year}` : 'No term'}. Lessons by class, teacher or room; clashes are refused before they are saved.`}
                breadcrumbs={[{ title: 'Academics' }, { title: 'Timetable' }]}
                actions={
                    <>
                        {grid && (
                            <Button variant="outline" asChild>
                                <a href={`/school/timetable/print?${new URLSearchParams(params({}))}`} target="_blank" rel="noreferrer">
                                    <Printer className="size-4" /> Print
                                </a>
                            </Button>
                        )}
                        {can.manage && term && <CopyDialog years={years} term={term} />}
                        {can.manage && (
                            <Button variant="outline" asChild>
                                <Link href="/school/timetable/setup">
                                    <Settings2 className="size-4" /> Periods and rooms
                                </Link>
                            </Button>
                        )}
                    </>
                }
            />
            <PageErrors />
            <section className="panel !p-0">
                <div className="flex flex-wrap items-center gap-2 border-b p-4">
                    <TermSelect years={years} value={filters.term} onChange={(v) => go({ term: v })} className="field !w-auto" />
                    <Segmented
                        label="View"
                        options={Object.keys(VIEWS)}
                        value={Object.keys(VIEWS).find((k) => VIEWS[k] === view)}
                        onChange={(label) => go({ view: VIEWS[label], class: '', stream: '', teacher: '', room: '' })}
                    />
                    <FilterSelect
                        label={selector.label}
                        value={filters[selector.key]}
                        options={selector.options}
                        onChange={(v) => go({ [selector.key]: v, stream: '' })}
                    />
                    {view === 'class' && streams.length > 0 && (
                        <FilterSelect label="Whole class" value={filters.stream} options={streams} onChange={(v) => go({ stream: v })} />
                    )}
                </div>
                {!hasPeriods ? (
                    <EmptyState title="No periods yet" description="Set up the school day's periods and breaks first.">
                        {can.manage && (
                            <Button asChild>
                                <Link href="/school/timetable/setup">Set up periods</Link>
                            </Button>
                        )}
                    </EmptyState>
                ) : !term ? (
                    <EmptyState title="No term" description="Add an academic year with terms in Settings." />
                ) : !grid ? (
                    <EmptyState title={`${selector.label} to see the timetable`} />
                ) : (
                    <div className="p-4">
                        <h2 className="panel-title mb-3">{title}</h2>
                        <TimetableGrid
                            grid={grid}
                            renderCell={(day, period, lessons) => (
                                <div className="space-y-1">
                                    {lessons.map((lesson) =>
                                        can.manage ? (
                                            <button
                                                key={lesson.id}
                                                type="button"
                                                className="block w-full hover:opacity-80"
                                                onClick={() => openLesson(lesson)}
                                            >
                                                <LessonCard lesson={lesson} view={view} />
                                            </button>
                                        ) : (
                                            <LessonCard key={lesson.id} lesson={lesson} view={view} />
                                        ),
                                    )}
                                    {can.manage && term.status !== 'closed' && (lessons.length === 0 || view === 'class') && (
                                        <button
                                            type="button"
                                            onClick={() => openNew(day, period)}
                                            className="flex w-full items-center justify-center rounded-lg border border-dashed p-1 text-xs text-muted-foreground hover:border-primary hover:text-primary"
                                            aria-label={`Add lesson on ${day.name}, ${period.name}`}
                                        >
                                            <Plus className="size-3" />
                                        </button>
                                    )}
                                </div>
                            )}
                        />
                    </div>
                )}
            </section>
            {can.manage && grid && dialog && (
                <LessonDialog
                    key={
                        dialog.lesson ? `lesson-${dialog.lesson.id}` : `new-${dialog.initial.weekday}-${dialog.initial.timetable_period_id}`
                    }
                    open={Boolean(dialog)}
                    onOpenChange={(o) => !o && setDialog(null)}
                    initial={dialog.initial}
                    lesson={dialog.lesson}
                    termId={term.value}
                    days={grid.days}
                    periods={grid.periods}
                    classes={classes}
                    classSubjects={options.classSubjects}
                    teachers={teachers}
                    rooms={options.rooms}
                />
            )}
        </>
    );
}
