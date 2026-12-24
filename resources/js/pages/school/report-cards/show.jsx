import { Head, Link, useForm } from '@inertiajs/react';
import { Download, Printer } from 'lucide-react';

import { PageErrors } from '@/components/academics/page-errors';
import { TextareaField } from '@/components/forms/fields';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

const dash = (v) => (v === null || v === undefined || v === '' ? '—' : v);

function RemarksForm({ card, remarks, subjects, can, maxRemark, maxSubjectRemark }) {
    const form = useForm({
        ...(can.classTeacherRemark ? { class_teacher_remark: remarks.class_teacher_remark } : {}),
        ...(can.headRemark ? { head_remark: remarks.head_remark } : {}),
        ...(can.subjectRemarks.length
            ? { subject_remarks: Object.fromEntries(can.subjectRemarks.map((id) => [id, remarks.subject_remarks[id] ?? ''])) }
            : {}),
    });

    if (!can.classTeacherRemark && !can.headRemark && can.subjectRemarks.length === 0) {
        return null;
    }

    return (
        <form
            className="panel space-y-4 print:hidden"
            onSubmit={(e) => {
                e.preventDefault();
                form.put(`/school/report-cards/${card.id}/remarks`, { preserveScroll: true });
            }}
        >
            <h2 className="panel-title">Remarks</h2>
            {can.subjectRemarks.map((id) => (
                <TextareaField
                    key={id}
                    id={`subject-remark-${id}`}
                    label={`${subjects.find((s) => s.id === id)?.name ?? 'Subject'} remark`}
                    rows={2}
                    maxLength={maxSubjectRemark}
                    optional
                    value={form.data.subject_remarks[id]}
                    onChange={(v) => form.setData('subject_remarks', { ...form.data.subject_remarks, [id]: v })}
                    error={form.errors[`subject_remarks.${id}`]}
                />
            ))}
            {can.classTeacherRemark && (
                <TextareaField
                    id="class_teacher_remark"
                    label="Class teacher's remark"
                    rows={3}
                    maxLength={maxRemark}
                    optional
                    value={form.data.class_teacher_remark}
                    onChange={(v) => form.setData('class_teacher_remark', v)}
                    error={form.errors.class_teacher_remark}
                />
            )}
            {can.headRemark && (
                <TextareaField
                    id="head_remark"
                    label="Head's remark"
                    rows={3}
                    maxLength={maxRemark}
                    optional
                    value={form.data.head_remark}
                    onChange={(v) => form.setData('head_remark', v)}
                    error={form.errors.head_remark}
                />
            )}
            <div className="flex justify-end">
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : 'Save remarks'}
                </Button>
            </div>
        </form>
    );
}

