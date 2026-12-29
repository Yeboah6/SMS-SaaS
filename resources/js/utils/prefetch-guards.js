/**
 * Rules for Inertia prefetching: menu links load a page's data when they are pressed (or, for a few, pointed at)
 * before the click completes, and keep it for a few seconds (see SidebarNav).
 *
 * - Nothing prefetched for one person or school is shown to another: the cache is emptied whenever the signed-in member
 *   or the school of the page on screen changes (sign-in, sign-out, session expiry).
 * - Nothing prefetched before a change was saved is shown after it: the cache is emptied when a form is sent and again
 *   when its answer arrives.
 * - No prefetch starts while a form is being sent, so it can neither read a page before the change is saved nor take
 *   the flash message meant for the page that follows.
 *
 * Pages that record something when opened refuse prefetches on the server (RefusePrefetch middleware).
 * Returns a function that removes the rules.
 */
export function installPrefetchGuards(router) {
    const saving = new Set();
    let identity;

    const isSaving = () => {
        for (const visit of saving) {
            if (visit.completed || visit.cancelled || visit.interrupted) {
                saving.delete(visit);
            }
        }

        return saving.size > 0;
    };

    const stops = [
        router.on('before', (event) => {
            if (event.detail.visit.prefetch && isSaving()) {
                return false;
            }
        }),
        router.on('start', (event) => {
            const { visit } = event.detail;

            if (visit.method !== 'get') {
                saving.add(visit);
                router.flushAll();
            }
        }),
        router.on('finish', (event) => {
            const { visit } = event.detail;

            if (visit.method !== 'get') {
                saving.delete(visit);
                router.flushAll();
            }
        }),
        router.on('navigate', (event) => {
            const { auth, tenant } = event.detail.page?.props ?? {};
            const next = JSON.stringify([auth?.user?.id ?? null, tenant?.school?.slug ?? null]);

            if (identity !== undefined && next !== identity) {
                router.flushAll();
            }

            identity = next;
        }),
    ];

    return () => stops.forEach((stop) => stop());
}
