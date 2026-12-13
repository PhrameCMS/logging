<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests\Config;

use InvalidArgumentException;
use Monolog\Level;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Logging\Config\LogFormat;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LoggingRuntimeSettings;
use PhrameCms\Logging\Config\LoggingSettingsSchemaProvider;
use PhrameCms\Logging\Config\LogSink;
use PHPUnit\Framework\TestCase;

final class LoggingConfigTest extends TestCase
{
    public function testDefaultsAndResolvedStderrFormat(): void
    {
        $prod = LoggingConfig::defaults();
        self::assertSame([LogSink::Stderr], $prod->sinks);
        self::assertSame(Level::Info, $prod->level);
        self::assertSame(LogFormat::Auto, $prod->format);
        self::assertFalse($prod->debug);
        self::assertNull($prod->logDir);
        self::assertNull($prod->publicDir);
        self::assertSame(7, $prod->maxFiles);
        self::assertFalse($prod->fingersCrossed);
        self::assertSame(250, $prod->fingersCrossedBufferSize);
        self::assertSame(Level::Warning, $prod->dbLevel);
        self::assertSame(5000, $prod->dbMaxRows);
        self::assertSame(LogFormat::Json, $prod->resolvedStderrFormat());
        self::assertTrue($prod->hasSink(LogSink::Stderr));
        self::assertFalse($prod->hasSink(LogSink::File));
        self::assertTrue($prod->registerErrorHandlers);

        $upperBounds = new LoggingConfig(
            maxFiles: 1,
            fingersCrossedBufferSize: 10_000,
            dbMaxRows: 100_000,
        );
        self::assertSame(1, $upperBounds->maxFiles);
        self::assertSame(10_000, $upperBounds->fingersCrossedBufferSize);
        self::assertSame(100_000, $upperBounds->dbMaxRows);

        $dev = LoggingConfig::defaults(debug: true);
        self::assertSame(Level::Debug, $dev->level);
        self::assertTrue($dev->debug);
        self::assertSame(LogFormat::Line, $dev->resolvedStderrFormat());

        $forcedJson = new LoggingConfig(format: LogFormat::Json, debug: true);
        self::assertSame(LogFormat::Json, $forcedJson->resolvedStderrFormat());

        $forcedLine = new LoggingConfig(format: LogFormat::Line, debug: false);
        self::assertSame(LogFormat::Line, $forcedLine->resolvedStderrFormat());
    }

