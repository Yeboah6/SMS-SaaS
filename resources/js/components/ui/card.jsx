import * as React from 'react';
import { cn } from '@/utils/cn';

function Card({ className, ...props }) {
    return <div data-slot="card" className={cn('rounded-xl border bg-card text-card-foreground shadow-card', className)} {...props} />;
}

function CardHeader({ className, ...props }) {
    return <div data-slot="card-header" className={cn('flex flex-col gap-1.5 p-6 pb-3', className)} {...props} />;
}

function CardTitle({ className, ...props }) {
    return <h2 data-slot="card-title" className={cn('text-sm leading-none font-semibold', className)} {...props} />;
}

function CardDescription({ className, ...props }) {
    return <p data-slot="card-description" className={cn('text-xs text-muted-foreground', className)} {...props} />;
}

function CardContent({ className, ...props }) {
    return <div data-slot="card-content" className={cn('p-6 pt-3', className)} {...props} />;
}

export { Card, CardContent, CardDescription, CardHeader, CardTitle };
