import { Badge } from '@/components/ui/badge';

/** Clearly labelled stand-in for content that arrives in a later phase. Never shows invented data. */
export function PlaceholderPanel({ title, description, children }) {
    return (
        <section className="panel border-dashed">
            <div className="flex items-center justify-between gap-3">
                <h2 className="panel-title">{title}</h2>
                <Badge variant="muted">Placeholder</Badge>
            </div>
            <p className="mt-3 text-xs leading-6 text-muted-foreground">{description}</p>
            {children}
        </section>
    );
}
