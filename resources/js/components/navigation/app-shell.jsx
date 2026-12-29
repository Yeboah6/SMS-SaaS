import { Link, router } from '@inertiajs/react';
import { Bell, Menu, Moon, Search, Sun } from 'lucide-react';
import { useState } from 'react';
import { AppLogo } from '@/components/shared/app-logo';
import { Button } from '@/components/ui/button';
import { Toaster } from '@/components/ui/sonner';
import { routes } from '@/constants/routes';
import { useAppearance } from '@/hooks/use-appearance';
import { useFlashToasts } from '@/hooks/use-flash-toasts';

import { usePage } from '@inertiajs/react';
import { NotificationSheet } from './notification-menu';
import { SidebarNav } from './sidebar-nav';
import { UserMenu } from './user-menu';

/**
 * Shared workspace chrome in the Scholaris style: fixed sidebar, sticky top bar, notification area and profile menu.
 * The platform, school and portal layouts compose this and supply their own brand and navigation.
 */
export function AppShell({ brand, navigation, search, children }) {
    const [menuOpen, setMenuOpen] = useState(false);
    const [query, setQuery] = useState('');
    const { platformNotifications, schoolNotifications } = usePage().props;
    const unread = (platformNotifications ?? schoolNotifications)?.unread ?? 0;
    const [notificationsOpen, setNotificationsOpen] = useState(false);
    const { appearance, setAppearance, toggle } = useAppearance();
    useFlashToasts();

    return (
        <>
            {menuOpen && <div className="fixed inset-0 z-30 bg-overlay md:hidden" onClick={() => setMenuOpen(false)} />}
            <aside className={`shell-sidebar ${menuOpen ? 'open' : ''}`}>
                <Link href={routes.home} className="mb-8 block px-2">
                    <AppLogo name={brand.name} caption={brand.caption} logoUrl={brand.logoUrl} color={brand.color} />
                </Link>
                <SidebarNav sections={navigation} onNavigate={() => setMenuOpen(false)} />
                <div className="mt-auto border-t pt-5">
                    <div className="flex items-center justify-between px-2">
                        <span className="text-xs text-muted-foreground">Appearance</span>
                        <div className="segment">
                            <Button
                                variant="ghost"
                                className={appearance === 'light' ? 'active' : ''}
                                aria-label="Light mode"
                                aria-pressed={appearance === 'light'}
                                onClick={() => setAppearance('light')}
                                title="Light mode"
                            >
                                <Sun />
                            </Button>
                            <Button
                                variant="ghost"
                                className={appearance === 'dark' ? 'active' : ''}
                                aria-label="Dark mode"
                                aria-pressed={appearance === 'dark'}
                                onClick={() => setAppearance('dark')}
                                title="Dark mode"
                            >
                                <Moon />
                            </Button>
                        </div>
                    </div>
                </div>
            </aside>
            <div className="shell-main">
                <header className="topbar">
                    <Button
                        variant="ghost"
                        size="icon"
                        className="shrink-0 md:hidden"
                        aria-label="Open menu"
                        onClick={() => setMenuOpen(!menuOpen)}
                    >
                        <Menu />
                    </Button>
                    {search ? (
                        <form
                            className="w-full max-w-[370px]"
                            role="search"
                            onSubmit={(event) => {
                                event.preventDefault();
                                router.get(search.action, query.trim() ? { q: query.trim() } : {});
                            }}
                        >
                            <label className="searchbox">
                                <Search size={16} />
                                <input
                                    aria-label="Search"
                                    placeholder={search.placeholder}
                                    value={query}
                                    onChange={(event) => setQuery(event.target.value)}
                                />
                            </label>
                        </form>
                    ) : (
                        <label
                            className="searchbox w-full max-w-[370px]"
                            title="There is no search across the whole workspace. Lists that can be searched have their own search box."
                        >
                            <Search size={16} />
                            <input aria-label="Global search" placeholder="Search is on list pages" disabled />
                        </label>
                    )}
                    <div className="flex shrink-0 items-center gap-3">
                        <Button variant="ghost" size="icon" className="md:hidden" aria-label="Toggle appearance" onClick={toggle}>
                            {appearance === 'dark' ? <Sun /> : <Moon />}
                        </Button>
                        <Button
                            variant="ghost"
                            size="icon"
                            className="relative bg-accent text-primary"
                            aria-label={`Notifications, ${unread} unread`}
                            onClick={() => setNotificationsOpen(true)}
                        >
                            <Bell />
                            {unread > 0 && (
                                <span className="absolute -top-1 -right-1 grid size-[18px] place-items-center rounded-full bg-destructive text-[10px] font-semibold text-primary-foreground ring-2 ring-card">
                                    {unread > 9 ? '9+' : unread}
                                </span>
                            )}
                        </Button>
                        <UserMenu />
                    </div>
                </header>
                <main className="page">{children}</main>
            </div>
            <NotificationSheet open={notificationsOpen} onOpenChange={setNotificationsOpen} />
            <Toaster />
        </>
    );
}
