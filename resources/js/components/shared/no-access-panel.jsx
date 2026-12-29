import { Badge } from '@/components/ui/badge';

/** Stands in for a section the signed-in user has no permission to see. It never shows figures. */
export function NoAccessPanel({ title, message }) {
    return (
        <section className="panel border-dashed">
            <div className="flex items-center justify-between gap-3">
                <h2 className="panel-title">{title}</h2>
                <Badge variant="muted">No access</Badge>
            </div>
            <p className="mt-3 text-xs leading-6 text-muted-foreground">{message}</p>
        </section>
    );
}
