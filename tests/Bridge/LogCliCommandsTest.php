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

        // 2. log:list table mode with filters + empty result text
        [$tableCode, $tableOut] = self::runCli($app, ['bin/phrame', 'log:list', '--channel=database', '--level=error', '--correlation-id=c-new', '--search=recent', '--offset=0']);
        self::assertSame(ExitCode::Ok, $tableCode);
        self::assertStringContainsString('recent-cli-err', $tableOut);
        self::assertStringContainsString('c-new', $tableOut);

        [$emptyCode, $emptyOut] = self::runCli($app, ['bin/phrame', 'log:list', '--search=does-not-exist']);
        self::assertSame(ExitCode::Ok, $emptyCode);
        self::assertStringContainsString('No matching log entries found.', $emptyOut);

        // 3. log:list invalid integer options -> ValidationError
        [$badCode] = self::runCli($app, ['bin/phrame', 'log:list', '--limit=abc']);
        self::assertSame(ExitCode::ValidationError, $badCode);
        [$badOffCode] = self::runCli($app, ['bin/phrame', 'log:list', '--offset=abc']);
        self::assertSame(ExitCode::ValidationError, $badOffCode);

        // 4. log:tail --json, filters, standard mode & validation errors
        [$tailJsonCode, $tailJsonOut] = self::runCli($app, ['bin/phrame', 'log:tail', '--lines=10', '--min-level=error', '--channel=database', '--correlation-id=c-new', '--json']);
        self::assertSame(ExitCode::Ok, $tailJsonCode);
        /** @var array<string, mixed> $tailDecoded */
        $tailDecoded = json_decode($tailJsonOut, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($tailDecoded['available']);
        self::assertCount(1, is_array($tailDecoded['records'] ?? null) ? $tailDecoded['records'] : []);

        [$badLines0] = self::runCli($app, ['bin/phrame', 'log:tail', '--lines=0']);
        self::assertSame(ExitCode::ValidationError, $badLines0);
        [$badLines201] = self::runCli($app, ['bin/phrame', 'log:tail', '--lines=201']);
        self::assertSame(ExitCode::ValidationError, $badLines201);
        [$badTailLevel] = self::runCli($app, ['bin/phrame', 'log:tail', '--min-level=notalevel']);
        self::assertSame(ExitCode::ValidationError, $badTailLevel);

        // 5. log:tail --follow picks up newly appended entries and deduplicates identical entries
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
                    new LogEntry('2026-12-13T12:00:00+00:00', 'warning', 'app', 'first-line', 'c-1', id: 'id-1'),
                ];
                if ($this->calls >= 2) {
                    array_unshift(
                        $entries,
                        new LogEntry('2026-12-13T12:00:00+00:00', 'warning', 'app', 'first-line', null, id: 'id-2'),
                        new LogEntry('2026-12-13T12:00:01+00:00', 'error', 'app', 'appended-line', 'c-2', id: 'id-3'),
                    );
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
        self::assertSame(1, substr_count($followOut, '[corr=c-1]'));
        self::assertStringContainsString('[2026-12-13T12:00:00+00:00] app.WARNING: first-line [corr=c-1]', $followOut);
        self::assertStringContainsString('[2026-12-13T12:00:00+00:00] app.WARNING: first-line' . "\n", $followOut);
        self::assertStringContainsString('[2026-12-13T12:00:01+00:00] app.ERROR: appended-line [corr=c-2]', $followOut);

        // 6. log:prune --dry-run (JSON + text), --max-rows, invalid options, and live execution
        [$dryCode, $dryOut] = self::runCli($app, ['bin/phrame', 'log:prune', '--older-than-days=14', '--max-rows=500', '--dry-run', '--json']);
        self::assertSame(ExitCode::Ok, $dryCode);
        /** @var array<string, mixed> $dryDecoded */
        $dryDecoded = json_decode($dryOut, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($dryDecoded['dry_run']);
        self::assertSame(1, $dryDecoded['db_rows_pruned']);

        [$dryTextCode, $dryTextOut] = self::runCli($app, ['bin/phrame', 'log:prune', '--older-than-days=14', '--dry-run']);
        self::assertSame(ExitCode::Ok, $dryTextCode);
        self::assertStringContainsString('[dry-run] Would prune 0 log file(s) and 1 database row(s).', $dryTextOut);

        [$badDaysCode] = self::runCli($app, ['bin/phrame', 'log:prune', '--older-than-days=abc']);
        self::assertSame(ExitCode::ValidationError, $badDaysCode);
        [$badMaxRowsCode] = self::runCli($app, ['bin/phrame', 'log:prune', '--max-rows=abc']);
        self::assertSame(ExitCode::ValidationError, $badMaxRowsCode);

        [$liveCode, $liveOut] = self::runCli($app, ['bin/phrame', 'log:prune', '--older-than-days=14']);
        self::assertSame(ExitCode::Ok, $liveCode);
        self::assertStringContainsString('Pruned 0 log file(s) and 1 database row(s).', $liveOut);

        // 7. Unavailable store graceful output on log:list and log:tail (text + json)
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

        [$nullTailJsonCode, $nullTailJsonOut] = self::runCli($nullApp, ['bin/phrame', 'log:tail', '--json']);
        self::assertSame(ExitCode::Ok, $nullTailJsonCode);
        /** @var array<string, mixed> $nullDecoded */
        $nullDecoded = json_decode($nullTailJsonOut, true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($nullDecoded['available']);
        self::assertSame('none', $nullDecoded['source']);
        self::assertSame([], $nullDecoded['records']);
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
