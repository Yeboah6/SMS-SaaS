import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';

export default function GradingIndex({ systems }) {
    return (
        <>
            <Head title="Grading" />
            <PageHeader
                title="Grading systems"
                description="Your school's own grading scales. The default scale is used unless another is chosen."
                breadcrumbs={[{ title: 'School' }, { title: 'Settings', href: '/school/settings' }, { title: 'Grading' }]}
                actions={
                    <Button asChild>
                        <Link href="/school/settings/grading/create">
                            <Plus className="size-4" /> New grading system
                        </Link>
                    </Button>
                }
            />
            {systems.length === 0 ? (
                <EmptyState title="No grading systems yet" description="Create a scale, or load the example and adapt it to your school." />
            ) : (
                <div className="grid gap-4 md:grid-cols-2">
                    {systems.map((system) => (
                        <Link
                            key={system.publicId}
                            href={`/school/settings/grading/${system.publicId}`}
                            className="panel transition hover:ring-2 hover:ring-primary/20"
                        >
                            <div className="flex items-center gap-2">
                                <h2 className="panel-title">{system.name}</h2>
                                {system.isDefault && <StatusBadge value="default" />}
                                {!system.isActive && <StatusBadge value="inactive" />}
                            </div>
                            {system.description && <p className="mt-1 text-xs text-muted-foreground">{system.description}</p>}
                            <p className="mt-3 text-xs">
                                {system.bands.length} grades: {system.bands.map((b) => b.code).join(', ')}
                            </p>
                        </Link>
                    ))}
                </div>
            )}
        </>
    );
}
