import { Link } from '@inertiajs/react';
import { Avatar } from '@/components/shared/avatar';

/** First column of a table row: avatar, name (optionally a link) and a muted subtitle. */
export function EntityCell({ name, subtitle, href, photo }) {
    return (
        <div className="flex items-center gap-3">
            <Avatar name={name} photo={photo} />
            <div className="min-w-0">
                {href ? (
                    <Link href={href} className="font-medium hover:text-primary">
                        {name}
                    </Link>
                ) : (
                    <b className="font-medium">{name}</b>
                )}
                {subtitle && <p className="mt-0.5 truncate text-[10px] text-muted-foreground">{subtitle}</p>}
            </div>
        </div>
    );
}
