import * as React from 'react';
import { cn } from '@/utils/cn';

function Table({ className, ...props }) {
    return (
        <div data-slot="table-container" className="relative w-full overflow-x-auto">
            <table data-slot="table" className={cn('w-full caption-bottom text-xs', className)} {...props} />
        </div>
    );
}

function TableHeader({ className, ...props }) {
    return <thead data-slot="table-header" className={cn('[&_tr]:border-b', className)} {...props} />;
}

function TableBody({ className, ...props }) {
    return <tbody data-slot="table-body" className={cn('[&_tr:last-child]:border-0', className)} {...props} />;
}

function TableRow({ className, ...props }) {
    return <tr data-slot="table-row" className={cn('border-b transition-colors hover:bg-accent/50', className)} {...props} />;
}

function TableHead({ className, ...props }) {
    return (
        <th
            data-slot="table-head"
            className={cn('h-10 px-4 text-left align-middle font-medium whitespace-nowrap text-muted-foreground', className)}
            {...props}
        />
    );
}

function TableCell({ className, ...props }) {
    return <td data-slot="table-cell" className={cn('p-4 align-middle', className)} {...props} />;
}

export { Table, TableBody, TableCell, TableHead, TableHeader, TableRow };
