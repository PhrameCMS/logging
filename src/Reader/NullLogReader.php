<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Reader;

use PhrameCms\Logging\Contract\LogReaderInterface;
use PhrameCms\Logging\Model\LogQuery;
use PhrameCms\Logging\Model\LogQueryResult;

final readonly class NullLogReader implements LogReaderInterface
{
    public function isAvailable(): bool
    {
        return false;
    }

    public function source(): string
    {
        return self::SOURCE_NONE;
    }

    public function query(LogQuery $query): LogQueryResult
    {
        return new LogQueryResult(
            records: [],
            total: 0,
            limit: $query->limit,
            offset: $query->offset,
            source: self::SOURCE_NONE,
            available: false,
            truncated: false,
        );
    }

    public function channels(): array
    {
        return [];
    }
}