    public function testParseSinksDeduplicatesAndRejectsStdoutAndUnknown(): void
    {
        self::assertSame(
            [LogSink::Stderr, LogSink::File, LogSink::Db],
            LoggingConfig::parseSinks(' stderr , file, STDERR, db '),
        );
        self::assertSame([LogSink::Syslog, LogSink::Null], LoggingConfig::parseSinks(['syslog', 'null']));

        try {
            LoggingConfig::parseSinks('stderr,stdout');
            self::fail('Expected InvalidArgumentException for stdout sink.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('stdout', $e->getMessage());
        }

        try {
            LoggingConfig::parseSinks('unknown_sink');
            self::fail('Expected InvalidArgumentException for unknown sink.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Unknown log sink', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        LoggingConfig::parseSinks(' , , ');
    }

    public function testParseLevelAndFormat(): void
    {
        self::assertSame(Level::Debug, LoggingConfig::parseLevel('DEBUG'));
        self::assertSame(Level::Info, LoggingConfig::parseLevel('info'));
        self::assertSame(Level::Notice, LoggingConfig::parseLevel('notice'));
        self::assertSame(Level::Warning, LoggingConfig::parseLevel('warning'));
        self::assertSame(Level::Error, LoggingConfig::parseLevel('error'));
        self::assertSame(Level::Critical, LoggingConfig::parseLevel('critical'));
        self::assertSame(Level::Alert, LoggingConfig::parseLevel('alert'));
        self::assertSame(Level::Emergency, LoggingConfig::parseLevel('emergency'));

        self::assertSame(LogFormat::Auto, LoggingConfig::parseFormat('auto'));
        self::assertSame(LogFormat::Json, LoggingConfig::parseFormat('JSON'));
        self::assertSame(LogFormat::Line, LoggingConfig::parseFormat('line'));

        try {
            LoggingConfig::parseLevel('verbose');
            self::fail('Expected InvalidArgumentException for invalid level.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Invalid PSR-3 log level', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        LoggingConfig::parseFormat('xml');
    }

    public function testValidatesConstructorRangesAndPublicWebrootIsolation(): void
    {
        $valid = new LoggingConfig(
            sinks: [LogSink::Stderr, LogSink::File, LogSink::Stderr],
            logDir: '/var/app/var/log/../log',
            maxFiles: 365,
            fingersCrossed: true,
            fingersCrossedBufferSize: 1,
            dbMaxRows: 100,
            publicDir: '/var/app/public',
        );
        self::assertSame([LogSink::Stderr, LogSink::File], $valid->sinks);
        self::assertSame('/var/app/var/log', $valid->logDir);
        self::assertSame('/var/app/public', $valid->publicDir);

        $cases = [
            'empty sinks' => static fn(): LoggingConfig => new LoggingConfig(sinks: []),
            'file sink missing logDir' => static fn(): LoggingConfig => new LoggingConfig(sinks: [LogSink::File]),
            'maxFiles too low' => static fn(): LoggingConfig => new LoggingConfig(maxFiles: 0),
            'maxFiles too high' => static fn(): LoggingConfig => new LoggingConfig(maxFiles: 366),
            'buffer too low' => static fn(): LoggingConfig => new LoggingConfig(fingersCrossedBufferSize: 0),
            'buffer too high' => static fn(): LoggingConfig => new LoggingConfig(fingersCrossedBufferSize: 10_001),
            'dbMaxRows too low' => static fn(): LoggingConfig => new LoggingConfig(dbMaxRows: 99),
            'dbMaxRows too high' => static fn(): LoggingConfig => new LoggingConfig(dbMaxRows: 100_001),
            'logDir null byte' => static fn(): LoggingConfig => new LoggingConfig(logDir: "/tmp/log\0bad"),
            'logDir empty' => static fn(): LoggingConfig => new LoggingConfig(logDir: '   '),
            'logDir in public segment' => static fn(): LoggingConfig => new LoggingConfig(logDir: '/var/app/public/logs'),
            'logDir traversal into public' => static fn(): LoggingConfig => new LoggingConfig(logDir: '/var/app/var/../public/logs'),
            'logDir inside explicit publicDir' => static fn(): LoggingConfig => new LoggingConfig(logDir: '/srv/www/logs', publicDir: '/srv/www'),
        ];

        foreach ($cases as $label => $factory) {
            try {
                $factory();
                self::fail(sprintf('Expected InvalidArgumentException for case "%s".', $label));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRuntimeSettingsFromArrayClampsAndFiltersInvalidEntries(): void
    {
        $base = new LoggingConfig(dbMaxRows: 2_000);
        $settings = LoggingRuntimeSettings::fromArray([
            'channel_levels' => [
                'entity' => 'debug',
                'routing' => 'error',
                'InvalidUpper' => 'debug',
                'bad_level' => 'nope',
            ],
            'slow_query_threshold_ms' => 75_000,
            'log_http_4xx' => true,
            'db_retention_days' => 500,
            'db_max_rows' => 9_999,
        ], $base);

        self::assertSame(Level::Debug, $settings->levelForChannel('entity', Level::Info));
        self::assertSame(Level::Error, $settings->levelForChannel('routing', Level::Info));
        self::assertSame(Level::Info, $settings->levelForChannel('core', Level::Info));
        self::assertSame(60_000, $settings->slowQueryThresholdMs);
        self::assertTrue($settings->logHttp4xx);
        self::assertSame(365, $settings->dbRetentionDays);
        self::assertSame(2_000, $settings->dbMaxRows);

        $lower = LoggingRuntimeSettings::fromArray([
            'slow_query_threshold_ms' => -10,
            'db_retention_days' => 0,
            'db_max_rows' => 500,
        ], $base);
        self::assertSame(0, $lower->slowQueryThresholdMs);
        self::assertSame(1, $lower->dbRetentionDays);
        self::assertSame(500, $lower->dbMaxRows);
    }

    public function testSettingsSchemaValidatesValidAndRejectsInvalidPayloads(): void
    {
        $provider = new LoggingSettingsSchemaProvider();
        self::assertSame('logging.settings', $provider->prefix());

        $validator = new JsonSchemaValidator();

        $validResult = $validator->validate([
            'channel_levels' => ['entity' => 'debug', 'routing' => 'warning'],
            'slow_query_threshold_ms' => 250,
            'log_http_4xx' => false,
            'db_retention_days' => 14,
            'db_max_rows' => 5000,
        ], $provider->schema());
        self::assertTrue($validResult->isValid());

        $invalidResult = $validator->validate([
            'unknown_key' => true,
        ], $provider->schema());
        self::assertFalse($invalidResult->isValid());
    }
}
