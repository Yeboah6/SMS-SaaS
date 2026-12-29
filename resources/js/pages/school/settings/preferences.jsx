import { Head } from '@inertiajs/react';
import { PreferencesForm } from '@/components/school-settings/preferences-form';

import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';

const TITLES = {
    attendance: {
        title: 'Attendance',
        description: 'How your school runs attendance: school days, times and the statuses used on registers.',
    },
    academics: {
        title: 'Academic policy',
        description: 'Subject teaching, publishing results, positions and promotion thresholds.',
    },
    finance: {
        title: 'Financial settings',
        description: "Preferences for your school's own fee management (separate from your platform subscription).",
    },
    notifications: {
        title: 'Notifications',
        description: "Channels and contacts for school notifications. Text messages (SMS) use the school's SMS credits.",
    },
};

export default function PreferenceSettings({ category, values, configured, options }) {
    const { title, description } = TITLES[category];

    return (
        <>
            <Head title={title} />
            <PageHeader
                title={title}
                description={description}
                breadcrumbs={[{ title: 'School' }, { title: 'Settings', href: '/school/settings' }, { title }]}
                actions={<StatusBadge value={configured ? 'configured' : 'not_configured'} />}
            />
            <div className="panel max-w-4xl">
                <PreferencesForm
                    key={category}
                    category={category}
                    values={values}
                    options={options}
                    action={`/school/settings/${category}`}
                />
            </div>
        </>
    );
}
