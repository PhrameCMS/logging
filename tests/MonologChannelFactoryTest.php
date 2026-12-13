<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PhrameCms\Core\Logging\AmbientLogContextStore;
use PhrameCms\Logging\Config\LogFormat;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LoggingRuntimeSettings;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Logging\Contract\LogHandlerProviderInterface;
use PhrameCms\Logging\Contract\LogProcessorProviderInterface;
use PhrameCms\Logging\Handler\FallbackStreamWriter;
use PhrameCms\Logging\MonologChannelFactory;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;

final class MonologChannelFactoryTest extends TestCase
{
    public function testCachesChannelsValidatesNamesAndAppliesChannelLevelOverrides(): void
    {
        $testHandler = new TestHandler(Level::Debug);
        $handlerProvider = new readonly class ($testHandler) implements LogHandlerProviderInterface {
            public function __construct(private TestHandler $handler) {}

            public function handlersForChannel(string $channel): array
            {
                return [$this->handler];
            }
        };

        $stream = fopen('php://memory', 'r+b');
        self::assertIsResource($stream);

        $config = new LoggingConfig(
            sinks: [LogSink::Stderr],
            level: Level::Warning,
            format: LogFormat::Json,
        );

        $factory = new MonologChannelFactory(
            config: $config,
            handlerProviders: [$handlerProvider],
            runtimeSettingsLoader: static fn(): LoggingRuntimeSettings => new LoggingRuntimeSettings(
                channelLevels: ['entity' => Level::Debug],
            ),
            stderrStream: $stream,
        );

        $entityLogger = $factory->channel('entity');
        self::assertSame($entityLogger, $factory->channel('entity'));

        // 'entity' overridden to Debug; 'routing' inherits global Warning
        $entityLogger->debug('entity-debug-visible');
        $factory->channel('routing')->info('routing-info-filtered');
        $factory->channel('routing')->warning('routing-warning-visible');

        rewind($stream);
        $output = stream_get_contents($stream);
        self::assertIsString($output);
        $lines = array_values(array_filter(explode("\n", trim($output)), static fn(string $l): bool => $l !== ''));
        self::assertCount(2, $lines);
        self::assertStringContainsString('entity-debug-visible', $lines[0]);
        self::assertStringContainsString('routing-warning-visible', $lines[1]);
        self::assertStringNotContainsString('routing-info-filtered', $output);

        fclose($stream);

        $this->expectException(InvalidArgumentException::class);
        $factory->channel('Invalid/Channel');
    }

    public function testTwoStageRedactionScrubsPlaceholdersAndCustomProcessorSecretsAndIsolatesCrashingHandlers(): void
    {
        $capturedHandler = new TestHandler(Level::Debug);
        $crashingHandler = new class extends AbstractProcessingHandler {
            public int $attempts = 0;

            protected function write(LogRecord $record): void
            {
                ++$this->attempts;

                throw new RuntimeException('Sentry webhook unreachable');
            }
        };

        $handlerProvider = new readonly class ($crashingHandler, $capturedHandler) implements LogHandlerProviderInterface {
            public function __construct(
                private AbstractProcessingHandler $crashing,
                private TestHandler $captured,
            ) {}

            public function handlersForChannel(string $channel): array
            {
                return [$this->crashing, $this->captured];
            }
        };

        // Custom processor that accidentally injects a secret into extra
        $leakyProcessor = new class implements ProcessorInterface {
            public function __invoke(LogRecord $record): LogRecord
            {
                return $record->with(extra: [
                    ...$record->extra,
                    'custom_api_key' => 'dummy-plugin-key',
                    'custom_tag' => 'ok',
                ]);
            }
        };

        $processorProvider = new readonly class ($leakyProcessor) implements LogProcessorProviderInterface {
            public function __construct(private ProcessorInterface $processor) {}

            public function processorsForChannel(string $channel): array
            {
                return [$this->processor];
            }
        };

        $warnings = [];
        $fallback = new FallbackStreamWriter(static function (string $line) use (&$warnings): void {
            $warnings[] = $line;
        });

        $contextStore = new AmbientLogContextStore();
        $factory = new MonologChannelFactory(
            config: new LoggingConfig(sinks: [LogSink::Null], level: Level::Debug),
            contextStore: $contextStore,
            fallback: $fallback,
            handlerProviders: [$handlerProvider],
            processorProviders: [$processorProvider],
        );

        $contextStore->with(['correlation_id' => 'corr-pipe-1', 'transport' => 'mcp'], static function () use ($factory): void {
            $factory->channel('user')->warning('Failed auth for {user} using {password}', [
                'user' => 'bob',
                'password' => 'TopSecret99!',
                'token_prefix' => 'phr_ok',
            ]);
            $factory->channel('user')->info('Second message after crash');
        });

        // Crashing handler was isolated and tripped after first attempt; capturedHandler received both!
        self::assertSame(1, $crashingHandler->attempts);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('Sentry webhook unreachable', $warnings[0]);

        $records = $capturedHandler->getRecords();
        self::assertCount(2, $records);
        self::assertSame('Failed auth for bob using [REDACTED]', $records[0]->message);
        self::assertSame('[REDACTED]', $records[0]->context['password']);
        self::assertSame('phr_ok', $records[0]->context['token_prefix']);
        self::assertSame('[REDACTED]', $records[0]->extra['custom_api_key']);
        self::assertSame('ok', $records[0]->extra['custom_tag']);
        self::assertSame('corr-pipe-1', $records[0]->extra['correlation_id']);
        self::assertSame('mcp', $records[0]->extra['transport']);
    }

