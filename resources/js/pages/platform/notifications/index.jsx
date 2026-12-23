import { Head, Link, router } from '@inertiajs/react';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';

import { formatRelative } from '@/utils/format';

export default function Notifications({ notifications, filters, categories, unread }) {
    const f = useFilters('/platform/notifications', filters);
    const label = (value) => categories.find((c) => c.value === value)?.label ?? value;

    return (
        <>
            <Head title="Notifications" />
            <PageHeader
                title="Notifications"
                description="Alerts for platform administrators."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Notifications' }]}
                actions={
                    unread > 0 && (
                        <Button
                            variant="outline"
                            onClick={() => router.post('/platform/notifications/read-all', {}, { preserveScroll: true })}
                        >
                            Mark all as read ({unread})
                        </Button>
                    )
                }
            />
            <section className="panel !p-0">
                <div className="table-toolbar flex flex-wrap items-center gap-2 border-b p-4">
                    <FilterSelect label="Category" value={f.values.category} options={categories} onChange={f.set('category')} />
                    <FilterSelect
                        label="State"
                        value={f.values.state}
                        options={[
                            { value: 'unread', label: 'Unread' },
                            { value: 'read', label: 'Read' },
                        ]}
                        onChange={f.set('state')}
                    />
                </div>
                {notifications.data.length === 0 ? (
                    <EmptyState
                        title="No notifications"
                        description="New school registrations, status changes and support tickets appear here."
                    />
                ) : (
                    <ul className="divide-y">
                        {notifications.data.map((item) => (
                            <li
                                key={item.id}
                                className={`flex items-start justify-between gap-4 p-4 text-xs ${item.read ? 'opacity-70' : ''}`}
                            >
                                <div className="min-w-0">
                                    <div className="flex items-center gap-2">
                                        <p className={item.read ? 'font-medium' : 'font-semibold'}>{item.title}</p>
                                        <Badge variant="muted">{label(item.category)}</Badge>
                                        {!item.read && <span className="unread-dot" aria-label="Unread" />}
                                    </div>
                                    <p className="mt-1 text-muted-foreground">{item.body}</p>
                                    <p className="mt-1 text-[10px] text-muted-foreground">{formatRelative(item.createdAt)}</p>
                                </div>
                                <div className="flex shrink-0 gap-2">
                                    {item.url && (
                                        <Button asChild size="sm" variant="outline">
                                            <Link
                                                href={item.url}
                                                onClick={() =>
                                                    !item.read &&
                                                    router.post(
                                                        `/platform/notifications/${item.id}/read`,
                                                        {},
                                                        { preserveState: true, preserveScroll: true },
                                                    )
                                                }
                                            >
                                                View
                                            </Link>
                                        </Button>
                                    )}
                                    {!item.read && (
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            onClick={() =>
                                                router.post(`/platform/notifications/${item.id}/read`, {}, { preserveScroll: true })
                                            }
                                        >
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
