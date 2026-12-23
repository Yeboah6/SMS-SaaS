import { cn } from '@/utils/cn';

export function initials(name = '') {
    return (
        name
            .split(' ')
            .filter(Boolean)
            .slice(0, 2)
            .map((part) => part[0].toUpperCase())
            .join('') || '?'
    );
}

/** Rounded square with the person's or school's initials (the Scholaris `.avatar`). */
export function Avatar({ name, photo, className }) {
    return <span className={cn('avatar', className)}>{photo ? <img src={photo} alt={name} /> : initials(name)}</span>;
}