    public function testFingersCrossedBuffersDebugAndFlushesOnlyOnError(): void
    {
        $stream = fopen('php://memory', 'r+b');
        self::assertIsResource($stream);

        $clock = new readonly class (new DateTimeImmutable('2026-12-13T12:00:00+00:00', new DateTimeZone('UTC'))) implements ClockInterface {
            public function __construct(private DateTimeImmutable $now) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };

        $factory = new MonologChannelFactory(
            config: new LoggingConfig(
                sinks: [LogSink::Stderr],
                level: Level::Debug,
                format: LogFormat::Json,
                fingersCrossed: true,
                fingersCrossedBufferSize: 50,
            ),
            clock: $clock,
            stderrStream: $stream,
        );

        $logger = $factory->channel('app');
        $logger->debug('step-1-buffered');
        $logger->info('step-2-buffered');

        rewind($stream);
        self::assertSame('', stream_get_contents($stream));

        $logger->error('step-3-triggers-flush');

        rewind($stream);
        $flushed = stream_get_contents($stream);
        self::assertIsString($flushed);
        self::assertStringContainsString('step-1-buffered', $flushed);
        self::assertStringContainsString('step-2-buffered', $flushed);
        self::assertStringContainsString('step-3-triggers-flush', $flushed);

        fclose($stream);
    }

    public function testRuntimeSettingsLoaderFailureFallsBackGracefully(): void
    {
        $warnings = [];
        $fallback = new FallbackStreamWriter(static function (string $line) use (&$warnings): void {
            $warnings[] = $line;
        });

        $factory = new MonologChannelFactory(
            config: new LoggingConfig(sinks: [LogSink::Null], level: Level::Info),
            fallback: $fallback,
            runtimeSettingsLoader: static function (): LoggingRuntimeSettings {
                throw new RuntimeException('DB offline at boot');
            },
        );

        $settings = $factory->runtimeSettings();
        self::assertSame([], $settings->channelLevels);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('DB offline at boot', $warnings[0]);
    }

    public function testFaultIsolatesCrashingCustomProcessorAndEmitsTruncatedFlagEndToEnd(): void
    {
        $crashingProcessor = new class implements ProcessorInterface {
            public int $calls = 0;

            public function __invoke(LogRecord $record): LogRecord
            {
                ++$this->calls;

                throw new RuntimeException('Custom processor exploded');
            }
        };

        $processorProvider = new readonly class ($crashingProcessor) implements LogProcessorProviderInterface {
            public function __construct(private ProcessorInterface $processor) {}

            public function processorsForChannel(string $channel): array
            {
                return [$this->processor];
            }
        };

        $stream = fopen('php://memory', 'r+b');
        self::assertIsResource($stream);

        $warnings = [];
        $fallback = new FallbackStreamWriter(static function (string $line) use (&$warnings): void {
            $warnings[] = $line;
        });

        $factory = new MonologChannelFactory(
            config: new LoggingConfig(sinks: [LogSink::Stderr], level: Level::Debug, format: LogFormat::Json),
            fallback: $fallback,
            processorProviders: [$processorProvider],
            stderrStream: $stream,
        );

        $deep = 'leaf';
        for ($i = 0; $i < 12; ++$i) {
            $deep = ['lvl' => $deep];
        }

        $logger = $factory->channel('app');
        $logger->error('first-with-deep-context', ['deep' => $deep, 'X-Api-Key' => 'dummy-key']);
        $logger->info('second-after-processor-trip');

        // Crashing custom processor tripped once and did NOT block logging or final redaction
        self::assertSame(1, $crashingProcessor->calls);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('Custom processor exploded', $warnings[0]);

        rewind($stream);
        $raw = stream_get_contents($stream);
        self::assertIsString($raw);
        $lines = array_values(array_filter(explode("\n", trim($raw)), static fn(string $l): bool => $l !== ''));
        self::assertCount(2, $lines);

        /** @var array<string, mixed> $first */
        $first = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($first['extra']);
        self::assertTrue($first['extra']['_truncated'] ?? false);
        self::assertIsArray($first['context']);
        self::assertSame('[REDACTED]', $first['context']['X-Api-Key']);

        fclose($stream);
    }

    public function testSharesDatabaseSinkCircuitBreakerAcrossMultipleChannels(): void
    {
        $warnings = [];
        $fallback = new FallbackStreamWriter(static function (string $line) use (&$warnings): void {
            $warnings[] = $line;
        });

        $factory = new MonologChannelFactory(
            config: new LoggingConfig(sinks: [LogSink::Db], level: Level::Debug, dbLevel: Level::Warning),
            fallback: $fallback,
            connectionLoader: static function (): never {
                throw new RuntimeException('Cannot connect pgsql://u:secret@db:5432/app');
            },
        );

        $factory->channel('routing')->error('route-err');
        $factory->channel('entity')->error('entity-err');
        $factory->channel('user')->error('user-err');

        // Strictly ONE scrubbed warning emitted across all three channels
        self::assertCount(1, $warnings);
        self::assertStringNotContainsString('secret', $warnings[0]);
        self::assertStringContainsString('pgsql://u:[REDACTED]@db:5432/app', $warnings[0]);
    }
}
