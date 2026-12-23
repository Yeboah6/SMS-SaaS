import { AppShell } from '@/components/navigation/app-shell';
import { schoolNavigation } from '@/constants/navigation';
import { useSchoolBrand } from '@/hooks/use-school-brand';

export function SchoolLayout({ children }) {
    const brand = useSchoolBrand('School administration');

    return (
        <AppShell brand={brand} navigation={schoolNavigation}>
            {children}
        </AppShell>
    );
}
