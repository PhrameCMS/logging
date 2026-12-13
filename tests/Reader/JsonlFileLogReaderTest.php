<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests\Reader;

use DateTimeImmutable;
use InvalidArgumentException;
use Monolog\Level;
use PhrameCms\Logging\Contract\LogReaderInterface;
use PhrameCms\Logging\Model\LogQuery;
use PhrameCms\Logging\Reader\JsonlFileLogReader;
use PhrameCms\Logging\Reader\NullLogReader;
use PHPUnit\Framework\TestCase;

final class JsonlFileLogReaderTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-log-reader-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0o750, true);
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== '' && file_exists($this->tempDir)) {
            $this->removeTree($this->tempDir);
        }
    }

    public function testReverseChronologicalMultiFileQueryFiltersMalformedLinesAndSymlinks(): void
    {
        $day1 = $this->tempDir . '/phrame-2026-12-11.jsonl';
        $day2 = $this->tempDir . '/phrame-2026-12-12.jsonl';

        file_put_contents($day1, implode("\n", [
            self::line('2026-12-11T10:00:00.000000+00:00', 'debug', 'core', 'day1-debug', 'c-1', 'cli', 'user:1', 'op.a'),
            self::line('2026-12-11T11:00:00.000000+00:00', 'warning', 'routing', 'day1-warn slow path', 'c-2', 'http', 'user:2', 'op.b'),
        ]) . "\n");

        file_put_contents($day2, implode("\n", [
            self::line('2026-12-12T09:00:00.000000+00:00', 'error', 'acme.custom', 'day2-err database timeout', 'c-3', 'mcp', 'agent:1', 'entity.create'),
            self::line('2026-12-12T10:00:00.000000+00:00', 'critical', 'php', 'day2-fatal memory', 'c-4', 'http', 'user:1', 'entity.update'),
            '{malformed partial tail line',
        ]) . "\n");

        // Unrelated file and symlinked matching file must BOTH be ignored
        file_put_contents($this->tempDir . '/notes.jsonl', self::line('2026-12-13T00:00:00+00:00', 'emergency', 'app', 'ignored-filename') . "\n");
        $outsideTarget = sys_get_temp_dir() . '/phrame-outside-' . bin2hex(random_bytes(4)) . '.jsonl';
        file_put_contents($outsideTarget, self::line('2026-12-13T01:00:00+00:00', 'emergency', 'app', 'symlink-escape') . "\n");
        symlink($outsideTarget, $this->tempDir . '/phrame-2026-12-13.jsonl');

        try {
            $reader = new JsonlFileLogReader($this->tempDir);
            self::assertTrue($reader->isAvailable());
            self::assertSame(LogReaderInterface::SOURCE_FILE, $reader->source());

            // Full reverse-chronological ordering
            $all = $reader->query(new LogQuery(limit: 10));
            self::assertTrue($all->available);
            self::assertFalse($all->truncated);
            self::assertSame(4, $all->total);
            self::assertSame(['day2-fatal memory', 'day2-err database timeout', 'day1-warn slow path', 'day1-debug'], array_map(static fn($e): string => $e->message, $all->records));

            // Pagination
            $page = $reader->query(new LogQuery(limit: 2, offset: 1));
            self::assertSame(4, $page->total);
            self::assertSame(['day2-err database timeout', 'day1-warn slow path'], array_map(static fn($e): string => $e->message, $page->records));

            // All filter dimensions
            $minWarn = $reader->query(new LogQuery(minLevel: Level::Warning));
            self::assertSame(3, $minWarn->total);

            $exactErr = $reader->query(new LogQuery(level: Level::Error));
            self::assertSame(1, $exactErr->total);
            self::assertSame('c-3', $exactErr->records[0]->correlationId);

            $byFields = $reader->query(new LogQuery(
                channel: 'acme.custom',
                correlationId: 'c-3',
                transport: 'mcp',
                actorId: 'agent:1',
                operation: 'entity.create',
                search: 'TIMEOUT',
                since: new DateTimeImmutable('2026-12-12T08:00:00+00:00'),
                until: new DateTimeImmutable('2026-12-12T09:30:00+00:00'),
            ));
            self::assertSame(1, $byFields->total);
            self::assertSame('day2-err database timeout', $byFields->records[0]->message);

            // Channels includes standard + observed custom channel
            $channels = $reader->channels();
            self::assertContains('routing', $channels);
            self::assertContains('acme.custom', $channels);

            // Scan cap sets truncated: true
            $cappedReader = new JsonlFileLogReader($this->tempDir, maxScannedLines: 2);
            $capped = $cappedReader->query(new LogQuery(limit: 10));
            self::assertTrue($capped->truncated);
            self::assertLessThanOrEqual(2, $capped->total);
        } finally {
            @unlink($outsideTarget);
        }
    }

    public function testMissingOrSymlinkedLogDirAndNullLogReaderAndInvalidQuery(): void
    {
        $missing = new JsonlFileLogReader($this->tempDir . '/does-not-exist');
        self::assertFalse($missing->isAvailable());
        $missingResult = $missing->query(new LogQuery());
        self::assertFalse($missingResult->available);
        self::assertSame([], $missingResult->records);

        $symlinkDir = $this->tempDir . '/link-dir';
        symlink($this->tempDir, $symlinkDir);
        self::assertFalse((new JsonlFileLogReader($symlinkDir))->isAvailable());

        $nullReader = new NullLogReader();
        self::assertFalse($nullReader->isAvailable());
        self::assertSame(LogReaderInterface::SOURCE_NONE, $nullReader->source());
        self::assertSame([], $nullReader->channels());
        $nullResult = $nullReader->query(new LogQuery(limit: 10, offset: 5));
        self::assertFalse($nullResult->available);
        self::assertSame(10, $nullResult->limit);
        self::assertSame(5, $nullResult->offset);

        try {
            new LogQuery(limit: 0);
            self::fail('Expected InvalidArgumentException for limit 0.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        new LogQuery(offset: -1);
    }

    private static function line(
        string $timestamp,
        string $level,
        string $channel,
        string $message,
        ?string $correlationId = null,
        ?string $transport = null,
        ?string $actorId = null,
        ?string $operation = null,
    ): string {
        return json_encode([
            'timestamp' => $timestamp,
            'level' => $level,
            'channel' => $channel,
            'message' => $message,
            'correlation_id' => $correlationId,
            'transport' => $transport,
            'actor_id' => $actorId,
            'actor_type' => $actorId !== null ? 'human' : null,
            'operation' => $operation,
            'context' => ['k' => 'v'],
            'extra' => [],
        ], JSON_THROW_ON_ERROR);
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
