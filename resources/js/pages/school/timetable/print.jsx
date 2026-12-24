import { Head } from '@inertiajs/react';
import { Printer } from 'lucide-react';

import { LessonCard, TimetableGrid } from '@/components/academics/timetable-grid';
import { EmptyState } from '@/components/shared/empty-state';
import { Button } from '@/components/ui/button';

/** A printable timetable for one class, teacher or room. */
export default function TimetablePrint({ term, view, title, grid }) {
    return (
        <>
            <Head title={`Timetable · ${title ?? ''}`} />
            <div className="mb-4 flex items-center justify-between print:hidden">
                <p className="text-sm text-muted-foreground">Use your browser's print dialog (landscape works best).</p>
                <Button onClick={() => window.print()}>
                    <Printer className="size-4" /> Print
                </Button>
            </div>
            <div className="panel print:border-0 print:p-0 print:shadow-none">
                <h1 className="text-xl font-semibold">{title ?? 'Timetable'}</h1>
                <p className="mb-4 text-sm text-muted-foreground">
                    {term ? `${term.label} · ${term.year}` : ''} · {view} timetable
                </p>
                {grid ? (
                    <TimetableGrid
                        grid={grid}
                        compact
                        renderCell={(day, period, lessons) => lessons.map((l) => <LessonCard key={l.id} lesson={l} view={view} />)}
                    />
                ) : (
                    <EmptyState title="Nothing to print" />
                )}
            </div>
        </>
    );
}
