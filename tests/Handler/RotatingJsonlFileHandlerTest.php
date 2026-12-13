<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests\Handler;

use DateTimeImmutable;
use DateTimeZone;
use Monolog\Level;
use Monolog\LogRecord;
use PhrameCms\Logging\Handler\FallbackStreamWriter;
use PhrameCms\Logging\Handler\RotatingJsonlFileHandler;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class RotatingJsonlFileHandlerTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-logging-test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== '' && file_exists($this->tempDir)) {
            $this->removeTree($this->tempDir);
        }
    }

    public function testWrites0640JsonlRotatesDailyAndPrunesOldFiles(): void
    {
        $clock = new class (new DateTimeImmutable('2026-12-10T10:00:00+00:00', new DateTimeZone('UTC'))) implements ClockInterface {
            public function __construct(public DateTimeImmutable $now) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };

        $warnings = [];
        $fallback = new FallbackStreamWriter(static function (string $line) use (&$warnings): void {
            $warnings[] = $line;
        }, $clock);

        $handler = new RotatingJsonlFileHandler(
            logDir: $this->tempDir . '/logs',
            maxFiles: 2,
            level: Level::Info,
            clock: $clock,
            fallback: $fallback,
        );

        // Day 1
        $handler->handle(new LogRecord($clock->now(), 'app', Level::Info, 'day-1'));
        $day1Path = $handler->currentFilePath();
        self::assertFileExists($day1Path);
        self::assertSame(0o640, fileperms($day1Path) & 0o777);

        // Create an unrelated file that must NEVER be pruned
        $unrelated = $this->tempDir . '/logs/keep-me.txt';
        file_put_contents($unrelated, 'stay');

        // Day 2 & Day 3 -> Day 1 pruned (maxFiles = 2)
        $clock->now = new DateTimeImmutable('2026-12-11T10:00:00+00:00', new DateTimeZone('UTC'));
        $handler->handle(new LogRecord($clock->now(), 'app', Level::Warning, 'day-2'));

        $clock->now = new DateTimeImmutable('2026-12-12T10:00:00+00:00', new DateTimeZone('UTC'));
        $handler->handle(new LogRecord($clock->now(), 'app', Level::Error, 'day-3'));

        self::assertFileDoesNotExist($day1Path);
        self::assertFileExists($this->tempDir . '/logs/phrame-2026-12-11.jsonl');
        self::assertFileExists($this->tempDir . '/logs/phrame-2026-12-12.jsonl');
        self::assertFileExists($unrelated);
        self::assertSame([], $warnings);
        self::assertFalse($handler->isTripped());

        $lines = file($this->tempDir . '/logs/phrame-2026-12-12.jsonl', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        self::assertCount(1, $lines);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('day-3', $decoded['message']);
        self::assertSame('error', $decoded['level']);
    }

    public function testTripsCircuitBreakerAndFallsBackToStderrOnSymlinkOrUnwritablePath(): void
    {
        mkdir($this->tempDir, 0o755, true);
        $targetFile = $this->tempDir . '/target.txt';
        file_put_contents($targetFile, '');

        $clock = new readonly class (new DateTimeImmutable('2026-12-13T12:00:00+00:00', new DateTimeZone('UTC'))) implements ClockInterface {
            public function __construct(private DateTimeImmutable $now) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };

        $symlinkPath = $this->tempDir . '/phrame-2026-12-13.jsonl';
        symlink($targetFile, $symlinkPath);

        $warnings = [];
        $fallback = new FallbackStreamWriter(static function (string $line) use (&$warnings): void {
            $warnings[] = $line;
        }, $clock);

        $handler = new RotatingJsonlFileHandler(
            logDir: $this->tempDir,
            maxFiles: 7,
            level: Level::Debug,
            clock: $clock,
            fallback: $fallback,
        );

        $handler->handle(new LogRecord($clock->now(), 'app', Level::Error, 'first'));
        $handler->handle(new LogRecord($clock->now(), 'app', Level::Error, 'second'));

        self::assertTrue($handler->isTripped());
        // Only one fallback warning emitted even across multiple writes
        self::assertCount(1, $warnings);
        self::assertStringContainsString('Refusing to write log entry to symlink', $warnings[0]);
        self::assertSame('', file_get_contents($targetFile));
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
