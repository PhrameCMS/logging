<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests\Reader;

use DateTimeImmutable;
use DateTimeZone;
use Monolog\Level;
use Monolog\LogRecord;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Logging\Contract\LogReaderInterface;
use PhrameCms\Logging\Handler\DatabaseLogHandler;
use PhrameCms\Logging\Model\LogQuery;
use PhrameCms\Logging\Reader\DatabaseLogReader;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use PHPUnit\Framework\TestCase;

final class DatabaseLogReaderTest extends TestCase
{
    public function testQueriesAscendingMonologLevelRankFiltersPaginationAndChannels(): void
    {
        $connection = new InMemoryConnection();
        $reader = new DatabaseLogReader($connection);

        self::assertSame(LogReaderInterface::SOURCE_DB, $reader->source());
        self::assertFalse($reader->isAvailable());
        $unavailable = $reader->query(new LogQuery(limit: 10, offset: 2));
        self::assertFalse($unavailable->available);
        self::assertFalse($unavailable->truncated);
        self::assertSame(0, $unavailable->total);
        self::assertSame(10, $unavailable->limit);
        self::assertSame(2, $unavailable->offset);
        self::assertSame([], $unavailable->records);
        self::assertContains('routing', $reader->channels());

        (new LoggingSchemaInstaller($connection))->install();
        self::assertTrue($reader->isAvailable());

        $handler = new DatabaseLogHandler(
            connection: $connection,
            level: Level::Debug,
            pruneInterval: 0,
        );

        $handler->handle(new LogRecord(
            datetime: new DateTimeImmutable('2026-12-12T08:00:00.000000+00:00', new DateTimeZone('UTC')),
            channel: 'core',
            level: Level::Debug,
            message: 'debug-noise',
            extra: ['correlation_id' => 'c-1', 'transport' => 'cli'],
        ));
        $handler->handle(new LogRecord(
            datetime: new DateTimeImmutable('2026-12-12T09:00:00.000000+00:00', new DateTimeZone('UTC')),
            channel: 'routing',
            level: Level::Info,
            message: 'info-access',
            extra: ['correlation_id' => 'c-2', 'transport' => 'http'],
        ));
        $handler->handle(new LogRecord(
            datetime: new DateTimeImmutable('2026-12-12T10:00:00.000000+00:00', new DateTimeZone('UTC')),
            channel: 'database',
            level: Level::Warning,
            message: 'slow query 50% threshold',
            context: ['ms' => 450],
            extra: ['correlation_id' => 'c-3', 'transport' => 'http', 'actor_id' => 'user:1', 'operation' => 'entity.list'],
        ));
        $handler->handle(new LogRecord(
            datetime: new DateTimeImmutable('2026-12-12T10:15:00.000000+00:00', new DateTimeZone('UTC')),
            channel: 'database',
            level: Level::Warning,
            message: 'slow query 500ms latency',
            extra: ['correlation_id' => 'c-3b', 'transport' => 'http', 'actor_id' => 'user:1', 'operation' => 'entity.list'],
        ));
        $handler->handle(new LogRecord(
            datetime: new DateTimeImmutable('2026-12-12T11:00:00.000000+00:00', new DateTimeZone('UTC')),
            channel: 'acme.jobs',
            level: Level::Critical,
            message: 'worker crashed',
            extra: ['correlation_id' => 'c-4', 'transport' => 'mcp', 'actor_id' => 'agent:9', 'operation' => 'entity.create'],
        ));

        // min_level=warning must return warning..emergency ONLY (never info/debug)
        $warnUp = $reader->query(new LogQuery(minLevel: Level::Warning));
        self::assertTrue($warnUp->available);
        self::assertSame(3, $warnUp->total);
        self::assertSame(
            ['worker crashed', 'slow query 500ms latency', 'slow query 50% threshold'],
            array_map(static fn($e): string => $e->message, $warnUp->records),
        );

        // Plain substring search (SQL LIKE fast path)
        $plainSearch = $reader->query(new LogQuery(search: 'SLOW QUERY'));
        self::assertSame(2, $plainSearch->total);
        self::assertSame(['slow query 500ms latency', 'slow query 50% threshold'], array_map(static fn($e): string => $e->message, $plainSearch->records));

        // Exact level + metadata filters + literal '%' search (must NOT match '500ms') + date range
        $filtered = $reader->query(new LogQuery(
            level: Level::Warning,
            channel: 'database',
            transport: 'http',
            actorId: 'user:1',
            operation: 'entity.list',
            search: '50%',
            since: new DateTimeImmutable('2026-12-12T09:30:00+00:00'),
            until: new DateTimeImmutable('2026-12-12T10:30:00+00:00'),
        ));
        self::assertSame(1, $filtered->total);
        self::assertSame('slow query 50% threshold', $filtered->records[0]->message);
        self::assertSame('c-3', $filtered->records[0]->correlationId);
        self::assertSame(['ms' => 450], $filtered->records[0]->context);

        // Pagination
        $paged = $reader->query(new LogQuery(limit: 2, offset: 1));
        self::assertSame(5, $paged->total);
        self::assertCount(2, $paged->records);
        self::assertSame('slow query 500ms latency', $paged->records[0]->message);
        self::assertSame('slow query 50% threshold', $paged->records[1]->message);

        // Exact scan cap does not mark truncated; exceeding scan cap marks truncated: true
        $exactCapReader = new DatabaseLogReader($connection, maxScanRows: 5);
        $exactCap = $exactCapReader->query(new LogQuery(search: '50%'));
        self::assertFalse($exactCap->truncated);
        self::assertSame(1, $exactCap->total);

        $underCapReader = new DatabaseLogReader($connection, maxScanRows: 2);
        $underCap = $underCapReader->query(new LogQuery(search: '50%'));
        self::assertTrue($underCap->truncated);

        // Channels includes observed DB channels + standard channels
        $channels = $reader->channels();
        self::assertContains('acme.jobs', $channels);
        self::assertContains('routing', $channels);
    }
}
