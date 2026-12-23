import { Link, router, usePage } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { X } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { routes } from '@/constants/routes';
import { formatRelative } from '@/utils/format';

/** Slide-over notification centre. Shows the signed-in platform administrator's latest notifications when available. */
export function NotificationSheet({ open, onOpenChange }) {
    const { platformNotifications } = usePage().props;
    const [tab, setTab] = useState('All');
    const items = (platformNotifications?.recent ?? []).filter((item) => tab === 'All' || !item.read);
    const unread = platformNotifications?.unread ?? 0;

    return (
        <Dialog.Root open={open} onOpenChange={onOpenChange}>
            <Dialog.Portal>
                <Dialog.Overlay className="fixed inset-0 z-50 bg-overlay data-[state=open]:animate-in data-[state=open]:fade-in-0" />
                <Dialog.Content className="notification-sheet" aria-describedby="notification-description">
                    <header className="flex items-center gap-2 p-6">
                        <Dialog.Title className="text-xl font-semibold">Notifications</Dialog.Title>
                        <span className="pill">{unread} unread</span>
                        <Dialog.Close asChild>
                            <Button variant="ghost" size="icon" className="ml-auto" aria-label="Close notifications">
                                <X />
                            </Button>
                        </Dialog.Close>
                    </header>
                    <Dialog.Description id="notification-description" className="sr-only">
                        Platform notifications.
                    </Dialog.Description>
                    <div className="flex gap-1 px-6">
                        {['All', 'Unread'].map((name) => (
                            <Button
                                key={name}
                                size="sm"
                                variant={tab === name ? 'default' : 'ghost'}
                                className="!px-3"
                                onClick={() => setTab(name)}
                            >
                                {name}
                            </Button>
                        ))}
                        {unread > 0 && (
                            <Button
                                size="sm"
                                variant="ghost"
                                className="ml-auto !px-2 text-primary"
                                onClick={() => router.post(`${routes.platform}/notifications/read-all`, {}, { preserveScroll: true })}
                            >
                                Mark all as read
                            </Button>
                        )}
                    </div>
                    {items.length === 0 ? (
                        <div className="empty-state">
                            <h3>You&apos;re all caught up</h3>
                            <p>There are no notifications in this view.</p>
                        </div>
                    ) : (
                        <ul className="mt-4">
                            {items.map((item) => (
                                <li key={item.id} className={`notification-item ${item.read ? 'opacity-65' : ''}`}>
                                    <div className="min-w-0 flex-1">
                                        <div className="flex items-start justify-between gap-3">
                                            <h3>{item.title}</h3>
                                            <span className="shrink-0 pt-0.5 text-[10px] text-muted-foreground">
                                                {formatRelative(item.createdAt)}
                                            </span>
                                        </div>
                                        <p>{item.body}</p>
                                        <div className="mt-2 flex items-center gap-2">
                                            {item.url && (
                                                <Button asChild size="sm" variant="outline">
                                                    <Link
                                                        href={item.url}
                                                        onClick={() => {
                                                            if (!item.read)
                                                                router.post(
                                                                    `${routes.platform}/notifications/${item.id}/read`,
                                                                    {},
                                                                    { preserveScroll: true, preserveState: true },
                                                                );
                                                            onOpenChange(false);
                                                        }}
                                                    >
                                                        View
                                                    </Link>
                                                </Button>
                                            )}
                                            {!item.read && <span className="unread-dot ml-auto" aria-label="Unread" />}
                                        </div>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                    {platformNotifications && (
                        <footer className="sticky bottom-0 mt-5 border-t bg-card p-4 text-center">
                            <Button asChild variant="ghost" className="text-primary">
                                <Link href={`${routes.platform}/notifications`} onClick={() => onOpenChange(false)}>
                                    View all notifications →
                                </Link>
                            </Button>
                        </footer>
                    )}
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}
