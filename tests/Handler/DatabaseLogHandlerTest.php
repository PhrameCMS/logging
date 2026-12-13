<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests\Handler;

use DateTimeImmutable;
use DateTimeZone;
use Monolog\Level;
use Monolog\LogRecord;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Logging\Handler\DatabaseLogHandler;
use PhrameCms\Logging\Handler\FallbackStreamWriter;
use PhrameCms\Logging\LoggingModule;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class DatabaseLogHandlerTest extends TestCase
{
    public function testSchemaInstallerAndDatabaseLogHandlerPersistWithAscendingMonologLevelRank(): void
    {
        $connection = new InMemoryConnection();
        $installer = new LoggingSchemaInstaller($connection);

        self::assertSame(LoggingModule::NAME, $installer->name());
        self::assertSame([LoggingSchemaInstaller::TABLE_LOG_ENTRIES], $installer->tables());
        self::assertFalse($installer->isInstalled());

        $installer->install();
        self::assertTrue($installer->isInstalled());

        // Idempotent second install
        $installer->install();
        self::assertTrue($installer->isInstalled());

        // Verify exact schema blueprint columns, lengths, nullability, PK, and indexes
        $spySchema = new class implements SchemaBuilderInterface {
            public ?\PhrameCms\Database\Schema\TableBlueprint $captured = null;

            public function createTable(string $name, callable $callback): void
            {
                $bp = new \PhrameCms\Database\Schema\TableBlueprint($name);
                $callback($bp);
                $this->captured = $bp;
            }

            public function alterTable(string $name, callable $callback): void {}

            public function dropTableIfExists(string $name): void {}

            public function hasTable(string $name): bool
            {
                return false;
            }

            public function hasColumn(string $table, string $column): bool
            {
                return false;
            }
        };
        (new LoggingSchemaInstaller($connection, $spySchema))->install();
        $capturedBlueprint = $spySchema->captured;
        self::assertNotNull($capturedBlueprint);
        self::assertSame(['seq'], $capturedBlueprint->primaryKeyColumns());
        self::assertCount(14, $capturedBlueprint->columns());
        self::assertCount(9, $capturedBlueprint->indexes());

        $colsByName = [];
        foreach ($capturedBlueprint->columns() as $col) {
            $colsByName[$col->name] = $col;
        }
        self::assertTrue($colsByName['seq']->autoIncrement);
        self::assertSame(64, $colsByName['id']->length);
        self::assertSame(64, $colsByName['occurred_at']->length);
        self::assertSame(16, $colsByName['level']->length);
        self::assertSame(64, $colsByName['channel']->length);
        self::assertSame(191, $colsByName['correlation_id']->length);
        self::assertTrue($colsByName['correlation_id']->nullable);
        self::assertSame(32, $colsByName['transport']->length);
        self::assertTrue($colsByName['transport']->nullable);
        self::assertSame(191, $colsByName['actor_id']->length);
        self::assertTrue($colsByName['actor_id']->nullable);
        self::assertSame(32, $colsByName['actor_type']->length);
        self::assertTrue($colsByName['actor_type']->nullable);
        self::assertSame(191, $colsByName['operation']->length);
        self::assertTrue($colsByName['operation']->nullable);

        $clock = new readonly class (new DateTimeImmutable('2026-12-13T12:00:00.123456+00:00', new DateTimeZone('UTC'))) implements ClockInterface {
            public function __construct(private DateTimeImmutable $now) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };

        // Auto-pruning via probabilistic pruneInterval=1 + oversized message truncation + empty context_json='{}'
        $autoPruneConn = new InMemoryConnection();
        (new LoggingSchemaInstaller($autoPruneConn))->install();
        $autoHandler = new DatabaseLogHandler(
            connection: $autoPruneConn,
            level: Level::Warning,
            maxRows: 1,
            retentionDays: 14,
            pruneInterval: 1,
            clock: $clock,
        );
        $autoHandler->handle(new LogRecord($clock->now(), 'app', Level::Warning, 'first-auto'));
        $autoHandler->handle(new LogRecord($clock->now(), 'app', Level::Error, str_repeat('X', 9_000)));

        $autoRows = $autoPruneConn->query()->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)->get();
        self::assertCount(1, $autoRows);
        self::assertIsString($autoRows[0]['id']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $autoRows[0]['id']);
        self::assertIsString($autoRows[0]['message']);
        self::assertSame(8_192, strlen($autoRows[0]['message']));
        self::assertSame('{}', $autoRows[0]['context_json']);
        self::assertSame('{"_truncated":true}', $autoRows[0]['extra_json']);

        $handler = new DatabaseLogHandler(
            connection: $connection,
            level: Level::Warning,
            maxRows: 100,
            retentionDays: 14,
            pruneInterval: 0,
            clock: $clock,
        );

        // Info is below Warning -> ignored
        $handler->handle(new LogRecord($clock->now(), 'app', Level::Info, 'ignored-info'));

        // Warning (300) and Critical (500) -> persisted with ascending Monolog level_rank
        $handler->handle(new LogRecord(
            datetime: $clock->now(),
            channel: 'routing',
            level: Level::Warning,
            message: 'slow-warning',
            context: ['status' => 429],
            extra: [
                'correlation_id' => 'req-db-1',
                'transport' => 'http',
                'actor_id' => 'user:1',
                'actor_type' => 'human',
                'operation' => 'entity.list',
                'custom' => 'kept',
            ],
        ));
        $handler->handle(new LogRecord($clock->now(), 'php', Level::Critical, 'fatal-boom'));

        $rows = $connection->query()
            ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
            ->orderBy('seq', 'ASC')
            ->get();

        self::assertCount(2, $rows);
        self::assertSame('warning', $rows[0]['level']);
        self::assertSame(300, $rows[0]['level_rank']);
        self::assertSame('routing', $rows[0]['channel']);
        self::assertSame('req-db-1', $rows[0]['correlation_id']);
        self::assertSame('http', $rows[0]['transport']);
        self::assertSame('user:1', $rows[0]['actor_id']);
        self::assertSame('human', $rows[0]['actor_type']);
        self::assertSame('entity.list', $rows[0]['operation']);
        self::assertSame('{"status":429}', $rows[0]['context_json']);
        self::assertSame('{"custom":"kept"}', $rows[0]['extra_json']);

        self::assertSame('critical', $rows[1]['level']);
        self::assertSame(500, $rows[1]['level_rank']);

        // Verify ascending Monolog scale supports level_rank >= :min_rank filtering
        $errorOrHigher = $connection->query()
            ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
            ->where('level_rank', '>=', Level::Error->value)
            ->get();
        self::assertCount(1, $errorOrHigher);
        self::assertSame('critical', $errorOrHigher[0]['level']);
    }

    public function testPrunesByRetentionDaysAndMaxRowsCap(): void
    {
        $connection = new InMemoryConnection();
        (new LoggingSchemaInstaller($connection))->install();

        $now = new DateTimeImmutable('2026-12-13T12:00:00.000000+00:00', new DateTimeZone('UTC'));
        $clock = new readonly class ($now) implements ClockInterface {
            public function __construct(private DateTimeImmutable $now) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };

        $handler = new DatabaseLogHandler(
            connection: $connection,
            level: Level::Warning,
            maxRows: 2,
            retentionDays: 7,
            pruneInterval: 0,
            clock: $clock,
        );

        // Stale row (10 days old) + 3 recent rows -> retention removes stale, maxRows=2 keeps newest 2
        $handler->handle(new LogRecord($now->modify('-10 days'), 'app', Level::Warning, 'stale'));
        $handler->handle(new LogRecord($now->modify('-2 days'), 'app', Level::Warning, 'recent-1'));
        $handler->handle(new LogRecord($now->modify('-1 days'), 'app', Level::Error, 'recent-2'));
        $handler->handle(new LogRecord($now, 'app', Level::Critical, 'recent-3'));

        $deleted = $handler->pruneNow();
        self::assertSame(2, $deleted);

        $remaining = $connection->query()
            ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
            ->orderBy('seq', 'ASC')
            ->get();
        self::assertCount(2, $remaining);
        self::assertSame('recent-2', $remaining[0]['message']);
        self::assertSame('recent-3', $remaining[1]['message']);
    }

    public function testReentrancyGuardPreventsInfiniteRecursionAndCircuitBreakerFallsBackOnce(): void
    {
        $warnings = [];
        $fallback = new FallbackStreamWriter(static function (string $line) use (&$warnings): void {
            $warnings[] = $line;
        });

        // 1. Re-entrancy guard test: connection invokes handler recursively during query()
        $inner = new InMemoryConnection();
        (new LoggingSchemaInstaller($inner))->install();

        $reentrantConnection = new class ($inner) implements ConnectionInterface {
            public ?DatabaseLogHandler $handler = null;
            public int $reentrantAttempts = 0;

            public function __construct(private readonly InMemoryConnection $inner) {}

            public function driverName(): string
            {
                return $this->inner->driverName();
            }

            public function select(string $sql, array $params = []): array
            {
                return $this->inner->select($sql, $params);
            }

            public function execute(string $sql, array $params = []): int
            {
                return $this->inner->execute($sql, $params);
            }

            public function lastInsertId(?string $name = null): string
            {
                return $this->inner->lastInsertId($name);
            }

            public function query(): QueryBuilderInterface
            {
                if ($this->handler !== null && $this->reentrantAttempts === 0) {
                    ++$this->reentrantAttempts;
                    $this->handler->handle(new LogRecord(
                        new DateTimeImmutable('2026-12-13T12:00:00+00:00'),
                        'database',
                        Level::Warning,
                        'reentrant-log',
                    ));
                }

                return $this->inner->query();
            }

            public function schema(): SchemaBuilderInterface
            {
                return $this->inner->schema();
            }

            public function transactional(callable $callback): mixed
            {
                return $this->inner->transactional($callback);
            }

            public function beginTransaction(): void
            {
                $this->inner->beginTransaction();
            }

            public function commit(): void
            {
                $this->inner->commit();
            }

            public function rollback(): void
            {
                $this->inner->rollback();
            }

            public function inTransaction(): bool
            {
                return $this->inner->inTransaction();
            }

            public function afterCommit(callable $callback): void
            {
                $this->inner->afterCommit($callback);
            }
        };

        $reentrantHandler = new DatabaseLogHandler(
            connection: $reentrantConnection,
            level: Level::Warning,
            pruneInterval: 0,
            fallback: $fallback,
        );
        $reentrantConnection->handler = $reentrantHandler;

        $reentrantHandler->handle(new LogRecord(
            new DateTimeImmutable('2026-12-13T12:00:00+00:00'),
            'app',
            Level::Error,
            'outer-log',
        ));

        self::assertSame(1, $reentrantConnection->reentrantAttempts);
        self::assertFalse($reentrantHandler->isTripped());
        self::assertSame(1, $inner->query()->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)->count());

        // 2. Failing DB (table not installed) trips circuit breaker and emits one fallback warning
        $brokenConnection = new InMemoryConnection();
        $failingHandler = new DatabaseLogHandler(
            connection: $brokenConnection,
            level: Level::Warning,
            fallback: $fallback,
        );

        $failingHandler->handle(new LogRecord(new DateTimeImmutable('2026-12-13T12:00:00+00:00'), 'app', Level::Error, 'first-fail'));
        $failingHandler->handle(new LogRecord(new DateTimeImmutable('2026-12-13T12:00:00+00:00'), 'app', Level::Error, 'second-ignored'));

        self::assertTrue($failingHandler->isTripped());
        self::assertCount(1, $warnings);
        self::assertStringContainsString('DatabaseLogHandler failed', $warnings[0]);
    }
}
