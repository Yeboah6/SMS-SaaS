import { Head, Link, router } from '@inertiajs/react';
import { CheckCheck } from 'lucide-react';

import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { Segmented } from '@/components/shared/segmented';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

/** The notification centre: the member's own notifications of this school, newest first. */
export function NotificationsPage({ base, notifications, unread, filters, categories }) {
    const f = useFilters(`${base}/notifications`, filters);
    const markRead = (item, open = false) =>
        router.post(`${base}/notifications/${item.id}/read`, open ? { open: true } : {}, { preserveScroll: true });

    return (
        <>
            <Head title="Notifications" />
            <PageHeader
                title="Notifications"
                description={unread === 0 ? 'You are all caught up.' : `${unread} unread.`}
                breadcrumbs={[{ title: base === '/portal' ? 'Portal' : 'School', href: base }, { title: 'Notifications' }]}
                actions={
                    unread > 0 && (
                        <Button
                            variant="outline"
                            onClick={() => router.post(`${base}/notifications/read-all`, {}, { preserveScroll: true })}
                        >
                            <CheckCheck className="size-4" /> Mark all as read
                        </Button>
                    )
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <Segmented
                        label="Show"
                        value={f.values.filter === 'unread' ? 'Unread' : 'All'}
                        onChange={(option) => f.set('filter')(option === 'Unread' ? 'unread' : 'all')}
                        options={['All', 'Unread']}
                    />
                    <FilterSelect label="All kinds" value={f.values.category} options={categories} onChange={f.set('category')} />
                    <Link href={`${base}/account`} className="ml-auto text-xs font-medium text-primary hover:underline">
                        Notification preferences
                    </Link>
                </div>
                {notifications.data.length === 0 ? (
                    <EmptyState
                        title="No notifications"
                        description="Messages about attendance, results, fees and your account appear here."
                    />
                ) : (
                    <ul className="divide-y">
                        {notifications.data.map((item) => (
                            <li key={item.id} className={`flex flex-wrap items-start gap-3 p-4 ${item.read ? 'opacity-70' : ''}`}>
                                <div className="min-w-0 flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Badge variant="muted">{item.categoryLabel}</Badge>
                                        {!item.read && <span className="unread-dot" aria-label="Unread" />}
                                        <span className="text-xs text-muted-foreground">{formatDate(item.createdAt, true)}</span>
                                    </div>
                                    <h3 className="mt-1.5 font-semibold">{item.title}</h3>
                                    <p className="mt-0.5 text-sm whitespace-pre-line text-muted-foreground">{item.body}</p>
                                </div>
                                <div className="flex shrink-0 gap-2">
                                    {item.url && (
                                        <Button size="sm" variant="outline" onClick={() => markRead(item, true)}>
                                            Open
                                        </Button>
                                    )}
                                    {!item.read && (
                                        <Button size="sm" variant="ghost" onClick={() => markRead(item)}>
                                            Mark read
                                        </Button>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
                <Pagination meta={notifications.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
