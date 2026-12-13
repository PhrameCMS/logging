<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Reader;

use DateTimeZone;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Logging\Contract\LogReaderInterface;
use PhrameCms\Logging\Model\LogEntry;
use PhrameCms\Logging\Model\LogQuery;
use PhrameCms\Logging\Model\LogQueryResult;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use Throwable;

final readonly class DatabaseLogReader implements LogReaderInterface
{
    private const int SCAN_CHUNK_SIZE = 500;
    public const int MAX_SCAN_ROWS = 50_000;

    public function __construct(
        private ConnectionInterface $connection,
        private int $maxScanRows = self::MAX_SCAN_ROWS,
    ) {}

    public function isAvailable(): bool
    {
        try {
            return $this->connection->schema()->hasTable(LoggingSchemaInstaller::TABLE_LOG_ENTRIES);
        } catch (Throwable) {
            return false;
        }
    }

    public function source(): string
    {
        return self::SOURCE_DB;
    }

    public function query(LogQuery $query): LogQueryResult
    {
        if (!$this->isAvailable()) {
            return new LogQueryResult(
                records: [],
                total: 0,
                limit: $query->limit,
                offset: $query->offset,
                source: self::SOURCE_DB,
                available: false,
                truncated: false,
            );
        }

        if ($query->search !== null && $query->search !== '' && self::containsLikeMetaCharacters($query->search)) {
            return $this->queryWithLiteralSearch($query, $query->search);
        }

        $countQuery = $this->applyFilters(
            $this->connection->query()->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES),
            $query,
            includeSearch: true,
        );
        $total = $countQuery->count();

        $rowsQuery = $this->applyFilters(
            $this->connection->query()->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES),
            $query,
            includeSearch: true,
        );
        $rows = $rowsQuery
            ->orderBy('seq', 'DESC')
            ->limit($query->limit)
            ->offset($query->offset)
            ->get();

        $records = [];
        foreach ($rows as $row) {
            $records[] = self::hydrateRow($row);
        }

        return new LogQueryResult(
            records: $records,
            total: $total,
            limit: $query->limit,
            offset: $query->offset,
            source: self::SOURCE_DB,
            available: true,
            truncated: false,
        );
    }

    private function queryWithLiteralSearch(LogQuery $query, string $search): LogQueryResult
    {
        $matched = [];
        $total = 0;
        $scanned = 0;
        $truncated = false;
        $chunkOffset = 0;

        while (true) {
            $batch = $this->applyFilters(
                $this->connection->query()->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES),
                $query,
                includeSearch: false,
            )
                ->orderBy('seq', 'DESC')
                ->limit(self::SCAN_CHUNK_SIZE)
                ->offset($chunkOffset)
                ->get();

            if ($batch === []) {
                break;
            }

            foreach ($batch as $row) {
                if ($scanned >= $this->maxScanRows) {
                    $truncated = true;
                    break 2;
                }

                ++$scanned;
                $message = is_string($row['message'] ?? null) ? $row['message'] : '';
                if (stripos($message, $search) !== false) {
                    if ($total >= $query->offset && count($matched) < $query->limit) {
                        $matched[] = self::hydrateRow($row);
                    }
                    ++$total;
                }
            }

            if (count($batch) < self::SCAN_CHUNK_SIZE) {
                break;
            }

            $chunkOffset += self::SCAN_CHUNK_SIZE;
        }

        return new LogQueryResult(
            records: $matched,
            total: $total,
            limit: $query->limit,
            offset: $query->offset,
            source: self::SOURCE_DB,
            available: true,
            truncated: $truncated,
        );
    }

    private static function containsLikeMetaCharacters(string $search): bool
    {
        return strpbrk($search, '%_\\') !== false;
    }

    public function channels(): array
    {
        $channels = [];
        foreach (JsonlFileLogReader::STANDARD_CHANNELS as $channel) {
            $channels[$channel] = true;
        }

        if ($this->isAvailable()) {
            $rows = $this->connection->query()
                ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
                ->select('channel')
                ->orderBy('seq', 'DESC')
                ->limit(1000)
                ->get();

            foreach ($rows as $row) {
                if (isset($row['channel']) && is_string($row['channel']) && $row['channel'] !== '') {
                    $channels[$row['channel']] = true;
                }
            }
        }

        $list = array_keys($channels);
        sort($list);

        return $list;
    }

    private function applyFilters(QueryBuilderInterface $qb, LogQuery $query, bool $includeSearch): QueryBuilderInterface
    {
        if ($query->level !== null) {
            $qb->where('level', '=', strtolower($query->level->name));
        }

        if ($query->minLevel !== null) {
            $qb->where('level_rank', '>=', $query->minLevel->value);
        }

        if ($query->channel !== null) {
            $qb->where('channel', '=', $query->channel);
        }

        if ($query->correlationId !== null) {
            $qb->where('correlation_id', '=', $query->correlationId);
        }

        if ($query->transport !== null) {
            $qb->where('transport', '=', $query->transport);
        }

        if ($query->actorId !== null) {
            $qb->where('actor_id', '=', $query->actorId);
        }

        if ($query->operation !== null) {
            $qb->where('operation', '=', $query->operation);
        }

        if ($query->since !== null) {
            $qb->where('occurred_at', '>=', $query->since->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'));
        }

        if ($query->until !== null) {
            $qb->where('occurred_at', '<=', $query->until->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'));
        }

        if ($includeSearch && $query->search !== null && $query->search !== '') {
            $qb->where('message', 'LIKE', '%' . $query->search . '%');
        }

        return $qb;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrateRow(array $row): LogEntry
    {
        return new LogEntry(
            timestamp: is_string($row['occurred_at'] ?? null) ? $row['occurred_at'] : '',
            level: is_string($row['level'] ?? null) ? strtolower($row['level']) : 'info',
            channel: is_string($row['channel'] ?? null) ? $row['channel'] : 'app',
            message: is_string($row['message'] ?? null) ? $row['message'] : '',
            correlationId: is_string($row['correlation_id'] ?? null) ? $row['correlation_id'] : null,
            transport: is_string($row['transport'] ?? null) ? $row['transport'] : null,
            actorId: is_string($row['actor_id'] ?? null) ? $row['actor_id'] : null,
            actorType: is_string($row['actor_type'] ?? null) ? $row['actor_type'] : null,
            operation: is_string($row['operation'] ?? null) ? $row['operation'] : null,
            context: self::decodeJsonMap($row['context_json'] ?? null),
            extra: self::decodeJsonMap($row['extra_json'] ?? null),
            id: is_string($row['id'] ?? null) ? $row['id'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJsonMap(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $normalized = [];
        foreach ($decoded as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }
}
