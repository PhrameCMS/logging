<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Contract;

use PhrameCms\Logging\Model\LogQuery;
use PhrameCms\Logging\Model\LogQueryResult;

interface LogReaderInterface
{
    public const string SOURCE_DB = 'db';
    public const string SOURCE_FILE = 'file';
    public const string SOURCE_NONE = 'none';

    public function isAvailable(): bool;

    /**
     * Active backing source identifier: 'db', 'file', or 'none'.
     */
    public function source(): string;

    public function query(LogQuery $query): LogQueryResult;

    /**
     * Distinct channel names observed in the active backing store (plus standard channels).
     *
     * @return list<string>
     */
    public function channels(): array;
}
