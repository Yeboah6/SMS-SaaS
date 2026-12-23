import { cn } from '@/utils/cn';

/** Brand block. `size="lg"` is the larger mark used on sign-in screens. */
export function AppLogo({ name, caption, logoUrl, color, size = 'md', className }) {
    const large = size === 'lg';
    const mark = large ? 'size-10 rounded-xl text-lg' : 'size-8 rounded-[10px]';

    return (
        <div className={cn('flex items-center', large ? 'gap-3' : 'gap-2.5', className)}>
            {logoUrl ? (
                <img src={logoUrl} alt="" className={cn('shrink-0 object-cover', mark)} />
            ) : (
                <span
                    className={cn('grid shrink-0 place-items-center bg-primary font-bold text-primary-foreground shadow-accent', mark)}
                    style={color ? { backgroundColor: color } : undefined}
                    aria-hidden="true"
                >
                    {name.charAt(0).toUpperCase()}
                </span>
            )}
            <div className="min-w-0">
                <b className={cn('line-clamp-2 leading-tight font-semibold break-words', large ? 'text-xl' : 'text-[13px]')}>{name}</b>
                {caption && <p className="mt-0.5 truncate text-[9px] tracking-wide text-muted-foreground uppercase">{caption}</p>}
            </div>
        </div>
    );
}
