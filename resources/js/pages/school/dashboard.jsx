import { Head, Link } from '@inertiajs/react';
import { CheckCircle2, ChevronRight } from 'lucide-react';
import { PageHeader } from '@/components/shared/page-header';
import { PlaceholderPanel } from '@/components/shared/placeholder-panel';

export default function SchoolDashboard({ setup }) {
    return (
        <>
            <Head title="School dashboard" />
            <PageHeader
                title="School dashboard"
                description="Administration workspace for school proprietors, headteachers and administrators. School features arrive in later phases."
                breadcrumbs={[{ title: 'School' }, { title: 'Dashboard' }]}
            />
            {setup?.completed && setup.reminders.length > 0 && (
                <section className="panel mb-5">
                    <div className="flex items-center gap-2">
                        <CheckCircle2 className="size-5 text-success" />
                        <h2 className="panel-title">Set-up complete</h2>
                    </div>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Some optional settings were skipped. You can configure them at any time:
                    </p>
                    <ul className="mt-3 flex flex-wrap gap-2">
                        {setup.reminders.map((reminder) => (
                            <li key={reminder.href}>
                                <Link
                                    href={reminder.href}
                                    className="inline-flex items-center gap-1 rounded-full border px-3 py-1.5 text-xs font-medium hover:bg-muted"
                                >
                                    {reminder.label} <ChevronRight className="size-3" />
                                </Link>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                <PlaceholderPanel title="School overview" description="Key information about your school will appear here." />
                <PlaceholderPanel title="Announcements" description="Messages to staff and parents will appear here." />
                <PlaceholderPanel title="Upcoming events" description="The school calendar will appear here." />
            </div>
        </>
    );
}
