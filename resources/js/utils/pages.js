/**
 * The application's pages. Each is its own JavaScript file, loaded the first time it is needed (see app.jsx).
 *
 * Loading a page's file before it is opened makes switching to it quicker. This happens while the browser is idle (the
 * pages in the member's menu) and when a menu link is pointed at, focused or pressed. Only static files are fetched:
 * no page data, no server work and nothing recorded. Nothing is preloaded while the browser is idle when the connection
 * asks to save data (Save-Data, or a 2G connection).
 */
const pages = import.meta.glob('../pages/**/*.jsx');

const started = new Map();

function loaderFor(name) {
    return pages[`../pages/${name}.jsx`];
}

export function pageExists(name) {
    return typeof name === 'string' && Boolean(loaderFor(name));
}

/** The page's module, loaded on first use. Used by Inertia to show a page. */
export function loadPage(name) {
    const loader = loaderFor(name);

    if (!loader) {
        return Promise.reject(new Error(`Inertia page not found: ${name}`));
    }

    return loader();
}

/** Starts loading a page's file, once. A failure is ignored here: opening the page reports it. */
export function preloadPage(name) {
    if (!pageExists(name)) {
        return Promise.resolve();
    }

    if (!started.has(name)) {
        started.set(
            name,
            loadPage(name).then(
                () => undefined,
                () => {
                    started.delete(name);
                },
            ),
        );
    }

    return started.get(name);
}

/** Whether the connection asks for data to be saved: the Save-Data preference, or a 2G connection. */
export function prefersSavingData(connection = globalThis.navigator?.connection) {
    return Boolean(connection && (connection.saveData || /2g$/.test(connection.effectiveType ?? '')));
}

function whenIdle(callback) {
    if (typeof window.requestIdleCallback === 'function') {
        window.requestIdleCallback(callback, { timeout: 4000 });
    } else {
        window.setTimeout(callback, 200);
    }
}

/**
 * Loads the files of the given pages one after another while the browser is idle, starting after `delay` ms so the page
 * on screen (and its deferred data) comes first. Returns a function that stops it.
 */
export function preloadPagesWhenIdle(names, { delay = 1500, schedule = whenIdle, load = preloadPage, exists = pageExists } = {}) {
    if (prefersSavingData()) {
        return () => {};
    }

    const queue = [...new Set(names.filter(exists))];
    let stopped = false;

    const next = () => {
        if (stopped || queue.length === 0) {
            return;
        }

        schedule(() => {
            if (!stopped) {
                load(queue.shift()).then(next);
            }
        });
    };

    const timer = window.setTimeout(next, delay);

    return () => {
        stopped = true;
        window.clearTimeout(timer);
    };
}
