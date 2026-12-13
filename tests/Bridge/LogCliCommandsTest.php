<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests\Bridge;

use DateTimeImmutable;
use DateTimeZone;
use Monolog\Level;
use Monolog\LogRecord;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Core\Audit\InMemoryAuditLogger;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Logging\Bridge\Cli\LogListCommand;
use PhrameCms\Logging\Bridge\Cli\LogPruneCommand;
use PhrameCms\Logging\Bridge\Cli\LogTailCommand;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Logging\Contract\LogReaderInterface;
use PhrameCms\Logging\Handler\DatabaseLogHandler;
use PhrameCms\Logging\Model\LogEntry;
use PhrameCms\Logging\Model\LogQuery;
use PhrameCms\Logging\Model\LogQueryResult;
use PhrameCms\Logging\Operation\LogListOperation;
use PhrameCms\Logging\Operation\LogPruneOperation;
use PhrameCms\Logging\Reader\DatabaseLogReader;
use PhrameCms\Logging\Reader\NullLogReader;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class LogCliCommandsTest extends TestCase
{
    public function testLogListLogTailAndLogPruneCommandsSupportTableFollowAndCleanJsonOutput(): void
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

        $handler = new DatabaseLogHandler($connection, Level::Debug, pruneInterval: 0, clock: $clock);
        $handler->handle(new LogRecord($now->modify('-20 days'), 'routing', Level::Warning, 'old-cli-warn', extra: ['correlation_id' => 'c-old']));
        $handler->handle(new LogRecord($now, 'database', Level::Error, 'recent-cli-err', extra: ['correlation_id' => 'c-new']));

        $reader = new DatabaseLogReader($connection);
        $config = new LoggingConfig(sinks: [LogSink::Db], dbMaxRows: 500);
        $bus = new OperationBus(
            registry: new OperationRegistry([
                new LogListOperation($reader),
                new LogPruneOperation($config, $clock, static fn(): InMemoryConnection => $connection),
            ]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
            clock: $clock,
        );

        $app = new CliApplication([
            new LogListCommand($bus),
            new LogTailCommand($reader, pollIntervalMicroseconds: 0, maxFollowPolls: 1),
            new LogPruneCommand($bus),
        ]);

        // 1. log:list --json produces valid JSON on stdout
        [$code, $stdout] = self::runCli($app, ['bin/phrame', 'log:list', '--min-level=error', '--json']);
        self::assertSame(ExitCode::Ok, $code);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $decoded['count']);
        self::assertIsArray($decoded['records']);
        self::assertIsArray($decoded['records'][0]);
        self::assertSame('recent-cli-err', $decoded['records'][0]['message']);

        // 2. log:list table mode
        [$tableCode, $tableOut] = self::runCli($app, ['bin/phrame', 'log:list', '--channel=database']);
        self::assertSame(ExitCode::Ok, $tableCode);
        self::assertStringContainsString('recent-cli-err', $tableOut);
        self::assertStringContainsString('c-new', $tableOut);

        // 3. log:list invalid integer option -> ValidationError
        [$badCode] = self::runCli($app, ['bin/phrame', 'log:list', '--limit=abc']);
        self::assertSame(ExitCode::ValidationError, $badCode);

        // 4. log:tail --json & standard mode
        [$tailJsonCode, $tailJsonOut] = self::runCli($app, ['bin/phrame', 'log:tail', '--lines=10', '--json']);
        self::assertSame(ExitCode::Ok, $tailJsonCode);
        /** @var array<string, mixed> $tailDecoded */
        $tailDecoded = json_decode($tailJsonOut, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($tailDecoded['available']);
        self::assertCount(2, is_array($tailDecoded['records'] ?? null) ? $tailDecoded['records'] : []);

        // 5. log:tail --follow picks up newly appended entries cleanly
        $streamingReader = new class implements LogReaderInterface {
            private int $calls = 0;

            public function isAvailable(): bool
            {
                return true;
            }

            public function source(): string
            {
                return self::SOURCE_FILE;
            }

            public function query(LogQuery $query): LogQueryResult
            {
                ++$this->calls;
                $entries = [
                    new LogEntry('2026-12-13T12:00:00+00:00', 'app', 'app', 'first-line', 'c-1'),
                ];
                if ($this->calls >= 2) {
                    array_unshift($entries, new LogEntry('2026-12-13T12:00:01+00:00', 'error', 'app', 'appended-line', 'c-2'));
                }

                return new LogQueryResult($entries, count($entries), $query->limit, $query->offset, self::SOURCE_FILE, true);
            }

            public function channels(): array
            {
                return ['app'];
            }
        };
        $followApp = new CliApplication([new LogTailCommand($streamingReader, pollIntervalMicroseconds: 0, maxFollowPolls: 1)]);
        [$followCode, $followOut] = self::runCli($followApp, ['bin/phrame', 'log:tail', '-f', '--lines=10']);
        self::assertSame(ExitCode::Ok, $followCode);
        self::assertStringContainsString('first-line', $followOut);
        self::assertStringContainsString('appended-line', $followOut);

        // 6. log:prune --dry-run --json and live execution
        [$dryCode, $dryOut] = self::runCli($app, ['bin/phrame', 'log:prune', '--older-than-days=14', '--dry-run', '--json']);
        self::assertSame(ExitCode::Ok, $dryCode);
        /** @var array<string, mixed> $dryDecoded */
        $dryDecoded = json_decode($dryOut, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($dryDecoded['dry_run']);
        self::assertSame(1, $dryDecoded['db_rows_pruned']);

        [$liveCode, $liveOut] = self::runCli($app, ['bin/phrame', 'log:prune', '--older-than-days=14']);
        self::assertSame(ExitCode::Ok, $liveCode);
        self::assertStringContainsString('Pruned 0 log file(s) and 1 database row(s).', $liveOut);

        // 7. Unavailable store graceful output on log:list and log:tail
        $nullReader = new NullLogReader();
        $nullBus = new OperationBus(
            registry: new OperationRegistry([new LogListOperation($nullReader)]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
        );
        $nullApp = new CliApplication([new LogListCommand($nullBus), new LogTailCommand($nullReader)]);
        [$nullListCode, $nullListOut] = self::runCli($nullApp, ['bin/phrame', 'log:list']);
        self::assertSame(ExitCode::Ok, $nullListCode);
        self::assertStringContainsString('No queryable log store is enabled', $nullListOut);

        [$nullTailCode, $nullTailOut] = self::runCli($nullApp, ['bin/phrame', 'log:tail']);
        self::assertSame(ExitCode::Ok, $nullTailCode);
        self::assertStringContainsString('No queryable log store is enabled', $nullTailOut);
    }

    /**
     * @param list<string> $argv
     * @return array{0: ExitCode, 1: string, 2: string}
     */
    private static function runCli(CliApplication $app, array $argv): array
    {
        $stdout = fopen('php://memory', 'r+b');
        $stderr = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        try {
            $exitCode = $app->run($argv, $stdout, $stderr);
            rewind($stdout);
            rewind($stderr);
            $out = stream_get_contents($stdout);
            $err = stream_get_contents($stderr);

            return [$exitCode, is_string($out) ? $out : '', is_string($err) ? $err : ''];
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }
}
