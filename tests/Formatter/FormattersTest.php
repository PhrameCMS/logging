<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests\Formatter;

use DateTimeImmutable;
use DateTimeZone;
use Monolog\Level;
use Monolog\LogRecord;
use PhrameCms\Logging\Formatter\CanonicalJsonLineFormatter;
use PhrameCms\Logging\Formatter\SafeLineFormatter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FormattersTest extends TestCase
{
    public function testCanonicalJsonLineFormatterEmitsOtelAlignedSchema(): void
    {
        $formatter = new CanonicalJsonLineFormatter();

        $record = new LogRecord(
            datetime: new DateTimeImmutable('2026-12-13T13:25:14.382910+02:00'),
            channel: 'routing',
            level: Level::Error,
            message: 'Unhandled exception',
            context: ['status' => 500],
            extra: [
                'correlation_id' => 'req_123',
                'transport' => 'http',
                'actor_id' => 'user:1',
                'actor_type' => 'human',
                'operation' => 'entity.create',
                'route' => 'api.entity.create',
            ],
        );

        $line = $formatter->format($record);
        self::assertStringEndsWith("\n", $line);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(trim($line), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('2026-12-13T11:25:14.382910+00:00', $decoded['timestamp']);
        self::assertSame('error', $decoded['level']);
        self::assertSame('routing', $decoded['channel']);
        self::assertSame('Unhandled exception', $decoded['message']);
        self::assertSame('req_123', $decoded['correlation_id']);
        self::assertSame('http', $decoded['transport']);
        self::assertSame('user:1', $decoded['actor_id']);
        self::assertSame('human', $decoded['actor_type']);
        self::assertSame('entity.create', $decoded['operation']);
        self::assertSame(['status' => 500], $decoded['context']);
        self::assertSame(['route' => 'api.entity.create'], $decoded['extra']);
    }

    public function testCanonicalJsonLineFormatterTruncatesOversizedPayloadsAndCapsDepth(): void
    {
        $formatter = new CanonicalJsonLineFormatter();

        $oversizedMessage = str_repeat('A', CanonicalJsonLineFormatter::MAX_MESSAGE_BYTES + 500);
        $oversizedContext = ['blob' => str_repeat('B', CanonicalJsonLineFormatter::MAX_ENTRY_BYTES + 4000)];

        $record = new LogRecord(
            datetime: new DateTimeImmutable('2026-12-13T12:00:00.000000+00:00'),
            channel: 'app',
            level: Level::Warning,
            message: $oversizedMessage,
            context: $oversizedContext,
        );

        $line = $formatter->format($record);
        self::assertLessThanOrEqual(CanonicalJsonLineFormatter::MAX_ENTRY_BYTES, strlen($line));

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(trim($line), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded['extra']);
        self::assertTrue($decoded['extra']['_truncated'] ?? false);
        self::assertIsString($decoded['message']);
        self::assertLessThanOrEqual(CanonicalJsonLineFormatter::MAX_MESSAGE_BYTES, strlen($decoded['message']));

        // Depth truncation & Throwable normalization fallback
        $deep = 'leaf';
        for ($i = 0; $i < 11; ++$i) {
            $deep = ['k' => $deep];
        }

        $deepLine = $formatter->format(new LogRecord(
            datetime: new DateTimeImmutable('2026-12-13T12:00:00.000000+00:00'),
            channel: 'app',
            level: Level::Info,
            message: 'deep',
            context: ['nested' => $deep, 'err' => self::buildDeepException(30), 'nan' => NAN],
        ));

        /** @var array<string, mixed> $decodedDeep */
        $decodedDeep = json_decode(trim($deepLine), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedDeep['extra']);
        self::assertTrue($decodedDeep['extra']['_truncated'] ?? false);
        self::assertStringContainsString('[MAX_DEPTH]', $deepLine);
        self::assertIsArray($decodedDeep['context']);
        self::assertSame('NAN', $decodedDeep['context']['nan']);
        self::assertIsArray($decodedDeep['context']['err']);
        self::assertIsArray($decodedDeep['context']['err']['trace']);
        self::assertCount(CanonicalJsonLineFormatter::MAX_TRACE_FRAMES, $decodedDeep['context']['err']['trace']);

        // Batch formatting
        $batch = $formatter->formatBatch([$record, $record]);
        self::assertCount(2, explode("\n", trim($batch)));
    }

    private static function buildDeepException(int $remaining): RuntimeException
    {
        if ($remaining <= 0) {
            return new RuntimeException('boom');
        }

        return self::buildDeepException($remaining - 1);
    }

    public function testSafeLineFormatterNeutralizesCrlfAndAnsiEscapeSequences(): void
    {
        $formatter = new SafeLineFormatter();

        $record = new LogRecord(
            datetime: new DateTimeImmutable('2026-12-13T12:00:00.123456+00:00', new DateTimeZone('UTC')),
            channel: 'routing',
            level: Level::Warning,
            message: "Evil\r\nFAKE LINE \x1b[31mRED\x1b[0m\x07",
            context: ['path' => "/admin\nINJECTED"],
            extra: ['correlation_id' => "corr-1\r\n2"],
        );

        $line = $formatter->format($record);

        // Strictly single line ending with one trailing LF
        self::assertSame(1, substr_count($line, "\n"));
        self::assertStringNotContainsString("\r", $line);
        self::assertStringNotContainsString("\x1b", $line);
        self::assertStringNotContainsString("\x07", $line);
        self::assertStringContainsString('Evil\r\nFAKE LINE RED', $line);
        self::assertStringContainsString('[corr=corr-1\r\n2]', $line);

        $batch = $formatter->formatBatch([$record, $record]);
        self::assertSame(2, substr_count($batch, "\n"));
    }
}
