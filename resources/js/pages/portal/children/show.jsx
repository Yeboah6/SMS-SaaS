import { Head, Link } from '@inertiajs/react';

import { LearnerView } from '@/components/portal/learner-view';
import { PageHeader } from '@/components/shared/page-header';

/** Parent portal: one of the signed-in guardian's own children. */
export default function ChildShow({ children, ...props }) {
    const base = `/portal/children/${props.profile.id}`;

    return (
        <>
            <Head title={props.profile.name} />
            <PageHeader
                title={props.profile.preferredName ? `${props.profile.name} (${props.profile.preferredName})` : props.profile.name}
                description="Attendance, published results, report cards, timetable and fees."
                breadcrumbs={[{ title: 'Portal', href: '/portal' }, { title: 'My children' }, { title: props.profile.name }]}
            />
            {children.length > 1 && (
                <nav className="mb-4 flex flex-wrap gap-2" aria-label="Children">
                    {children.map((child) => (
                        <Link
                            key={child.id}
                            href={`/portal/children/${child.id}`}
                            className={`rounded-full border px-3 py-1.5 text-xs font-medium ${child.id === props.profile.id ? 'border-primary bg-accent text-primary' : 'hover:bg-muted'}`}
                        >
                            {child.name}
                        </Link>
                    ))}
                </nav>
            )}
            <LearnerView base={base} {...props} />
        </>
    );
}
