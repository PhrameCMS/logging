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

        // 1. Denied without log.read
        try {
            $bus->execute(new OperationRequest(LogListOperation::NAME, [], new ExecutionContext($unprivileged, 'c-1')));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // 2. Allowed with log.read
        $listed = $bus->execute(new OperationRequest(
            LogListOperation::NAME,
            ['min_level' => 'error'],
            new ExecutionContext($readerActor, 'c-2'),
        ));
        self::assertSame(1, $listed->data['count']);
        self::assertSame('db', $listed->data['source']);
        self::assertTrue($listed->data['available']);

        // 3. Malformed since timestamp -> ValidationException (not 500)
        try {
            $bus->execute(new OperationRequest(
                LogListOperation::NAME,
                ['since' => 'not-a-timestamp'],
                new ExecutionContext($readerActor, 'c-3'),
            ));
            self::fail('Expected ValidationException.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // 4. log.prune denied for log.read-only actor
        try {
            $bus->execute(new OperationRequest(LogPruneOperation::NAME, ['older_than_days' => 14], new ExecutionContext($readerActor, 'c-4')));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // 5. log.prune dry_run: true returns exact preview with ZERO deletions
        $preview = $bus->execute(new OperationRequest(
            LogPruneOperation::NAME,
            ['older_than_days' => 14],
            new ExecutionContext($adminActor, 'c-5', dryRun: true),
        ));
        self::assertTrue($preview->dryRun);
        self::assertSame(1, $preview->data['files_pruned']);
        self::assertSame(1, $preview->data['db_rows_pruned']);
        self::assertSame(['phrame-2026-11-01.jsonl'], $preview->data['pruned_files']);
        self::assertFileExists($staleFile);
        self::assertSame(2, $connection->query()->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)->count());

        // 6. log.prune live deletes stale file & expired DB row, preserves fresh & unrelated
        $live = $bus->execute(new OperationRequest(
            LogPruneOperation::NAME,
            ['older_than_days' => 14],
            new ExecutionContext($adminActor, 'c-6', dryRun: false),
        ));
        self::assertFalse($live->dryRun);
        self::assertSame(1, $live->data['files_pruned']);
        self::assertSame(1, $live->data['db_rows_pruned']);
        self::assertFileDoesNotExist($staleFile);
        self::assertFileExists($freshFile);
        self::assertFileExists($keepFile);
        self::assertSame(1, $connection->query()->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)->count());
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
