<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Formatter;

use BackedEnum;
use DateTimeInterface;
use DateTimeZone;
use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;
use stdClass;
use Stringable;
use Throwable;
use UnitEnum;

final readonly class CanonicalJsonLineFormatter implements FormatterInterface
{
    public const int MAX_MESSAGE_BYTES = 8_192;
    public const int MAX_ENTRY_BYTES = 32_768;
    public const int MAX_DEPTH = 8;
    public const int MAX_TRACE_FRAMES = 25;

    /** @var list<string> */
    private const array PROMOTED_KEYS = [
        'correlation_id',
        'transport',
        'actor_id',
        'actor_type',
        'operation',
    ];

    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    public function format(LogRecord $record): string
    {
        $truncated = false;

        $message = $record->message;
        if (strlen($message) > self::MAX_MESSAGE_BYTES) {
            $message = mb_strcut($message, 0, self::MAX_MESSAGE_BYTES, 'UTF-8');
            $truncated = true;
        }

        $extra = $record->extra;
        $promoted = [];
        foreach (self::PROMOTED_KEYS as $key) {
            $val = $extra[$key] ?? null;
            $promoted[$key] = is_string($val) && $val !== '' ? $val : null;
            unset($extra[$key]);
        }

        $normalizedContext = $this->normalizeArray($record->context, 0, $truncated);
        $normalizedExtra = $this->normalizeArray($extra, 0, $truncated);

        if ($truncated) {
            $normalizedExtra['_truncated'] = true;
        }

        $payload = [
            'timestamp' => $record->datetime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
            'level' => strtolower($record->level->name),
            'channel' => $record->channel,
            'message' => $message,
            'correlation_id' => $promoted['correlation_id'],
            'transport' => $promoted['transport'],
            'actor_id' => $promoted['actor_id'],
            'actor_type' => $promoted['actor_type'],
            'operation' => $promoted['operation'],
            'context' => $normalizedContext === [] ? new stdClass() : $normalizedContext,
            'extra' => $normalizedExtra === [] ? new stdClass() : $normalizedExtra,
        ];

        $encoded = self::encodeLine($payload);
        if (strlen($encoded) <= self::MAX_ENTRY_BYTES) {
            return $encoded;
        }

        // Progressive truncation to stay strictly within MAX_ENTRY_BYTES
        $payload['context'] = new stdClass();
        $payload['extra'] = ['_truncated' => true];
        $encoded = self::encodeLine($payload);

        if (strlen($encoded) <= self::MAX_ENTRY_BYTES) {
            return $encoded;
        }

        $excess = strlen($encoded) - self::MAX_ENTRY_BYTES;
        $targetMessageLen = max(0, strlen($message) - $excess - 16);
        $payload['message'] = mb_strcut($message, 0, $targetMessageLen, 'UTF-8');

        return self::encodeLine($payload);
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

    /**
     * @param array<string, mixed> $payload
     */
    private static function encodeLine(array $payload): string
    {
        $json = json_encode($payload, self::JSON_FLAGS);
        if (!is_string($json)) {
            $json = '{"level":"error","message":"Failed to JSON-encode log record.","extra":{"_truncated":true}}';
        }

        return $json . "\n";
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function normalizeArray(array $data, int $depth, bool &$truncated): array
    {
        $normalized = [];
        foreach ($data as $key => $value) {
            $normalized[$key] = $this->normalizeValue($value, $depth + 1, $truncated);
        }

        return $normalized;
    }

    private function normalizeValue(mixed $value, int $depth, bool &$truncated): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            return $value;
        }

        if (is_float($value)) {
            if (is_finite($value)) {
                return $value;
            }

            return is_nan($value) ? 'NAN' : ($value > 0.0 ? 'INF' : '-INF');
        }

        if (is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                $truncated = true;

                return '[MAX_DEPTH]';
            }

            return $this->normalizeArray($value, $depth, $truncated);
        }

        if ($value instanceof Throwable) {
            $lines = $value->getTraceAsString() === '' ? [] : explode("\n", $value->getTraceAsString());
            if (count($lines) > self::MAX_TRACE_FRAMES) {
                $truncated = true;
            }

            return [
                'class' => $value::class,
                'message' => $value->getMessage(),
                'file' => $value->getFile(),
                'line' => $value->getLine(),
                'trace' => array_slice($lines, 0, self::MAX_TRACE_FRAMES),
            ];
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        return sprintf('[object %s]', get_debug_type($value));
    }
}
