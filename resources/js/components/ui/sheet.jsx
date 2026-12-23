import * as SheetPrimitive from '@radix-ui/react-dialog';
import * as React from 'react';
import { cn } from '@/utils/cn';

const Sheet = SheetPrimitive.Root;
const SheetTrigger = SheetPrimitive.Trigger;

function SheetContent({ className, children, ...props }) {
    return (
        <SheetPrimitive.Portal>
            <SheetPrimitive.Overlay className="fixed inset-0 z-50 bg-overlay data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:animate-in data-[state=open]:fade-in-0" />
            <SheetPrimitive.Content
                data-slot="sheet-content"
                className={cn(
                    'fixed inset-y-0 left-0 z-50 flex w-64 flex-col border-r bg-card shadow-card duration-300 data-[state=closed]:animate-out data-[state=closed]:slide-out-to-left data-[state=open]:animate-in data-[state=open]:slide-in-from-left',
                    className,
                )}
                {...props}
            >
                {children}
            </SheetPrimitive.Content>
        </SheetPrimitive.Portal>
    );
}

function SheetTitle({ className, ...props }) {
    return <SheetPrimitive.Title data-slot="sheet-title" className={cn('sr-only', className)} {...props} />;
}

function SheetDescription({ className, ...props }) {
    return <SheetPrimitive.Description data-slot="sheet-description" className={cn('sr-only', className)} {...props} />;
}

export { Sheet, SheetContent, SheetDescription, SheetTitle, SheetTrigger };
