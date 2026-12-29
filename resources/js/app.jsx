import { createInertiaApp, router } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import { PlatformLayout } from '@/layouts/platform/platform-layout';
import { PortalLayout } from '@/layouts/portal/portal-layout';
import { SchoolLayout } from '@/layouts/school/school-layout';
import { installFormValidity } from '@/utils/form-validity';
import { loadPage } from '@/utils/pages';
import { installPrefetchGuards } from '@/utils/prefetch-guards';

const appName = import.meta.env.VITE_APP_NAME || 'School Management System';

/** Pages are grouped by area; each area gets its own persistent layout. Other pages bring their own. */
function layoutFor(name) {
    if (name.startsWith('platform/')) return (page) => <PlatformLayout>{page}</PlatformLayout>;
    if (name.startsWith('school/')) return (page) => <SchoolLayout>{page}</SchoolLayout>;
    if (name.startsWith('portal/')) return (page) => <PortalLayout>{page}</PortalLayout>;

    return undefined;
}

// Before the first page, so the person and school it shows are known from the start.
installPrefetchGuards(router);
// The browser's form checks show their message under the field, like server errors, instead of a pop-up bubble.
installFormValidity();

createInertiaApp({
    title: (title) => (title ? `${title} · ${appName}` : appName),
    resolve: async (name) => {
        const module = await loadPage(name);
        module.default.layout ??= layoutFor(name);

        return module;
    },
    setup({ el, App, props }) {
        createRoot(el).render(<App {...props} />);
    },
    progress: { color: 'var(--primary)' },
});