export default function ReportCardShow({ card, content, remarks, subjects, can, maxRemark, maxSubjectRemark }) {
    const s = content.summary;
    const a = content.attendance;

    return (
        <>
            <Head title={`Report card · ${content.student.name}`} />
            <div className="print:hidden">
                <PageHeader
                    title={`Report card · ${content.student.name}`}
                    description={`${content.examination} · ${content.term} ${content.academicYear} · version ${card.version}`}
                    breadcrumbs={[
                        { title: 'Examinations', href: '/school/examinations' },
                        ...(card.examinationId
                            ? [{ title: 'Report cards', href: `/school/examinations/${card.examinationId}/report-cards` }]
                            : []),
                        { title: content.student.name },
                    ]}
                    actions={
                        <div className="flex flex-wrap items-center gap-2">
                            <StatusBadge value={card.status} />
                            <Button variant="outline" onClick={() => window.print()}>
                                <Printer className="size-4" /> Print
                            </Button>
                            <Button variant="outline" asChild>
                                <a href={`/school/report-cards/${card.id}/pdf`}>
                                    <Download className="size-4" /> PDF
                                </a>
                            </Button>
                        </div>
                    }
                />
                <PageErrors except={['class_teacher_remark', 'head_remark', 'subject_remarks']} />
                {card.status === 'draft' && (
                    <p className="mb-4 text-xs text-muted-foreground">
                        Draft: the content below is calculated live and becomes fixed when the card is published.
                    </p>
                )}
            </div>
            <div className="grid gap-5 xl:grid-cols-[1fr_360px]">
                <article className="panel space-y-5 print:border-0 print:shadow-none">
                    <header
                        className="border-b pb-4 text-center"
                        style={content.school.primaryColor ? { borderColor: content.school.primaryColor } : undefined}
                    >
                        <h2 className="text-xl font-semibold">{content.school.name}</h2>
                        {content.school.motto && <p className="text-xs text-muted-foreground italic">{content.school.motto}</p>}
                        <p className="text-xs text-muted-foreground">
                            {[content.school.address, content.school.phone, content.school.email].filter(Boolean).join(' · ')}
                        </p>
                        <p className="mt-3 text-sm font-semibold tracking-wide uppercase">
                            {card.status === 'draft' && 'Draft · '}Report card
                        </p>
                        <p className="text-xs">
                            {content.examination} · {content.term} · {content.academicYear}
                        </p>
                    </header>
                    <dl className="grid gap-3 text-sm sm:grid-cols-4">
                        <div>
                            <dt className="text-xs text-muted-foreground">Student</dt>
                            <dd className="font-medium">{content.student.name}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-muted-foreground">Admission no.</dt>
                            <dd className="font-medium">{content.student.admissionNumber}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-muted-foreground">Class</dt>
                            <dd className="font-medium">{content.class}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-muted-foreground">Position</dt>
                            <dd className="font-medium">{s.position ? `${s.position} of ${s.classSize}` : '—'}</dd>
                        </div>
                    </dl>
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Subject</th>
                                    {content.subjects[0]?.components.map((c) => (
                                        <th key={c.name}>
                                            {c.name}
                                            <span className="block text-[11px] font-normal">/{Number(c.max)}</span>
                                        </th>
                                    ))}
                                    <th>Score</th>
                                    <th>Grade</th>
                                    <th>Remark</th>
                                    {s.position !== null && <th>Pos.</th>}
                                </tr>
                            </thead>
                            <tbody>
                                {content.subjects.map((sub) => (
                                    <tr key={sub.subject}>
                                        <td className="font-medium">
                                            {sub.subject}
                                            {sub.teacherRemark && (
                                                <span className="block text-xs font-normal text-muted-foreground">{sub.teacherRemark}</span>
                                            )}
                                        </td>
                                        {sub.components.map((c) => (
                                            <td key={c.name}>
                                                {c.status === 'scored'
                                                    ? dash(c.score)
                                                    : c.status === 'absent'
                                                      ? 'Abs'
                                                      : c.status === 'exempt'
                                                        ? 'Ex'
                                                        : '—'}
                                            </td>
                                        ))}
                                        <td className="font-semibold">{sub.exempt ? 'Exempt' : dash(sub.score)}</td>
                                        <td>{dash(sub.grade)}</td>
                                        <td>{dash(sub.gradeRemark ?? sub.gradeDescription)}</td>
                                        {s.position !== null && <td>{dash(sub.position)}</td>}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <dl className="grid gap-3 text-sm sm:grid-cols-4">
                        <div>
                            <dt className="text-xs text-muted-foreground">Average</dt>
                            <dd className="text-lg font-semibold">{dash(s.average)}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-muted-foreground">Total</dt>
                            <dd className="font-medium">{dash(s.total)}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-muted-foreground">Grade point average</dt>
                            <dd className="font-medium">{dash(s.gradePointAverage)}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-muted-foreground">Subjects passed</dt>
                            <dd className="font-medium">
                                {s.passed} of {s.subjects}
                                {s.incomplete > 0 && <span className="block text-xs text-warning">{s.incomplete} incomplete</span>}
                            </dd>
                        </div>
                    </dl>
                    <div className="rounded-xl border p-3 text-sm">
                        <p className="text-xs text-muted-foreground">Attendance this term</p>
                        <p className="font-medium">
                            {a.total === 0
                                ? 'No registers recorded.'
                                : `Present ${a.attended} of ${a.total} days (${a.rate}%) · absent ${a.counts.absent ?? 0} · late ${a.counts.late ?? 0}`}
                        </p>
                    </div>
                    <div className="grid gap-3 text-sm sm:grid-cols-2">
                        <div className="rounded-xl border p-3">
                            <p className="text-xs text-muted-foreground">Class teacher</p>
                            <p className="mt-1 whitespace-pre-line">{dash(content.remarks.classTeacher)}</p>
                            {content.remarks.classTeacherBy && (
                                <p className="mt-1 text-xs text-muted-foreground">— {content.remarks.classTeacherBy}</p>
                            )}
                        </div>
                        <div className="rounded-xl border p-3">
                            <p className="text-xs text-muted-foreground">Head</p>
                            <p className="mt-1 whitespace-pre-line">{dash(content.remarks.head)}</p>
                            {content.remarks.headBy && <p className="mt-1 text-xs text-muted-foreground">— {content.remarks.headBy}</p>}
                        </div>
                    </div>
                    {content.gradingKey?.length > 0 && (
                        <div className="text-xs text-muted-foreground">
                            <p className="font-medium">Grading key ({content.gradingSystem})</p>
                            <p>
                                {content.gradingKey
                                    .map((g) => `${g.code} ${g.range}${g.description ? ` ${g.description}` : ''}`)
                                    .join(' · ')}
                            </p>
                        </div>
                    )}
                    {card.status === 'published' && card.publishedAt && (
                        <p className="text-xs text-muted-foreground">Published {formatDate(card.publishedAt, true)}.</p>
                    )}
                </article>
                {remarks && (
                    <RemarksForm
                        card={card}
                        remarks={remarks}
                        subjects={subjects}
                        can={can}
                        maxRemark={maxRemark}
                        maxSubjectRemark={maxSubjectRemark}
                    />
                )}
            </div>
            <p className="mt-4 text-xs text-muted-foreground print:hidden">
                <Link href="/school/examinations" className="hover:text-primary">
                    Back to examinations
                </Link>
            </p>
        </>
    );
}
