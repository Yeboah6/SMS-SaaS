import { cva } from 'class-variance-authority';
import * as React from 'react';
import { cn } from '@/utils/cn';

// Uses the Scholaris `.pill` styles defined in resources/css/app.css.
const badgeVariants = cva('pill', {
    variants: {
        variant: {
            default: '',
            success: 'success',
            warning: 'warning',
            danger: 'danger',
            muted: 'muted',
            outline: 'border bg-transparent',
        },
    },
    defaultVariants: { variant: 'default' },
});

function Badge({ className, variant, dot = false, children, ...props }) {
    return (
        <span data-slot="badge" className={cn(badgeVariants({ variant }), className)} {...props}>
            {dot && <span className="size-1.5 rounded-full bg-current" aria-hidden="true" />}
            {children}
        </span>
    );
}

export { Badge };
