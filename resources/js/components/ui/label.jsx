import * as LabelPrimitive from '@radix-ui/react-label';
import * as React from 'react';
import { cn } from '@/utils/cn';

function Label({ className, ...props }) {
    return (
        <LabelPrimitive.Root data-slot="label" className={cn('block text-xs leading-none font-medium select-none', className)} {...props} />
    );
}

export { Label };
