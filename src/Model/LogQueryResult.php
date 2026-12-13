<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Model;

final readonly class LogQueryResult
{
    /**
     * @param list<LogEntry> $records
     */
    public function __construct(
        public array $records,
        public int $total,
        public int $limit,
        public int $offset,
        public string $source,
        public bool $available,
        public bool $truncated = false,
    ) {}
}
