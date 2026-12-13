<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests\Operation;

use DateTimeImmutable;
use DateTimeZone;
use Monolog\Level;
use Monolog\LogRecord;
use PhrameCms\Core\Audit\InMemoryAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Logging\Handler\DatabaseLogHandler;
use PhrameCms\Logging\Operation\LogListOperation;
use PhrameCms\Logging\Operation\LogPruneOperation;
use PhrameCms\Logging\Reader\DatabaseLogReader;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class LogOperationsTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-log-ops-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0o750, true);
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== '' && file_exists($this->tempDir)) {
            $this->removeTree($this->tempDir);
        }
    }

    public function testLogListAndLogPruneEnforceRbacValidationAndDryRunSemantics(): void
    {
        $now = new DateTimeImmutable('2026-12-13T12:00:00.000000+00:00', new DateTimeZone('UTC'));
        $clock = new readonly class ($now) implements ClockInterface {
            public function __construct(private DateTimeImmutable $now) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };

        $connection = new InMemoryConnection();
        (new LoggingSchemaInstaller($connection))->install();

        $handler = new DatabaseLogHandler(
            connection: $connection,
            level: Level::Warning,
            pruneInterval: 0,
            clock: $clock,
        );
        $handler->handle(new LogRecord($now->modify('-20 days'), 'app', Level::Warning, 'old-db-row'));
        $handler->handle(new LogRecord($now->modify('-1 days'), 'routing', Level::Error, 'recent-db-row'));

        // Stale + fresh JSONL files + unrelated file
        $staleFile = $this->tempDir . '/phrame-2026-11-01.jsonl';
        $freshFile = $this->tempDir . '/phrame-2026-12-12.jsonl';
        $keepFile = $this->tempDir . '/keep.txt';
        file_put_contents($staleFile, "{}\n");
        file_put_contents($freshFile, "{}\n");
        file_put_contents($keepFile, "stay\n");

        $config = new LoggingConfig(
            sinks: [LogSink::File, LogSink::Db],
            logDir: $this->tempDir,
            dbMaxRows: 500,
        );

        $listOp = new LogListOperation(new DatabaseLogReader($connection));
        $pruneOp = new LogPruneOperation(
            config: $config,
            clock: $clock,
            connectionLoader: static fn(): InMemoryConnection => $connection,
        );

        $policy = new readonly class implements PolicyEnforcerInterface {
            public function assertAllowed(ActorInterface $actor, string $operation, array $requiredPermissions, array $context = []): void
            {
                foreach ($requiredPermissions as $perm) {
                    if (!in_array($perm, $actor->scopes(), true) && !in_array('*', $actor->scopes(), true)) {
                        throw AuthorizationException::denied($actor->id(), $operation, $requiredPermissions);
                    }
                }
            }
        };

        $bus = new OperationBus(
            registry: new OperationRegistry([$listOp, $pruneOp]),
            policyEnforcer: $policy,
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
            clock: $clock,
        );

        $unprivileged = self::actor('user:none', []);
        $readerActor = self::actor('user:reader', ['log.read']);
        $adminActor = self::actor('user:admin', ['log.read', 'log.admin']);

        // 1. Verify exact operation metadata & JSON schemas
        $listMeta = $listOp->metadata();
        self::assertSame(LogListOperation::NAME, $listMeta->name);
        self::assertSame([LogListOperation::PERMISSION_READ], $listMeta->requiredPermissions);
        self::assertFalse($listMeta->mutatesState);
        self::assertFalse($listMeta->supportsDryRun);
        self::assertSame([
            'type' => 'object',
            'properties' => [
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
                'offset' => ['type' => 'integer', 'minimum' => 0],
                'level' => ['type' => ['string', 'null'], 'enum' => ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', null]],
                'min_level' => ['type' => ['string', 'null'], 'enum' => ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', null]],
                'channel' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 64],
                'correlation_id' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 191],
                'transport' => ['type' => ['string', 'null'], 'enum' => ['http', 'mcp', 'cli', 'internal', null]],
                'actor_id' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 191],
                'operation' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 191],
                'search' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 200],
                'since' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 64],
                'until' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 64],
            ],
            'additionalProperties' => false,
        ], $listMeta->inputSchema);
        self::assertSame([
            'type' => 'object',
            'required' => ['records', 'count', 'total', 'limit', 'offset', 'source', 'available', 'truncated', 'channels'],
            'properties' => [
                'records' => ['type' => 'array'],
                'count' => ['type' => 'integer'],
                'total' => ['type' => 'integer'],
                'limit' => ['type' => 'integer'],
                'offset' => ['type' => 'integer'],
                'source' => ['type' => 'string'],
                'available' => ['type' => 'boolean'],
                'truncated' => ['type' => 'boolean'],
                'channels' => ['type' => 'array'],
            ],
        ], $listMeta->outputSchema);

        $pruneMeta = $pruneOp->metadata();
        self::assertSame(LogPruneOperation::NAME, $pruneMeta->name);
        self::assertSame([LogPruneOperation::PERMISSION_ADMIN], $pruneMeta->requiredPermissions);
        self::assertTrue($pruneMeta->mutatesState);
        self::assertTrue($pruneMeta->supportsDryRun);
        self::assertSame([
            'type' => 'object',
            'properties' => [
                'older_than_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365],
                'max_rows' => ['type' => 'integer', 'minimum' => LoggingConfig::MIN_DB_MAX_ROWS, 'maximum' => LoggingConfig::MAX_DB_MAX_ROWS],
            ],
            'additionalProperties' => false,
        ], $pruneMeta->inputSchema);
        self::assertSame([
            'type' => 'object',
            'required' => ['dry_run', 'files_pruned', 'db_rows_pruned', 'pruned_files', 'older_than_days', 'max_rows'],
            'properties' => [
                'dry_run' => ['type' => 'boolean'],
                'files_pruned' => ['type' => 'integer'],
                'db_rows_pruned' => ['type' => 'integer'],
                'pruned_files' => ['type' => 'array'],
                'older_than_days' => ['type' => 'integer'],
                'max_rows' => ['type' => 'integer'],
            ],
        ], $pruneMeta->outputSchema);

        // 2. Denied without log.read
        try {
            $bus->execute(new OperationRequest(LogListOperation::NAME, [], new ExecutionContext($unprivileged, 'c-1')));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // 3. Allowed with log.read (all fields + exact output payload)
        $listed = $bus->execute(new OperationRequest(
            LogListOperation::NAME,
            [
                'limit' => 10,
                'offset' => 0,
                'level' => 'error',
                'min_level' => 'error',
                'channel' => 'routing',
                'search' => 'recent-db',
                'since' => '2026-12-10T00:00:00+00:00',
                'until' => '2026-12-14T00:00:00+00:00',
            ],
            new ExecutionContext($readerActor, 'c-2'),
        ));
        self::assertFalse($listed->dryRun);
        self::assertSame(1, $listed->data['count']);
        self::assertSame(1, $listed->data['total']);
        self::assertSame(10, $listed->data['limit']);
        self::assertSame(0, $listed->data['offset']);
        self::assertSame('db', $listed->data['source']);
        self::assertTrue($listed->data['available']);
        self::assertFalse($listed->data['truncated']);
        self::assertIsArray($listed->data['channels']);
        self::assertContains('routing', $listed->data['channels']);

        // 4. Malformed since/until timestamps -> ValidationException (not 500)
        try {
            $bus->execute(new OperationRequest(
                LogListOperation::NAME,
                ['since' => 'not-a-timestamp'],
                new ExecutionContext($readerActor, 'c-3'),
            ));
            self::fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            self::assertSame('/since', $e->validationResult()->errors[0]->path);
        }

        try {
            $bus->execute(new OperationRequest(
                LogListOperation::NAME,
                ['until' => 'bad-until'],
                new ExecutionContext($readerActor, 'c-3b'),
            ));
            self::fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            self::assertSame('/until', $e->validationResult()->errors[0]->path);
        }

        // 5. log.prune denied for log.read-only actor
        try {
            $bus->execute(new OperationRequest(LogPruneOperation::NAME, ['older_than_days' => 14], new ExecutionContext($readerActor, 'c-4')));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Symlink matching filename must NOT be pruned
        $outsideFile = sys_get_temp_dir() . '/phrame-prune-outside-' . bin2hex(random_bytes(4)) . '.jsonl';
        file_put_contents($outsideFile, "{}\n");
        $symlinkStale = $this->tempDir . '/phrame-2026-10-01.jsonl';
        symlink($outsideFile, $symlinkStale);

        try {
            // 6. log.prune dry_run: true returns exact preview with ZERO deletions & clamps max_rows to config
            $preview = $bus->execute(new OperationRequest(
                LogPruneOperation::NAME,
                ['older_than_days' => 14, 'max_rows' => 900],
                new ExecutionContext($adminActor, 'c-5', dryRun: true),
            ));
            self::assertTrue($preview->dryRun);
            self::assertTrue($preview->data['dry_run']);
            self::assertSame(14, $preview->data['older_than_days']);
            self::assertSame(500, $preview->data['max_rows']);
            self::assertSame(1, $preview->data['files_pruned']);
            self::assertSame(1, $preview->data['db_rows_pruned']);
            self::assertSame(['phrame-2026-11-01.jsonl'], $preview->data['pruned_files']);
            self::assertFileExists($staleFile);
            self::assertFileExists($outsideFile);
            self::assertSame(2, $connection->query()->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)->count());

            // 7. log.prune live deletes stale file & expired DB row, preserves fresh, unrelated & symlink target
            $live = $bus->execute(new OperationRequest(
                LogPruneOperation::NAME,
                ['older_than_days' => 14],
                new ExecutionContext($adminActor, 'c-6', dryRun: false),
            ));
            self::assertFalse($live->dryRun);
            self::assertFalse($live->data['dry_run']);
            self::assertSame('logging', $live->target);
            self::assertSame(1, $live->data['files_pruned']);
            self::assertSame(1, $live->data['db_rows_pruned']);
            self::assertFileDoesNotExist($staleFile);
            self::assertFileExists($freshFile);
            self::assertFileExists($keepFile);
            self::assertFileExists($outsideFile);
            self::assertSame(1, $connection->query()->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)->count());

            // 8. max_rows ring-buffer cap pruning (dry-run + live) and default retention fallback
            for ($i = 0; $i < 104; ++$i) {
                $handler->handle(new LogRecord($now->modify('-1 hour'), 'app', Level::Warning, 'row-' . $i));
            }
            self::assertSame(105, $connection->query()->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)->count());

            $capDry = $bus->execute(new OperationRequest(
                LogPruneOperation::NAME,
                ['max_rows' => 100],
                new ExecutionContext($adminActor, 'c-7', dryRun: true),
            ));
            self::assertSame(14, $capDry->data['older_than_days']);
            self::assertSame(100, $capDry->data['max_rows']);
            self::assertSame(5, $capDry->data['db_rows_pruned']);
            self::assertSame(105, $connection->query()->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)->count());

            $capLive = $bus->execute(new OperationRequest(
                LogPruneOperation::NAME,
                ['max_rows' => 100],
                new ExecutionContext($adminActor, 'c-8', dryRun: false),
            ));
            self::assertSame(5, $capLive->data['db_rows_pruned']);
            self::assertSame(100, $connection->query()->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)->count());

            // 9. Graceful 0 when DB connection loader is null or missing table
            $noDbPrune = new LogPruneOperation(new LoggingConfig(sinks: [LogSink::Stderr]), $clock, null);
            $noDbResult = $noDbPrune->execute([], new ExecutionContext($adminActor, 'c-9'));
            self::assertSame(0, $noDbResult->data['files_pruned']);
            self::assertSame(0, $noDbResult->data['db_rows_pruned']);
        } finally {
            @unlink($outsideFile);
        }
    }

    /**
     * @param list<string> $scopes
     */
    private static function actor(string $id, array $scopes): ActorInterface
    {
        return new readonly class ($id, $scopes) implements ActorInterface {
            /** @param list<string> $scopes */
            public function __construct(private string $id, private array $scopes) {}

            public function id(): string
            {
                return $this->id;
            }

            public function type(): ActorType
            {
                return ActorType::Human;
            }

            public function scopes(): array
            {
                return $this->scopes;
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): ?string
            {
                return null;
            }
        };
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        $entries = @scandir($path);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->removeTree($path . '/' . $entry);
            }
        }

        @rmdir($path);
    }
}
