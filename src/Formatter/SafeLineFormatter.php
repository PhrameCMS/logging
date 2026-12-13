<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Formatter;

use DateTimeZone;
use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;

final readonly class SafeLineFormatter implements FormatterInterface
{
    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    public function format(LogRecord $record): string
    {
        $timestamp = $record->datetime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
        $channel = self::sanitize($record->channel);
        $level = strtoupper($record->level->name);
        $message = self::sanitize($record->message);

        $correlationId = $record->extra['correlation_id'] ?? null;
        $corrSegment = is_string($correlationId) && $correlationId !== ''
            ? ' [corr=' . self::sanitize($correlationId) . ']'
            : '';

        $contextSegment = '';
        if ($record->context !== []) {
            $encoded = json_encode($record->context, self::JSON_FLAGS);
            if (is_string($encoded)) {
                $contextSegment = ' ' . self::sanitize($encoded);
            }
        }

        return sprintf('[%s] %s.%s: %s%s%s', $timestamp, $channel, $level, $message, $corrSegment, $contextSegment) . "\n";
    }

    /**
     * @param array<LogRecord> $records
     */
    public function formatBatch(array $records): string
    {
        $output = '';
        foreach ($records as $record) {
            $output .= $this->format($record);
        }

        return $output;
    }

    public static function sanitize(string $value): string
    {
        // Strip ANSI escape sequences (CSI and 2-byte ESC sequences)
        $cleaned = preg_replace('/\x1b\[[0-9;?]*[ -\/]*[@-~]|\x1b[@-Z\\\\\-_]/', '', $value);
        $value = $cleaned ?? $value;

        // Escape CR and LF to neutralize CRLF log forging
        $value = str_replace(["\r", "\n"], ['\r', '\n'], $value);

        // Strip remaining ASCII control characters
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);

        return $cleaned ?? $value;
    }
}
