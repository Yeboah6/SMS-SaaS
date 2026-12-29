import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { platformNavigation, portalNavigationFor, schoolNavigation } from '@/constants/navigation';
import { pageExists, preloadPagesWhenIdle, prefersSavingData } from '@/utils/pages';
import { installPrefetchGuards } from '@/utils/prefetch-guards';

const portal = { teacher: true, student: true, children: [{ id: 'c1', name: 'Kofi' }], usesPortal: true };
const items = [...platformNavigation, ...schoolNavigation, ...portalNavigationFor(portal)].flatMap((section) => section.items);

describe('menu pages', () => {
    it('names an existing page for every menu link', () => {
        const missing = items.filter((item) => !pageExists(item.page)).map((item) => `${item.href} -> ${item.page}`);

        expect(missing).toEqual([]);
    });

    it('prefetches on hover only for the few main links; every other link on press', () => {
        const hover = items.filter((item) => item.prefetch === 'hover').map((item) => item.href);

        expect([...new Set(hover)].sort()).toEqual(['/platform', '/platform/schools', '/portal', '/school', '/school/students']);
        expect(items.every((item) => item.prefetch === undefined || item.prefetch === 'hover')).toBe(true);
    });

    it('never prefetches pages that record something when opened', () => {
        // Opening an announcement marks it read; an onboarding step records progress (RefusePrefetch on the server).
        expect(items.some((item) => /\/announcements\/|\/onboarding/.test(item.href))).toBe(false);
    });
});

describe('idle preloading of page files', () => {
    let tasks;
    const schedule = (task) => tasks.push(task);
    const runTasks = async () => {
        while (tasks.length > 0) {
            tasks.shift()();
            await Promise.resolve();
            await Promise.resolve();
        }
    };

    beforeEach(() => {
        tasks = [];
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
        delete navigator.connection;
    });

    it('loads each existing page once, one after another, after the delay', async () => {
        const load = vi.fn(() => Promise.resolve());
        preloadPagesWhenIdle(['a', 'missing', 'b', 'a'], { delay: 1000, schedule, load, exists: (name) => name !== 'missing' });

        expect(tasks).toHaveLength(0);
        vi.advanceTimersByTime(1000);
        expect(tasks).toHaveLength(1);

        await runTasks();
        expect(load.mock.calls.map(([name]) => name)).toEqual(['a', 'b']);
    });

    it('stops when the menu goes away', async () => {
        const load = vi.fn(() => Promise.resolve());
        const stop = preloadPagesWhenIdle(['a', 'b'], { delay: 1000, schedule, load, exists: () => true });

        stop();
        vi.advanceTimersByTime(1000);
        await runTasks();
        expect(load).not.toHaveBeenCalled();
    });

    it('preloads nothing when the connection asks to save data', () => {
        Object.defineProperty(navigator, 'connection', { value: { saveData: true }, configurable: true });
        const load = vi.fn(() => Promise.resolve());
        preloadPagesWhenIdle(['a'], { delay: 0, schedule, load, exists: () => true });
        vi.advanceTimersByTime(10);

        expect(tasks).toHaveLength(0);
        expect(load).not.toHaveBeenCalled();
    });

    it('treats Save-Data and 2G connections as saving data', () => {
        expect(prefersSavingData(undefined)).toBe(false);
        expect(prefersSavingData({ saveData: false, effectiveType: '4g' })).toBe(false);
        expect(prefersSavingData({ saveData: true, effectiveType: '4g' })).toBe(true);
        expect(prefersSavingData({ effectiveType: '2g' })).toBe(true);
        expect(prefersSavingData({ effectiveType: 'slow-2g' })).toBe(true);
    });
});

describe('prefetch guards', () => {
    function fakeRouter() {
        const listeners = {};

        return {
            flushAll: vi.fn(),
            on(type, callback) {
                (listeners[type] ??= []).push(callback);

                return () => {
                    listeners[type] = listeners[type].filter((listener) => listener !== callback);
                };
            },
            emit(type, detail) {
                return (listeners[type] ?? []).map((callback) => callback({ detail }));
            },
        };
    }

    const page = (userId, slug) => ({
        props: { auth: { user: userId ? { id: userId } : null }, tenant: { school: slug ? { slug } : null } },
    });

    it('empties the cache when a form is sent and when its answer arrives', () => {
        const router = fakeRouter();
        installPrefetchGuards(router);
        const save = { method: 'post' };

        router.emit('start', { visit: { method: 'get' } });
        expect(router.flushAll).not.toHaveBeenCalled();

        router.emit('start', { visit: save });
        router.emit('finish', { visit: save });
        expect(router.flushAll).toHaveBeenCalledTimes(2);
    });

    it('starts no prefetch while a form is being sent', () => {
        const router = fakeRouter();
        installPrefetchGuards(router);
        const save = { method: 'put' };

        expect(router.emit('before', { visit: { method: 'get', prefetch: true } })).toEqual([undefined]);
        router.emit('start', { visit: save });
        expect(router.emit('before', { visit: { method: 'get', prefetch: true } })).toEqual([false]);
        // An ordinary visit is never blocked.
        expect(router.emit('before', { visit: { method: 'get' } })).toEqual([undefined]);

        router.emit('finish', { visit: save });
        expect(router.emit('before', { visit: { method: 'get', prefetch: true } })).toEqual([undefined]);
    });

    it('does not stay blocked by a form visit that was cancelled', () => {
        const router = fakeRouter();
        installPrefetchGuards(router);
        const save = { method: 'post' };

        router.emit('start', { visit: save });
        save.cancelled = true; // Inertia marks the visit; no finish event follows a cancellation.
        expect(router.emit('before', { visit: { method: 'get', prefetch: true } })).toEqual([undefined]);
    });

    it('empties the cache when the signed-in member or the school changes, not on every page', () => {
        const router = fakeRouter();
        installPrefetchGuards(router);

        router.emit('navigate', { page: page(1, 'bright') });
        router.emit('navigate', { page: page(1, 'bright') });
        expect(router.flushAll).not.toHaveBeenCalled();

        router.emit('navigate', { page: page(null, null) }); // signed out
        router.emit('navigate', { page: page(2, 'bright') }); // someone else signed in
        router.emit('navigate', { page: page(2, 'royal') }); // another school
        expect(router.flushAll).toHaveBeenCalledTimes(3);
    });

    it('can be removed', () => {
        const router = fakeRouter();
        const remove = installPrefetchGuards(router);
        remove();

        router.emit('start', { visit: { method: 'post' } });
        expect(router.flushAll).not.toHaveBeenCalled();
    });
});
