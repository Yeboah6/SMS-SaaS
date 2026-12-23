import { Badge } from '@/components/ui/badge';

/** A dashboard section whose data source does not exist yet. It never shows invented figures. */
export function PendingPanel({ title, message, phase }) {
    return (
        <section className="panel border-dashed">
            <div className="flex items-center justify-between gap-3">
                <h2 className="panel-title">{title}</h2>
                <Badge variant="muted">Not available yet</Badge>
            </div>
            <p className="mt-3 text-xs leading-6 text-muted-foreground">{message}</p>
            <p className="mt-2 text-[10px] tracking-wide text-muted-foreground uppercase">Arrives: {phase}</p>
        </section>
    );
}
