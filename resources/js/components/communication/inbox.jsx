import { Head, Link } from '@inertiajs/react';
import { AlertTriangle, ArrowLeft, Megaphone } from 'lucide-react';

import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

/** One received announcement in a list: title, category, date and the first lines. */
export function AnnouncementCard({ item, base }) {
    return (
        <Link
            href={`${base}/announcements/${item.id}`}
            className={`block rounded-xl border p-4 transition hover:border-primary/40 hover:bg-muted/40 ${item.read ? '' : 'border-primary/30 bg-accent/40'}`}
        >
            <div className="flex flex-wrap items-center gap-2">
                {item.important && (
                    <Badge variant="danger" dot>
                        Important
                    </Badge>
                )}
                <Badge variant="muted">{item.categoryLabel}</Badge>
                {!item.read && <span className="unread-dot" aria-label="Unread" />}
                <span className="ml-auto text-xs text-muted-foreground">{formatDate(item.publishedAt, true)}</span>
            </div>
            <h3 className="mt-2 font-semibold">{item.title}</h3>
            <p className="mt-1 line-clamp-2 text-sm text-muted-foreground">{item.excerpt}</p>
        </Link>
    );
}

/** The announcements the member received in this school (school area or portal). */
export function InboxPage({ base, announcements, filters, categories }) {
    const f = useFilters(`${base}/announcements`, filters);

    return (
        <>
            <Head title="Announcements" />
            <PageHeader
                title="Announcements"
                description="Messages from the school to you. Only announcements meant for you appear here."
                breadcrumbs={[{ title: base === '/portal' ? 'Portal' : 'School', href: base }, { title: 'Announcements' }]}
            />
            <section className="panel">
                <div className="mb-4 flex flex-wrap items-center gap-2">
                    <FilterSelect label="All categories" value={f.values.category} options={categories} onChange={f.set('category')} />
                </div>
                {announcements.data.length === 0 ? (
                    <EmptyState title="No announcements" description="When the school sends you an announcement, it appears here." />
                ) : (
                    <div className="grid gap-3">
                        {announcements.data.map((item) => (
                            <AnnouncementCard key={item.id} item={item} base={base} />
                        ))}
                    </div>
                )}
                <Pagination meta={announcements.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}

/** One received announcement in full. Opening it marks it read. */
export function AnnouncementPage({ base, announcement }) {
    return (
        <>
            <Head title={announcement.title} />
            <PageHeader
                title={announcement.title}
                description={`${announcement.categoryLabel} · ${formatDate(announcement.publishedAt, true)}${announcement.publishedBy ? ` · ${announcement.publishedBy}` : ''}`}
                breadcrumbs={[
                    { title: base === '/portal' ? 'Portal' : 'School', href: base },
                    { title: 'Announcements', href: `${base}/announcements` },
                    { title: 'Announcement' },
                ]}
                actions={
                    <Button variant="outline" asChild>
                        <Link href={`${base}/announcements`}>
                            <ArrowLeft className="size-4" /> All announcements
                        </Link>
                    </Button>
                }
            />
            <article className="panel max-w-3xl">
                {announcement.important && (
                    <p className="mb-4 flex items-center gap-2 rounded-lg bg-destructive/10 px-3 py-2 text-sm font-medium text-destructive">
                        <AlertTriangle className="size-4" /> Important
                    </p>
                )}
                <div className="flex items-start gap-3">
                    <span className="grid size-10 shrink-0 place-items-center rounded-full bg-accent text-primary">
                        <Megaphone className="size-5" />
                    </span>
                    {/* Plain text: line breaks are kept, nothing is rendered as HTML. */}
                    <div className="min-w-0 text-sm leading-relaxed whitespace-pre-line">{announcement.body}</div>
                </div>
            </article>
        </>
    );
}
