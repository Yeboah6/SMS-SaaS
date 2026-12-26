import { usePage } from '@inertiajs/react';

import { AppShell } from '@/components/navigation/app-shell';
import { portalNavigationFor } from '@/constants/navigation';
import { useSchoolBrand } from '@/hooks/use-school-brand';

/** The teacher, parent and student portal: the menu follows what the member is in this school (Phase 12). */
export function PortalLayout({ children }) {
    const brand = useSchoolBrand('Portal');
    const { portal } = usePage().props;

    return (
        <AppShell brand={brand} navigation={portalNavigationFor(portal)}>
            {children}
        </AppShell>
    );
}
