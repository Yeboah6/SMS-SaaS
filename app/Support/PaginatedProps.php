<?php

namespace App\Support;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class PaginatedProps
{
    /**
     * Compact payload for Inertia tables.
     *
     * @return array{data: array<int, mixed>, meta: array{currentPage: int, lastPage: int, from: int|null, to: int|null, total: int}}
     */
    public static function from(LengthAwarePaginator $paginator, callable $map): array
    {
        return [
            'data' => collect($paginator->items())->map($map)->values()->all(),
            'meta' => [
                'currentPage' => $paginator->currentPage(),
                'lastPage' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'total' => $paginator->total(),
            ],
        ];
    }
}
