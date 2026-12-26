import { usePage } from '@inertiajs/react';

import { AppShell } from '@/components/navigation/app-shell';
import { portalNavigationFor, schoolNavigation } from '@/constants/navigation';
import { useSchoolBrand } from '@/hooks/use-school-brand';

/**
 * School administration. Members who work from the portal (teachers, without the school dashboard) also open some
 * school pages, such as class registers and mark sheets: they keep their portal menu there (Phase 12).
 */
export function SchoolLayout({ children }) {
    const { portal } = usePage().props;
    const usesPortal = Boolean(portal?.usesPortal);
    const brand = useSchoolBrand(usesPortal ? 'Portal' : 'School administration');

    return (
        <AppShell brand={brand} navigation={usesPortal ? portalNavigationFor(portal) : schoolNavigation}>
            {children}
        </AppShell>
    );
}
