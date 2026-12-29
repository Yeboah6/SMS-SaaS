import { cn } from '@/utils/cn';

/**
 * Grey shapes shown while a page's slower figures and lists load (Inertia deferred props). They only mark where content
 * will appear: no numbers or text are invented. Each placeholder is announced to screen readers as loading.
 */
export function SkeletonBlock({ className }) {
    return <div aria-hidden="true" className={cn('rounded-md bg-muted motion-safe:animate-pulse', className)} />;
}

/** One KPI card while its figure loads, for use inside an existing grid of cards. */
export function SkeletonCard() {
    return (
        <div role="status" aria-label="Loading" className="panel kpi">
            <SkeletonBlock className="h-3 w-24" />
            <SkeletonBlock className="mt-3 h-7 w-20" />
            <SkeletonBlock className="mt-3 h-3 w-32" />
        </div>
    );
}

/** A row of KPI cards while their figures load. */
export function SkeletonCards({ count = 4, className }) {
    return (
        <div className={cn('grid gap-4 sm:grid-cols-2 xl:grid-cols-4', className)}>
            {Array.from({ length: count }, (_, index) => (
                <SkeletonCard key={index} />
            ))}
        </div>
    );
}

/** A panel with its real title while its list or figures load. */
export function SkeletonPanel({ title, rows = 3, className }) {
    return (
        <section role="status" aria-label={title ? `Loading ${title}` : 'Loading'} className={cn('panel', className)}>
            {title ? <h2 className="panel-title">{title}</h2> : <SkeletonBlock className="h-4 w-32" />}
            <div className="mt-4 grid gap-3">
                {Array.from({ length: rows }, (_, index) => (
                    <SkeletonBlock key={index} className={cn('h-4', index % 2 ? 'w-2/3' : 'w-full')} />
                ))}
            </div>
        </section>
    );
}
