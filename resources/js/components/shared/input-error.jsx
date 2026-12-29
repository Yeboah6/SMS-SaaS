import { cn } from '@/utils/cn';

export function InputError({ message, className }) {
    if (!message) {
        return null;
    }

    return (
        <p role="alert" className={cn('input-error text-xs text-destructive', className)}>
            {message}
        </p>
    );
}
