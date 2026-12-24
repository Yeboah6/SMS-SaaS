import { Head, Link, useForm } from '@inertiajs/react';

import { PageErrors } from '@/components/academics/page-errors';
import { RegisterSheet } from '@/components/academics/register-sheet';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';

export default function TakeRegister({ register, students, statuses, can, problem }) {
    const form = useForm({
        school_class_id: register.class.id,
        class_stream_id: register.stream?.id ?? '',
        date: register.date,
        marks: {},
    });
    const title = `${register.class.name}${register.stream ? ` ${register.stream.name}` : ''}`;
    const unmarked = students.filter((s) => !form.data.marks[s.id]?.status).length;
    const blocked = Boolean(problem) || !can.record;

    const submit = (e) => {
        e.preventDefault();
        form.post('/school/attendance');
    };

    return (
        <>
            <Head title={`Register · ${title}`} />
            <PageHeader
                title={`Register · ${title}`}
                description={`${register.dateLabel} · ${register.term}`}
                breadcrumbs={[{ title: 'Class registers', href: '/school/attendance' }, { title: title }]}
            />
            {problem && <div className="panel mb-4 border-warning text-sm">{problem}</div>}
            {!problem && !can.record && (
                <div className="panel mb-4 text-sm text-muted-foreground">
                    This register has not been taken. You can view it, but only the class's teachers (or staff with access to all classes)
                    can take it.
                </div>
            )}
            <PageErrors except={['marks']} />
            <form onSubmit={submit}>
                <section className="panel !p-0">
                    <RegisterSheet
                        students={students}
                        statuses={statuses}
                        marks={form.data.marks}
                        onChange={(marks) => form.setData('marks', marks)}
                        disabled={blocked}
                        errors={form.errors}
                    />
                    <div className="flex flex-wrap items-center justify-between gap-3 border-t p-4">
                        <p className="text-xs text-muted-foreground">
                            {unmarked > 0
                                ? `${unmarked} student${unmarked === 1 ? '' : 's'} not marked yet. Every student needs a status.`
                                : 'Everyone is marked.'}
                        </p>
                        <div className="flex gap-2">
                            <Button variant="outline" asChild>
                                <Link href="/school/attendance">Cancel</Link>
                            </Button>
                            <Button type="submit" disabled={blocked || form.processing || students.length === 0 || unmarked > 0}>
                                {form.processing ? 'Saving…' : 'Save register'}
                            </Button>
                        </div>
                    </div>
                </section>
            </form>
        </>
    );
}
