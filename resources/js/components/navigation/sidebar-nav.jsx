import { Link, usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { useAuthorization } from '@/hooks/use-authorization';
import { preloadPage, preloadPagesWhenIdle } from '@/utils/pages';

/**
 * Menu links load the next page early (see utils/pages.js and utils/prefetch-guards.js):
 * - its JavaScript file while the browser is idle, and when the link is pointed at, focused or pressed;
 * - its data when the link is pressed (the request starts on mouse-down instead of after the click), kept 5 seconds.
 *   A few main links (`prefetch: 'hover'` in constants/navigation.js) also load it after a short hover, kept 10 seconds.
 */
const PREFETCH_CACHE = { click: '5s', hover: '10s' };

function isActive(currentUrl, href, exact) {
    const path = currentUrl.split('?')[0];

    return path === href || (!exact && path.startsWith(`${href}/`));
}

export function SidebarNav({ sections, onNavigate }) {
    const { url } = usePage();
    const { can } = useAuthorization();

    const navRef = useRef(null);

    // The list scrolls on short screens: keep the current page's link in view.
    useEffect(() => {
        const nav = navRef.current;
        const link = nav?.querySelector('[aria-current="page"]');

        if (!nav || !link) {
            return;
        }

        const area = nav.getBoundingClientRect();
        const item = link.getBoundingClientRect();

        if (item.top < area.top || item.bottom > area.bottom) {
            nav.scrollTop += item.top - area.top - (area.height - item.height) / 2;
        }
    }, [url]);

    // A link is "exact" when another item lives underneath its path (the dashboard owns /platform only).
    const allHrefs = sections.flatMap((section) => section.items.map((item) => item.href));

    // The pages of the links this member sees, in menu order, preloaded while the browser is idle.
    const visiblePages = sections
        .flatMap((section) => section.items)
        .filter((item) => !item.disabled && (!item.permission || can(item.permission)))
        .map((item) => item.page)
        .join(',');

    useEffect(() => preloadPagesWhenIdle(visiblePages ? visiblePages.split(',') : []), [visiblePages]);

    return (
        <nav
            ref={navRef}
            className="-mx-2 flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto overscroll-contain px-2 pb-4 [scrollbar-width:thin]"
            aria-label="Main navigation"
        >
            {sections.map((section, index) => {
                const items = section.items.filter((item) => !item.permission || can(item.permission));

                if (items.length === 0) {
                    return null;
                }

                return (
                    <div key={section.title ?? index} className="flex flex-col gap-1">
                        {section.title && (
                            <p className="px-3 pb-1 text-[10px] font-semibold tracking-wide text-muted-foreground uppercase">
                                {section.title}
                            </p>
                        )}
                        {items.map((item) => {
                            if (item.disabled) {
                                return (
                                    <span
                                        key={item.href}
                                        className="nav-item cursor-not-allowed opacity-60"
                                        aria-disabled="true"
                                        title="Available in a later phase"
                                    >
                                        <item.icon size={16} strokeWidth={1.7} />
                                        <span>{item.title}</span>
                                        <span className="pill muted ml-auto">Soon</span>
                                    </span>
                                );
                            }

                            const exact = allHrefs.some((href) => href !== item.href && href.startsWith(`${item.href}/`));
                            const active = isActive(url, item.href, exact);
                            const mode = item.prefetch ?? 'click';
                            const warm = () => preloadPage(item.page);

                            return (
                                <Link
                                    key={item.href}
                                    href={item.href}
                                    prefetch={mode}
                                    cacheFor={PREFETCH_CACHE[mode]}
                                    onPointerEnter={warm}
                                    onPointerDown={warm}
                                    onFocus={warm}
                                    onClick={onNavigate}
                                    aria-current={active ? 'page' : undefined}
                                    className={`nav-item ${active ? 'active' : ''}`}
                                >
                                    <item.icon size={16} strokeWidth={1.7} />
                                    <span>{item.title}</span>
                                </Link>
                            );
                        })}
                    </div>
                );
            })}
        </nav>
    );
}
