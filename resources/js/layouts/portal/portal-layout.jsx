import { AppShell } from '@/components/navigation/app-shell';
import { portalNavigation } from '@/constants/navigation';
import { useSchoolBrand } from '@/hooks/use-school-brand';

export function PortalLayout({ children }) {
    const brand = useSchoolBrand('Portal');

    return (
        <AppShell brand={brand} navigation={portalNavigation}>
            {children}
        </AppShell>
    );
}
