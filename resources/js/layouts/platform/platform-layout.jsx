import { usePage } from '@inertiajs/react';

import { AppShell } from '@/components/navigation/app-shell';
import { platformNavigation } from '@/constants/navigation';
import { routes } from '@/constants/routes';

export function PlatformLayout({ children }) {
    const { platform } = usePage().props;
    const brand = { name: platform.name, caption: 'Platform administration', logoUrl: platform.logoUrl };

    return (
        <AppShell
            brand={brand}
            navigation={platformNavigation}
            search={{ placeholder: 'Search schools…', action: `${routes.platform}/schools` }}
        >
            {children}
        </AppShell>
    );
}
