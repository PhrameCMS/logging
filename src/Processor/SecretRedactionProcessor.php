<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Processor;

use BackedEnum;
use DateTimeInterface;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Stringable;
use Throwable;
use UnitEnum;

final readonly class SecretRedactionProcessor implements ProcessorInterface
{
    public const string REDACTED_VALUE = '[REDACTED]';
    public const int MAX_DEPTH = 8;
    public const int MAX_TRACE_FRAMES = 25;

    /** @var list<string> */
    private const array SAFE_KEY_ALLOWLIST = [
        'token_id',
        'tokenid',
        'token_prefix',
        'tokenprefix',
    ];

    /** @var list<string> */
    private const array SENSITIVE_KEY_PATTERNS = [
        'password',
        'passwd',
        'secret',
        'token',
        'api_key',
        'apikey',
        'authorization',
        'cookie',
        'private_key',
        'privatekey',
        'dsn',
        'passphrase',
        'csrf',
        'session_id',
        'sessionid',
        'credit_card',
        'creditcard',
        'bearer',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        $truncated = false;
        $redactedMessage = self::scrubString($record->message);
        $redactedContext = self::redactArray($record->context, 0, $truncated);
        $redactedExtra = self::redactArray($record->extra, 0, $truncated);

        if ($truncated) {
            $redactedExtra['_truncated'] = true;
        }

        return $record->with(
            message: $redactedMessage,
            context: $redactedContext,
            extra: $redactedExtra,
        );
    }

    public static function scrubString(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        // Inline DSN credentials: scheme://[user]:pass@host -> scheme://[user]:[REDACTED]@host
        $scrubbed = preg_replace(
            '/\b([a-z][a-z0-9+.-]*:\/\/[^:@\/\s]*:)([^@\/\s]+)(@)/i',
            '$1' . self::REDACTED_VALUE . '$3',
            $value,
        );
        $value = $scrubbed ?? $value;

        // Bearer tokens / JWTs
        $scrubbed = preg_replace(
            '/\b(Bearer\s+)[A-Za-z0-9._~+\/-]+=*/i',
            '$1' . self::REDACTED_VALUE,
            $value,
        );
        $value = $scrubbed ?? $value;

        // HTTP Basic auth credentials
        $scrubbed = preg_replace(
            '/\b(Basic\s+)[A-Za-z0-9+\/=]+/i',
            '$1' . self::REDACTED_VALUE,
            $value,
        );

        return $scrubbed ?? $value;
    }

    public static function isSensitiveKey(string $key): bool
    {
        $normalized = str_replace('-', '_', strtolower(trim($key)));
        if ($normalized === '' || in_array($normalized, self::SAFE_KEY_ALLOWLIST, true)) {
            return false;
        }

        foreach (self::SENSITIVE_KEY_PATTERNS as $pattern) {
            if (str_contains($normalized, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function redactArray(array $data, int $depth, bool &$truncated): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                $sanitized[$key] = self::REDACTED_VALUE;
                continue;
            }

            $sanitized[$key] = self::redactValue($value, $depth + 1, $truncated);
        }

        return $sanitized;
    }

    private static function redactValue(mixed $value, int $depth, bool &$truncated): mixed
    {
        if (is_string($value)) {
            return self::scrubString($value);
        }

        if ($value instanceof Throwable) {
            return self::normalizeThrowable($value, $depth, $truncated);
        }

        if (is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                $truncated = true;

                return '[MAX_DEPTH]';
            }

            return self::redactArray($value, $depth, $truncated);
        }

        if ($value === null || is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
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
            return self::scrubString((string) $value);
        }

        return sprintf('[object %s]', get_debug_type($value));
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalizeThrowable(Throwable $exception, int $depth, bool &$truncated): array
    {
        $rawTrace = $exception->getTraceAsString();
        $lines = $rawTrace === '' ? [] : explode("\n", $rawTrace);
        if (count($lines) > self::MAX_TRACE_FRAMES) {
            $truncated = true;
        }

        $trace = [];
        foreach (array_slice($lines, 0, self::MAX_TRACE_FRAMES) as $line) {
            $trace[] = self::scrubString($line);
        }

        $normalized = [
            'class' => $exception::class,
            'message' => self::scrubString($exception->getMessage()),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'trace' => $trace,
        ];

        $previous = $exception->getPrevious();
        if ($previous !== null) {
            if ($depth < self::MAX_DEPTH) {
                $normalized['previous'] = self::normalizeThrowable($previous, $depth + 1, $truncated);
            } else {
                $truncated = true;
            }
        }

        return $normalized;
    }
}
