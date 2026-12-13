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
            self::line('2026-12-12T09:00:00.000000+00:00', 'error', 'acme.custom', 'day2-err database timeout', 'c-3', 'mcp', 'agent:1', 'entity.create', ['extra_k' => 'extra_v'], 'log_99'),
            self::line('2026-12-12T10:00:00.000000+00:00', 'critical', 'php', 'day2-fatal memory', 'c-4', 'http', 'user:1', 'entity.update'),
            '{"timestamp":123,"level":"info","channel":"app","message":"bad-ts"}',
            '{"timestamp":"2026-12-12T10:01:00+00:00","level":123,"channel":"app","message":"bad-lvl"}',
            '{"timestamp":"2026-12-12T10:01:00+00:00","level":"info","channel":123,"message":"bad-ch"}',
            '{"timestamp":"2026-12-12T10:01:00+00:00","level":"info","channel":"app","message":123}',
            '"scalar-json-ignored"',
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
            self::assertSame([
                'id' => 'log_99',
                'timestamp' => '2026-12-12T09:00:00.000000+00:00',
                'level' => 'error',
                'channel' => 'acme.custom',
                'message' => 'day2-err database timeout',
                'correlation_id' => 'c-3',
                'transport' => 'mcp',
                'actor_id' => 'agent:1',
                'actor_type' => 'human',
                'operation' => 'entity.create',
                'context' => ['k' => 'v'],
                'extra' => ['extra_k' => 'extra_v'],
            ], $byFields->records[0]->toArray());

            // Exact boundary since/until matching and non-matching
            self::assertSame(1, $reader->query(new LogQuery(
                since: new DateTimeImmutable('2026-12-12T09:00:00+00:00'),
                until: new DateTimeImmutable('2026-12-12T09:00:00+00:00'),
            ))->total);
            self::assertSame(0, $reader->query(new LogQuery(since: new DateTimeImmutable('2026-12-13T00:00:00+00:00')))->total);
            self::assertSame(0, $reader->query(new LogQuery(until: new DateTimeImmutable('2026-12-11T09:00:00+00:00')))->total);
            self::assertSame(0, $reader->query(new LogQuery(search: 'nonexistent-needle'))->total);
            self::assertSame(0, $reader->query(new LogQuery(actorId: 'nobody'))->total);
            self::assertSame(0, $reader->query(new LogQuery(operation: 'op.none'))->total);
            self::assertSame(0, $reader->query(new LogQuery(transport: 'internal'))->total);
            self::assertSame(0, $reader->query(new LogQuery(correlationId: 'c-none'))->total);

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
        $missingResult = $missing->query(new LogQuery(limit: 1, offset: 0));
        self::assertFalse($missingResult->available);
        self::assertFalse($missingResult->truncated);
        self::assertSame(0, $missingResult->total);
        self::assertSame(1, $missingResult->limit);
        self::assertSame(0, $missingResult->offset);
        self::assertSame([], $missingResult->records);
        self::assertContains('routing', $missing->channels());

        $symlinkDir = $this->tempDir . '/link-dir';
        symlink($this->tempDir, $symlinkDir);
        self::assertFalse((new JsonlFileLogReader($symlinkDir))->isAvailable());
        self::assertFalse((new JsonlFileLogReader($symlinkDir . '/'))->isAvailable());

        $nullReader = new NullLogReader();
        self::assertFalse($nullReader->isAvailable());
        self::assertSame(LogReaderInterface::SOURCE_NONE, $nullReader->source());
        self::assertSame([], $nullReader->channels());
        $nullResult = $nullReader->query(new LogQuery(limit: 200, offset: 5));
        self::assertFalse($nullResult->available);
        self::assertFalse($nullResult->truncated);
        self::assertSame(0, $nullResult->total);
        self::assertSame(200, $nullResult->limit);
        self::assertSame(5, $nullResult->offset);
        self::assertSame([], $nullResult->records);

        try {
            new LogQuery(limit: 0);
            self::fail('Expected InvalidArgumentException for limit 0.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            new LogQuery(limit: 201);
            self::fail('Expected InvalidArgumentException for limit 201.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        new LogQuery(offset: -1);
    }

    public function testMultiChunkBackwardReadReassemblesLinesAcross64KiBBoundary(): void
    {
        $file = $this->tempDir . '/phrame-2026-12-13.jsonl';
        $padding = str_repeat('x', 900);
        $lines = [];
        for ($i = 1; $i <= 90; ++$i) {
            $lines[] = self::line(
                sprintf('2026-12-13T10:%02d:00.000000+00:00', intdiv($i, 2)),
                'info',
                'app',
                sprintf('chunk-entry-%03d-%s', $i, $padding),
            );
        }
        $payload = implode("\n", $lines) . "\n";
        self::assertGreaterThan(JsonlFileLogReader::CHUNK_BYTES, strlen($payload));
        file_put_contents($file, $payload);

        $reader = new JsonlFileLogReader($this->tempDir);
        $result = $reader->query(new LogQuery(limit: 100));

        self::assertTrue($result->available);
        self::assertFalse($result->truncated);
        self::assertSame(90, $result->total);
        self::assertCount(90, $result->records);
        self::assertStringStartsWith('chunk-entry-090-', $result->records[0]->message);
        self::assertStringStartsWith('chunk-entry-045-', $result->records[45]->message);
        self::assertStringStartsWith('chunk-entry-001-', $result->records[89]->message);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private static function line(
        string $timestamp,
        string $level,
        string $channel,
        string $message,
        ?string $correlationId = null,
        ?string $transport = null,
        ?string $actorId = null,
        ?string $operation = null,
        array $extra = [],
        ?string $id = null,
    ): string {
        $payload = [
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
            'extra' => $extra,
        ];
        if ($id !== null) {
            $payload['id'] = $id;
        }

        return json_encode($payload, JSON_THROW_ON_ERROR);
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
