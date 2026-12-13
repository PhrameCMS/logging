<?php

declare(strict_types=1);

namespace PhrameCms\Logging;

use Closure;
use DateTimeZone;
use InvalidArgumentException;
use Monolog\Handler\FilterHandler;
use Monolog\Handler\FingersCrossed\ErrorLevelActivationStrategy;
use Monolog\Handler\FingersCrossedHandler;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\NoopHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\ProcessorInterface;
use Monolog\Processor\PsrLogMessageProcessor;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Logging\AmbientLogContextStore;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Logging\Config\LogFormat;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LoggingRuntimeSettings;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Logging\Contract\LogHandlerProviderInterface;
use PhrameCms\Logging\Contract\LogProcessorProviderInterface;
use PhrameCms\Logging\Formatter\CanonicalJsonLineFormatter;
use PhrameCms\Logging\Formatter\SafeLineFormatter;
use PhrameCms\Logging\Handler\DatabaseLogHandler;
use PhrameCms\Logging\Handler\FallbackStreamWriter;
use PhrameCms\Logging\Handler\FaultTolerantHandler;
use PhrameCms\Logging\Handler\RotatingJsonlFileHandler;
use PhrameCms\Logging\Processor\AmbientContextProcessor;
use PhrameCms\Logging\Processor\FaultTolerantProcessor;
use PhrameCms\Logging\Processor\SecretRedactionProcessor;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

final class MonologChannelFactory implements LoggerChannelFactoryInterface
{
    /** @var array<string, Logger> */
    private array $channels = [];

    /** @var list<LogHandlerProviderInterface> */
    private readonly array $handlerProviders;

    /** @var list<LogProcessorProviderInterface> */
    private readonly array $processorProviders;

    /** @var (Closure(): LoggingRuntimeSettings)|null */
    private readonly ?Closure $runtimeSettingsLoader;

    /** @var (Closure(): ?ConnectionInterface)|null */
    private readonly ?Closure $connectionLoader;

    private ?LoggingRuntimeSettings $resolvedRuntimeSettings = null;
    private ?RotatingJsonlFileHandler $sharedFileHandler = null;
    private ?DatabaseLogHandler $sharedDatabaseHandler = null;
    private bool $databaseHandlerAttempted = false;

    /** @var resource|string */
    private readonly mixed $stderrStream;

    /**
     * @param iterable<LogHandlerProviderInterface> $handlerProviders
     * @param iterable<LogProcessorProviderInterface> $processorProviders
     * @param (callable(): LoggingRuntimeSettings)|null $runtimeSettingsLoader
     * @param (callable(): ?ConnectionInterface)|null $connectionLoader
     * @param resource|string $stderrStream
     */
    public function __construct(
        private readonly LoggingConfig $config,
        private readonly LogContextStoreInterface $contextStore = new AmbientLogContextStore(),
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly FallbackStreamWriter $fallback = new FallbackStreamWriter(),
        iterable $handlerProviders = [],
        iterable $processorProviders = [],
        ?callable $runtimeSettingsLoader = null,
        ?callable $connectionLoader = null,
        mixed $stderrStream = 'php://stderr',
    ) {
        $handlers = [];
        foreach ($handlerProviders as $provider) {
            $handlers[] = $provider;
        }
        $this->handlerProviders = $handlers;

        $processors = [];
        foreach ($processorProviders as $provider) {
            $processors[] = $provider;
        }
        $this->processorProviders = $processors;

        $this->runtimeSettingsLoader = $runtimeSettingsLoader !== null ? $runtimeSettingsLoader(...) : null;
        $this->connectionLoader = $connectionLoader !== null ? $connectionLoader(...) : null;
        $this->stderrStream = $stderrStream;
    }

