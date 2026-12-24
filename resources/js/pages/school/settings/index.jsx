import { Head, Link } from '@inertiajs/react';
import {
    Bell,
    BookOpenCheck,
    Building2,
    CalendarDays,
    ChevronRight,
    ClipboardCheck,
    Globe,
    GraduationCap,
    Palette,
    Users,
    Wallet,
} from 'lucide-react';

import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';

const CARDS = [
    {
        key: 'profile',
        title: 'School profile',
        description: 'Name, type, levels, ownership, location and contacts.',
        href: '/school/settings/profile',
        icon: Building2,
    },
    {
        key: 'branding',
        title: 'Profile and branding',
        description: 'Logo, colours, motto and description.',
        href: '/school/settings/branding',
        icon: Palette,
    },
    { key: 'domain', title: 'School address', description: "The school's subdomain.", href: '/school/settings/domain', icon: Globe },
    {
        key: 'academic',
        title: 'Academic years and terms',
        description: 'Your calendar and the current year and term.',
        href: '/school/settings/academic-years',
        icon: CalendarDays,
    },
    {
        key: 'grading',
        title: 'Grading',
        description: 'Grading scales used for results.',
        href: '/school/settings/grading',
        icon: GraduationCap,
    },
    {
        key: 'people',
        title: 'People',
        description: 'Admission and staff numbering, internal identities, relationship types.',
        href: '/school/settings/people',
        icon: Users,
    },
    {
        key: 'attendance',
        title: 'Attendance',
        description: 'Days, times and statuses.',
        href: '/school/settings/attendance',
        icon: ClipboardCheck,
    },
    {
        key: 'academics',
        title: 'Academic policy',
        description: 'Shared teaching, results publishing, positions, promotion.',
        href: '/school/settings/academics',
        icon: BookOpenCheck,
    },
    {
        key: 'finance',
        title: 'Financial settings',
        description: 'Currency, fee references and receipts.',
        href: '/school/settings/finance',
        icon: Wallet,
    },
    {
        key: 'notifications',
        title: 'Notifications',
        description: 'Channels and contact details.',
        href: '/school/settings/notifications',
        icon: Bell,
    },
];

export default function SettingsIndex({ onboarding, sections }) {
    return (
        <>
            <Head title="Settings" />
            <PageHeader
                title="School settings"
                description="Configuration of your school. Changes are recorded in the school's activity log."
                breadcrumbs={[{ title: 'School' }, { title: 'Settings' }]}
            />
            {onboarding && !onboarding.completed && (
                <div className="panel mb-5 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <p className="text-sm font-medium">Set-up is {onboarding.progress}% done</p>
                        <p className="text-xs text-muted-foreground">Finish the required steps to start using the school workspace.</p>
                    </div>
                    <Button asChild>
                        <Link href="/school/onboarding">Continue set-up</Link>
                    </Button>
                </div>
            )}
            <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                {CARDS.map(({ key, title, description, href, icon: Icon }) => (
                    <Link
                        key={key}
                        href={href}
                        className="panel group flex items-start gap-3 transition hover:ring-2 hover:ring-primary/20"
                    >
                        <Icon className="mt-0.5 size-5 text-primary" />
                        <div className="min-w-0 flex-1">
                            <div className="flex items-center gap-2">
                                <h2 className="panel-title">{title}</h2>
                                <StatusBadge value={sections[key]?.configured ? 'configured' : 'not_configured'} />
                            </div>
                            <p className="mt-1 text-xs text-muted-foreground">{description}</p>
                            {sections[key]?.summary && <p className="mt-2 truncate text-xs font-medium">{sections[key].summary}</p>}
                        </div>
                        <ChevronRight className="size-4 text-muted-foreground group-hover:text-primary" />
                    </Link>
                ))}
            </div>
        </>
    );
}
