import { Head, Link } from '@inertiajs/react';
import { Users } from 'lucide-react';

import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { Badge } from '@/components/ui/badge';

/** Teacher portal: the teacher's profile and the classes and subjects assigned to them in this school. */
export default function TeachingClasses({ profile, classes }) {
    return (
        <>
            <Head title="My classes" />
            <PageHeader
                title="My classes"
                description="The classes and streams you teach or are class teacher of."
                breadcrumbs={[{ title: 'Portal', href: '/portal' }, { title: 'My classes' }]}
            />
            <div className="grid gap-5 xl:grid-cols-[1fr_320px]">
                <section className="panel">
                    {classes.length === 0 ? (
                        <EmptyState
                            title="No classes assigned"
                            description="When the school assigns you a class or subject, it appears here."
                        />
                    ) : (
                        <div className="grid gap-3 sm:grid-cols-2">
                            {classes.map((c) => (
                                <Link
                                    key={c.key}
                                    href={`/portal/teaching/classes/${c.classId}${c.streamId ? `?stream=${c.streamId}` : ''}`}
                                    className="rounded-xl border p-4 transition hover:border-primary/40 hover:bg-muted/40"
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <h3 className="font-semibold">{c.name}</h3>
                                        {c.classTeacher && <Badge>Class teacher</Badge>}
                                    </div>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        {c.subjects.length ? c.subjects.join(', ') : 'All subjects'}
                                    </p>
                                    <p className="mt-3 flex items-center gap-1.5 text-xs text-muted-foreground">
                                        <Users className="size-3.5" /> {c.students} student{c.students === 1 ? '' : 's'}
                                    </p>
                                </Link>
                            ))}
                        </div>
                    )}
                </section>
                {profile && (
                    <section className="panel text-sm">
                        <h2 className="panel-title mb-3">My profile</h2>
                        <dl className="grid gap-2">
                            {[
                                ['Staff number', profile.staffNumber],
                                ['Name', profile.name],
                                ['Job title', profile.jobTitle],
                                ['Department', profile.department],
                                ['Phone', profile.phone],
                                ['Email', profile.email],
                                ['Employment', [profile.employmentType, profile.employmentStatus].filter(Boolean).join(' · ')],
                                ['Qualifications', profile.qualifications],
                                ['Specialisations', profile.specializations?.join(', ')],
                            ]
                                .filter(([, value]) => value)
                                .map(([label, value]) => (
                                    <div key={label}>
                                        <dt className="text-xs text-muted-foreground">{label}</dt>
                                        <dd>{value}</dd>
                                    </div>
                                ))}
                        </dl>
                    </section>
                )}
            </div>
        </>
    );
}
