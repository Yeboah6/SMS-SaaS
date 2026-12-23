import { Head } from '@inertiajs/react';
import { PageHeader } from '@/components/shared/page-header';
import { PlaceholderPanel } from '@/components/shared/placeholder-panel';

export default function PortalHome() {
    return (
        <>
            <Head title="Portal" />
            <PageHeader
                title="Portal"
                description="Foundation for the teacher, accountant, parent and student portals. Each portal is built in its own phase."
                breadcrumbs={[{ title: 'Portal' }, { title: 'Home' }]}
            />
            <PlaceholderPanel title="Portal workspace" description="Portal-specific content will appear here." />
        </>
    );
}
