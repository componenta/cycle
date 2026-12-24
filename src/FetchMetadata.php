<?php

declare(strict_types=1);

namespace Componenta\Cycle;

/** Metadata for one fetch, preserved when a fetcher materializes its input. */
final readonly class FetchMetadata
{
    /** @param array<string, string>|null $hiddenColumns Null disables loading relations. */
    public function __construct(
        public ?int $totalCount = null,
        public ?bool $hasNextPage = null,
        public ?array $hiddenColumns = null,
        public ?int $limit = null,
        public ?int $offset = null,
    ) {}
}
