import { Inbox } from 'lucide-react';

export function EmptyState({ title, description, children }) {
    return (
        <div className="empty-state">
            <Inbox size={30} />
            <h3>{title}</h3>
            {description && <p>{description}</p>}
            {children && <div className="mt-4">{children}</div>}
        </div>
    );
}
