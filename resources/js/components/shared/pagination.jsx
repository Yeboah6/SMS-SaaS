import { ChevronLeft, ChevronRight } from 'lucide-react';
import { Button } from '@/components/ui/button';

export function Pagination({ meta, onPage }) {
    if (meta.total === 0) {
        return null;
    }

    const numbers = [
        ...new Set([
            1,
            ...[meta.currentPage - 1, meta.currentPage, meta.currentPage + 1].filter((p) => p > 1 && p < meta.lastPage),
            meta.lastPage,
        ]),
    ];

    return (
        <div className="flex flex-wrap items-center justify-between gap-3 p-4 text-xs text-muted-foreground">
            <span>
                Showing {meta.from ?? 0}–{meta.to ?? 0} of {meta.total}
            </span>
            <div className="flex items-center gap-1">
                <Button
                    variant="ghost"
                    size="sm"
                    aria-label="Previous page"
                    disabled={meta.currentPage === 1}
                    onClick={() => onPage(meta.currentPage - 1)}
                >
                    <ChevronLeft />
                </Button>
                {numbers.map((page, index) => (
                    <span key={page} className="flex items-center gap-1">
                        {index > 0 && page - numbers[index - 1] > 1 && <span className="px-1">…</span>}
                        <Button
                            variant={page === meta.currentPage ? 'default' : 'ghost'}
                            size="sm"
                            aria-label={`Page ${page}`}
                            onClick={() => onPage(page)}
                        >
                            {page}
                        </Button>
                    </span>
                ))}
                <Button
                    variant="ghost"
                    size="sm"
                    aria-label="Next page"
                    disabled={meta.currentPage === meta.lastPage}
                    onClick={() => onPage(meta.currentPage + 1)}
                >
                    <ChevronRight />
                </Button>
            </div>
        </div>
    );
}
