<?php

declare(strict_types=1);

namespace App\Support;

/** One page of a list, paged in SQL with LIMIT and OFFSET. */
final class Paginator
{
    public readonly int $pages;

    /** @param list<array<string, mixed>> $items */
    public function __construct(
        public readonly array $items,
        public readonly int $total,
        public readonly int $page,
        public readonly int $perPage,
    ) {
        $this->pages = max(1, (int) ceil($total / max(1, $perPage)));
    }

    public static function offset(int $page, int $perPage): int
    {
        return (max(1, $page) - 1) * $perPage;
    }

    public function hasPrevious(): bool
    {
        return $this->page > 1;
    }

    public function hasNext(): bool
    {
        return $this->page < $this->pages;
    }

    public function from(): int
    {
        return $this->total === 0 ? 0 : Paginator::offset($this->page, $this->perPage) + 1;
    }

    public function to(): int
    {
        return min($this->total, $this->page * $this->perPage);
    }
}
