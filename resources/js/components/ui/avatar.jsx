import * as AvatarPrimitive from '@radix-ui/react-avatar';
import * as React from 'react';
import { cn } from '@/utils/cn';

function Avatar({ className, ...props }) {
    return (
        <AvatarPrimitive.Root
            data-slot="avatar"
            className={cn('relative flex size-9 shrink-0 overflow-hidden rounded-full', className)}
            {...props}
        />
    );
}

function AvatarFallback({ className, ...props }) {
    return (
        <AvatarPrimitive.Fallback
            data-slot="avatar-fallback"
            className={cn('flex size-full items-center justify-center bg-accent text-xs font-semibold text-primary', className)}
            {...props}
        />
    );
}

export { Avatar, AvatarFallback };