    public function channel(string $channel): LoggerInterface
    {
        if (preg_match(self::CHANNEL_NAME_PATTERN, $channel) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Invalid log channel name "%s"; expected pattern %s.',
                $channel,
                self::CHANNEL_NAME_PATTERN,
            ));
        }

        if (isset($this->channels[$channel])) {
            return $this->channels[$channel];
        }

        $runtimeSettings = $this->runtimeSettings();
        $channelLevel = $runtimeSettings->levelForChannel($channel, $this->config->level);

        $handlers = $this->buildHandlersForChannel($channel, $channelLevel, $runtimeSettings);
        $processors = $this->buildProcessorsForChannel($channel);

        $logger = new Logger(
            name: $channel,
            handlers: $handlers,
            processors: $processors,
            timezone: new DateTimeZone('UTC'),
            clock: $this->clock,
        );

        $this->channels[$channel] = $logger;

        return $logger;
    }

    public function runtimeSettings(): LoggingRuntimeSettings
    {
        if ($this->resolvedRuntimeSettings !== null) {
            return $this->resolvedRuntimeSettings;
        }

        if ($this->runtimeSettingsLoader === null) {
            $this->resolvedRuntimeSettings = LoggingRuntimeSettings::fromBaseConfig($this->config);

            return $this->resolvedRuntimeSettings;
        }

        try {
            $this->resolvedRuntimeSettings = ($this->runtimeSettingsLoader)();
        } catch (Throwable $e) {
            $this->fallback->warn(sprintf(
                'Failed to load runtime logging.settings (%s: %s); continuing with bootstrap LoggingConfig.',
                $e::class,
                $e->getMessage(),
            ));
            $this->resolvedRuntimeSettings = LoggingRuntimeSettings::fromBaseConfig($this->config);
        }

        return $this->resolvedRuntimeSettings;
    }

    /**
     * @return list<HandlerInterface>
     */
    private function buildHandlersForChannel(
        string $channel,
        Level $channelLevel,
        LoggingRuntimeSettings $runtimeSettings,
    ): array {
        $handlers = [];

        foreach ($this->config->sinks as $sink) {
            $handler = match ($sink) {
                LogSink::Stderr => $this->buildStderrHandler($channelLevel),
                LogSink::File => $this->buildFileHandler($channelLevel),
                LogSink::Syslog => $this->buildSyslogHandler($channelLevel),
                LogSink::Db => $this->buildDatabaseHandler($channelLevel, $runtimeSettings),
                LogSink::Null => null,
            };

            if ($handler !== null) {
                $handlers[] = $handler;
            }
        }

        foreach ($this->handlerProviders as $provider) {
            foreach ($provider->handlersForChannel($channel) as $customHandler) {
                $handlers[] = new FaultTolerantHandler(
                    inner: $customHandler,
                    fallback: $this->fallback,
                    label: $customHandler::class,
                );
            }
        }

        if ($handlers === []) {
            $handlers[] = new NoopHandler();
        }

        return $handlers;
    }

    private function buildStderrHandler(Level $level): HandlerInterface
    {
        $handler = new StreamHandler($this->stderrStream, $level);
        $handler->setFormatter(
            $this->config->resolvedStderrFormat() === LogFormat::Line
                ? new SafeLineFormatter()
                : new CanonicalJsonLineFormatter(),
        );

        return $this->maybeWrapFingersCrossed($handler);
    }

    private function buildFileHandler(Level $level): ?HandlerInterface
    {
        if ($this->config->logDir === null) {
            return null;
        }

        if ($this->sharedFileHandler === null) {
            $fileHandler = new RotatingJsonlFileHandler(
                logDir: $this->config->logDir,
                maxFiles: $this->config->maxFiles,
                level: Level::Debug,
                clock: $this->clock,
                fallback: $this->fallback,
            );
            $fileHandler->setFormatter(new CanonicalJsonLineFormatter());
            $this->sharedFileHandler = $fileHandler;
        }

        $filtered = new FilterHandler($this->sharedFileHandler, $level);

        return $this->maybeWrapFingersCrossed($filtered);
    }

    private function buildSyslogHandler(Level $level): HandlerInterface
    {
        $handler = new SyslogHandler('phramecms', LOG_USER, $level);
        $handler->setFormatter(new SafeLineFormatter());

        return new FaultTolerantHandler(
            inner: $handler,
            fallback: $this->fallback,
            label: 'syslog',
        );
    }

    private function buildDatabaseHandler(Level $channelLevel, LoggingRuntimeSettings $runtimeSettings): ?HandlerInterface
    {
        if ($this->connectionLoader === null) {
            return null;
        }

        if (!$this->databaseHandlerAttempted) {
            $this->databaseHandlerAttempted = true;

            try {
                $connection = ($this->connectionLoader)();
            } catch (Throwable $e) {
                $this->fallback->warn(sprintf(
                    'Database log sink unavailable (%s: %s); continuing without DB sink.',
                    $e::class,
                    $e->getMessage(),
                ));
                $connection = null;
            }

            if ($connection !== null) {
                $this->sharedDatabaseHandler = new DatabaseLogHandler(
                    connection: $connection,
                    level: $this->config->dbLevel,
                    maxRows: $runtimeSettings->dbMaxRows,
                    retentionDays: $runtimeSettings->dbRetentionDays,
                    clock: $this->clock,
                    fallback: $this->fallback,
                );
            }
        }

        if ($this->sharedDatabaseHandler === null) {
            return null;
        }

        $effectiveLevel = Level::fromValue(max($channelLevel->value, $this->config->dbLevel->value));

        return new FilterHandler($this->sharedDatabaseHandler, $effectiveLevel);
    }

    private function maybeWrapFingersCrossed(HandlerInterface $handler): HandlerInterface
    {
        if (!$this->config->fingersCrossed) {
            return $handler;
        }

        return new FingersCrossedHandler(
            handler: $handler,
            activationStrategy: new ErrorLevelActivationStrategy(Level::Error),
            bufferSize: $this->config->fingersCrossedBufferSize,
            bubble: true,
            stopBuffering: false,
        );
    }

    /**
     * Builds the deterministic processor pipeline:
     * 1. AmbientContextProcessor
     * 2. SecretRedactionProcessor (pre-interpolation)
     * 3. PsrLogMessageProcessor
     * 4. Custom phrame.log_processor services
     * 5. SecretRedactionProcessor (final stage — ALWAYS LAST before handlers)
     *
     * @return list<ProcessorInterface>
     */
    private function buildProcessorsForChannel(string $channel): array
    {
        $redactor = new SecretRedactionProcessor();

        $processors = [
            new AmbientContextProcessor($this->contextStore),
            $redactor,
            new PsrLogMessageProcessor(),
        ];

        foreach ($this->processorProviders as $provider) {
            foreach ($provider->processorsForChannel($channel) as $customProcessor) {
                $processors[] = new FaultTolerantProcessor(
                    inner: $customProcessor,
                    fallback: $this->fallback,
                    label: $customProcessor::class,
                );
            }
        }

        $processors[] = $redactor;

        return $processors;
    }
}
