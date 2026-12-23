import { createInertiaApp } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import { PlatformLayout } from '@/layouts/platform/platform-layout';
import { PortalLayout } from '@/layouts/portal/portal-layout';
import { SchoolLayout } from '@/layouts/school/school-layout';

const appName = import.meta.env.VITE_APP_NAME || 'School Management System';
const pages = import.meta.glob('./pages/**/*.jsx');

/** Pages are grouped by area; each area gets its own persistent layout. Other pages bring their own. */
function layoutFor(name) {
    if (name.startsWith('platform/')) return (page) => <PlatformLayout>{page}</PlatformLayout>;
    if (name.startsWith('school/')) return (page) => <SchoolLayout>{page}</SchoolLayout>;
    if (name.startsWith('portal/')) return (page) => <PortalLayout>{page}</PortalLayout>;

    return undefined;
}

createInertiaApp({
    title: (title) => (title ? `${title} · ${appName}` : appName),
    resolve: async (name) => {
        const loader = pages[`./pages/${name}.jsx`];

        if (!loader) {
            throw new Error(`Inertia page not found: ${name}`);
        }

        const module = await loader();
        module.default.layout ??= layoutFor(name);

        return module;
    },
    setup({ el, App, props }) {
        createRoot(el).render(<App {...props} />);
    },
    progress: { color: 'var(--primary)' },
});
