<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Config;

use InvalidArgumentException;
use Monolog\Level;

final readonly class LoggingConfig
{
    public const int MIN_MAX_FILES = 1;
    public const int MAX_MAX_FILES = 365;
    public const int DEFAULT_MAX_FILES = 7;

    public const int MIN_DB_MAX_ROWS = 100;
    public const int MAX_DB_MAX_ROWS = 100_000;
    public const int DEFAULT_DB_MAX_ROWS = 5_000;

    public const int DEFAULT_FINGERS_CROSSED_BUFFER_SIZE = 250;
    public const int MIN_FINGERS_CROSSED_BUFFER_SIZE = 1;
    public const int MAX_FINGERS_CROSSED_BUFFER_SIZE = 10_000;

    /** @var list<LogSink> */
    public array $sinks;

    public ?string $logDir;

    public ?string $publicDir;

    /**
     * @param list<LogSink> $sinks
     */
    public function __construct(
        array $sinks = [LogSink::Stderr],
        public Level $level = Level::Info,
        public LogFormat $format = LogFormat::Auto,
        public bool $debug = false,
        ?string $logDir = null,
        public int $maxFiles = self::DEFAULT_MAX_FILES,
        public bool $fingersCrossed = false,
        public int $fingersCrossedBufferSize = self::DEFAULT_FINGERS_CROSSED_BUFFER_SIZE,
        public Level $dbLevel = Level::Warning,
        public int $dbMaxRows = self::DEFAULT_DB_MAX_ROWS,
        public bool $registerErrorHandlers = true,
        ?string $publicDir = null,
    ) {
        if ($sinks === []) {
            throw new InvalidArgumentException('At least one log sink must be configured.');
        }

        $dedupedSinks = [];
        foreach ($sinks as $sink) {
            if (!in_array($sink, $dedupedSinks, true)) {
                $dedupedSinks[] = $sink;
            }
        }
        $this->sinks = $dedupedSinks;

        if ($this->maxFiles < self::MIN_MAX_FILES || $this->maxFiles > self::MAX_MAX_FILES) {
            throw new InvalidArgumentException(sprintf(
                'Log maxFiles must be between %d and %d, got %d.',
                self::MIN_MAX_FILES,
                self::MAX_MAX_FILES,
                $this->maxFiles,
            ));
        }

        if (
            $this->fingersCrossedBufferSize < self::MIN_FINGERS_CROSSED_BUFFER_SIZE
            || $this->fingersCrossedBufferSize > self::MAX_FINGERS_CROSSED_BUFFER_SIZE
        ) {
            throw new InvalidArgumentException(sprintf(
                'Fingers-crossed buffer size must be between %d and %d, got %d.',
                self::MIN_FINGERS_CROSSED_BUFFER_SIZE,
                self::MAX_FINGERS_CROSSED_BUFFER_SIZE,
                $this->fingersCrossedBufferSize,
            ));
        }

        if ($this->dbMaxRows < self::MIN_DB_MAX_ROWS || $this->dbMaxRows > self::MAX_DB_MAX_ROWS) {
            throw new InvalidArgumentException(sprintf(
                'Database log maxRows must be between %d and %d, got %d.',
                self::MIN_DB_MAX_ROWS,
                self::MAX_DB_MAX_ROWS,
                $this->dbMaxRows,
            ));
        }

        $normalizedPublicDir = $publicDir !== null ? self::normalizeDirectory($publicDir, 'publicDir') : null;
        $normalizedLogDir = $logDir !== null ? self::normalizeDirectory($logDir, 'logDir') : null;

        if ($this->hasSink(LogSink::File) && $normalizedLogDir === null) {
            throw new InvalidArgumentException('logDir is required when the "file" log sink is enabled.');
        }

        if ($normalizedLogDir !== null) {
            self::assertNotInsidePublicWebroot($normalizedLogDir, $normalizedPublicDir);
        }

        $this->publicDir = $normalizedPublicDir;
        $this->logDir = $normalizedLogDir;
    }

    public static function defaults(bool $debug = false): self
    {
        return new self(
            sinks: [LogSink::Stderr],
            level: $debug ? Level::Debug : Level::Info,
            format: LogFormat::Auto,
            debug: $debug,
        );
    }

    /**
     * Parses a comma-separated string or list of sink names into validated LogSink enums.
     *
     * @param string|list<string> $sinks
     * @return list<LogSink>
     */
    public static function parseSinks(string|array $sinks): array
    {
        $rawItems = is_string($sinks) ? explode(',', $sinks) : $sinks;
        $parsed = [];

        foreach ($rawItems as $raw) {
            $name = strtolower(trim($raw));
            if ($name === '') {
                continue;
            }

            if ($name === 'stdout') {
                throw new InvalidArgumentException(
                    'The "stdout" log sink is strictly prohibited to protect MCP stdio JSON-RPC and CLI --json output; use "stderr" instead.',
                );
            }

            $sink = LogSink::tryFrom($name);
            if ($sink === null) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown log sink "%s"; allowed sinks are: stderr, file, syslog, db, null.',
                    $name,
                ));
            }

            if (!in_array($sink, $parsed, true)) {
                $parsed[] = $sink;
            }
        }

        if ($parsed === []) {
            throw new InvalidArgumentException('At least one log sink must be configured.');
        }

        return $parsed;
    }

    public static function parseLevel(string $level): Level
    {
        $normalized = strtolower(trim($level));

        return match ($normalized) {
            'debug' => Level::Debug,
            'info' => Level::Info,
            'notice' => Level::Notice,
            'warning' => Level::Warning,
            'error' => Level::Error,
            'critical' => Level::Critical,
            'alert' => Level::Alert,
            'emergency' => Level::Emergency,
            default => throw new InvalidArgumentException(sprintf(
                'Invalid PSR-3 log level "%s"; expected one of debug, info, notice, warning, error, critical, alert, emergency.',
                $level,
            )),
        };
    }

    public static function parseFormat(string $format): LogFormat
    {
        $normalized = strtolower(trim($format));
        $parsed = LogFormat::tryFrom($normalized);

        if ($parsed === null) {
            throw new InvalidArgumentException(sprintf(
                'Invalid log format "%s"; expected one of auto, json, line.',
                $format,
            ));
        }

        return $parsed;
    }

    public function hasSink(LogSink $sink): bool
    {
        return in_array($sink, $this->sinks, true);
    }

    public function resolvedStderrFormat(): LogFormat
    {
        if ($this->format !== LogFormat::Auto) {
            return $this->format;
        }

        return $this->debug ? LogFormat::Line : LogFormat::Json;
    }

    private static function normalizeDirectory(string $path, string $fieldName): string
    {
        $trimmed = trim($path);
        if ($trimmed === '' || str_contains($trimmed, "\0")) {
            throw new InvalidArgumentException(sprintf('Log %s must be a non-empty valid filesystem path.', $fieldName));
        }

        $normalized = str_replace('\\', '/', $trimmed);
        $segments = explode('/', $normalized);
        $isAbsolute = str_starts_with($normalized, '/');
        $resolved = [];

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($resolved !== [] && $resolved[count($resolved) - 1] !== '..') {
                    array_pop($resolved);
                } elseif (!$isAbsolute) {
                    $resolved[] = '..';
                }
                continue;
            }

            $resolved[] = $segment;
        }

        $rebuilt = ($isAbsolute ? '/' : '') . implode('/', $resolved);

        return $rebuilt === '' ? ($isAbsolute ? '/' : '.') : $rebuilt;
    }

    private static function assertNotInsidePublicWebroot(string $logDir, ?string $publicDir): void
    {
        $realLogDir = is_dir($logDir) ? realpath($logDir) : false;
        $effectiveLogDir = $realLogDir !== false ? str_replace('\\', '/', $realLogDir) : $logDir;

        if ($publicDir !== null) {
            $realPublicDir = is_dir($publicDir) ? realpath($publicDir) : false;
            $effectivePublicDir = $realPublicDir !== false ? str_replace('\\', '/', $realPublicDir) : $publicDir;
            $publicPrefix = rtrim($effectivePublicDir, '/');

            if ($effectiveLogDir === $publicPrefix || str_starts_with($effectiveLogDir, $publicPrefix . '/')) {
                throw new InvalidArgumentException(sprintf(
                    'Log directory "%s" must not reside inside the public webroot "%s".',
                    $logDir,
                    $publicDir,
                ));
            }
        }

        $segments = array_values(array_filter(
            explode('/', strtolower($effectiveLogDir)),
            static fn(string $segment): bool => $segment !== '',
        ));

        if (in_array('public', $segments, true)) {
            throw new InvalidArgumentException(sprintf(
                'Log directory "%s" must not reside inside a "public/" webroot directory.',
                $logDir,
            ));
        }
    }
}
