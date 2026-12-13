<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests\Handler;

use DateTimeImmutable;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PhrameCms\Logging\Handler\FallbackStreamWriter;
use PhrameCms\Logging\Handler\FaultTolerantHandler;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FaultTolerantHandlerTest extends TestCase
{
    public function testDelegatesWhenHealthy(): void
    {
        $inner = new TestHandler(Level::Warning);
        $warnings = [];
        $fallback = new FallbackStreamWriter(static function (string $line) use (&$warnings): void {
            $warnings[] = $line;
        });

        $handler = new FaultTolerantHandler($inner, $fallback, 'healthy');
        $info = new LogRecord(new DateTimeImmutable('2026-12-13T12:00:00+00:00'), 'app', Level::Info, 'info');
        $warn = new LogRecord(new DateTimeImmutable('2026-12-13T12:00:00+00:00'), 'app', Level::Warning, 'warn');

        self::assertFalse($handler->isHandling($info));
        self::assertTrue($handler->isHandling($warn));
        self::assertFalse($handler->handle($warn));
        $handler->handleBatch([$warn]);
        $handler->close();

        self::assertFalse($handler->isTripped());
        self::assertCount(2, $inner->getRecords());
        self::assertSame([], $warnings);
    }

    public function testTripsCircuitBreakerOnIsHandlingHandleBatchAndCloseExceptions(): void
    {
        $record = new LogRecord(new DateTimeImmutable('2026-12-13T12:00:00+00:00'), 'app', Level::Error, 'boom');

        $makeExploding = static fn(): HandlerInterface => new class implements HandlerInterface {
            public function isHandling(LogRecord $record): bool
            {
                throw new RuntimeException('isHandling boom');
            }

            public function handle(LogRecord $record): bool
            {
                throw new RuntimeException('handle boom');
            }

            public function handleBatch(array $records): void
            {
                throw new RuntimeException('batch boom');
            }

            public function close(): void
            {
                throw new RuntimeException('close boom');
            }
        };

        $w1 = [];
        $h1 = new FaultTolerantHandler($makeExploding(), new FallbackStreamWriter(static function (string $l) use (&$w1): void {
            $w1[] = $l;
        }), 'h1');
        self::assertFalse($h1->isHandling($record));
        self::assertTrue($h1->isTripped());
        self::assertFalse($h1->isHandling($record));
        self::assertFalse($h1->handle($record));
        $h1->handleBatch([$record]);
        self::assertCount(1, $w1);
        self::assertStringContainsString('h1', $w1[0]);
        self::assertStringContainsString('isHandling boom', $w1[0]);

        $w2 = [];
        $h2 = new FaultTolerantHandler($makeExploding(), new FallbackStreamWriter(static function (string $l) use (&$w2): void {
            $w2[] = $l;
        }));
        $h2->handleBatch([$record]);
        self::assertTrue($h2->isTripped());
        self::assertCount(1, $w2);
        self::assertStringContainsString('batch boom', $w2[0]);

        $w3 = [];
        $h3 = new FaultTolerantHandler($makeExploding(), new FallbackStreamWriter(static function (string $l) use (&$w3): void {
            $w3[] = $l;
        }), 'h3');
        $h3->close();
        self::assertTrue($h3->isTripped());
        self::assertCount(1, $w3);
        self::assertStringContainsString('close boom', $w3[0]);

        // FallbackStreamWriter scrubs inline DSN credentials and Bearer tokens before writing
        $scrubbedWarnings = [];
        $scrubbedFallback = new FallbackStreamWriter(static function (string $l) use (&$scrubbedWarnings): void {
            $scrubbedWarnings[] = $l;
        });
        $scrubbedFallback->warn('Failed pgsql://admin:topsecret@db:5432/cms with Bearer secret.jwt.val');
        self::assertCount(1, $scrubbedWarnings);
        self::assertStringNotContainsString('topsecret', $scrubbedWarnings[0]);
        self::assertStringNotContainsString('secret.jwt.val', $scrubbedWarnings[0]);
        self::assertStringContainsString('pgsql://admin:[REDACTED]@db:5432/cms', $scrubbedWarnings[0]);
        self::assertStringContainsString('Bearer [REDACTED]', $scrubbedWarnings[0]);
    }
}
