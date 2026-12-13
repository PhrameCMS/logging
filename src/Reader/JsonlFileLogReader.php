<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Reader;

use PhrameCms\Logging\Contract\LogReaderInterface;
use PhrameCms\Logging\Handler\RotatingJsonlFileHandler;
use PhrameCms\Logging\Model\LogEntry;
use PhrameCms\Logging\Model\LogQuery;
use PhrameCms\Logging\Model\LogQueryResult;

final readonly class JsonlFileLogReader implements LogReaderInterface
{
    public const int MAX_SCANNED_LINES = 20_000;
    public const int CHUNK_BYTES = 65_536;

    /** @var list<string> */
    public const array STANDARD_CHANNELS = [
        'admin',
        'api',
        'app',
        'cli',
        'config',
        'core',
        'database',
        'entity',
        'mcp',
        'php',
        'routing',
        'user',
    ];

    public function __construct(
        private string $logDir,
        private int $maxScannedLines = self::MAX_SCANNED_LINES,
    ) {}

    public function isAvailable(): bool
    {
        return $this->resolveVerifiedLogDir() !== null;
    }

    public function source(): string
    {
        return self::SOURCE_FILE;
    }

    public function query(LogQuery $query): LogQueryResult
    {
        $verifiedDir = $this->resolveVerifiedLogDir();
        if ($verifiedDir === null) {
            return new LogQueryResult(
                records: [],
                total: 0,
                limit: $query->limit,
                offset: $query->offset,
                source: self::SOURCE_FILE,
                available: false,
                truncated: false,
            );
        }

        $files = $this->discoverLogFiles($verifiedDir);
        $records = [];
        $totalMatched = 0;
        $scannedLines = 0;
        $truncated = false;

        foreach ($files as $filePath) {
            foreach ($this->readLinesBackward($filePath) as $rawLine) {
                $trimmed = trim($rawLine);
                if ($trimmed === '') {
                    continue;
                }

                if ($scannedLines >= $this->maxScannedLines) {
                    $truncated = true;
                    break 2;
                }

                ++$scannedLines;

                $entry = self::decodeLine($trimmed);
                if ($entry === null) {
                    continue;
                }

                if (!$query->matchesEntry($entry)) {
                    continue;
                }

                if ($totalMatched >= $query->offset && count($records) < $query->limit) {
                    $records[] = $entry;
                }

                ++$totalMatched;
            }
        }

        return new LogQueryResult(
            records: $records,
            total: $totalMatched,
            limit: $query->limit,
            offset: $query->offset,
            source: self::SOURCE_FILE,
            available: true,
            truncated: $truncated,
        );
    }

    public function channels(): array
    {
        $channels = [];
        foreach (self::STANDARD_CHANNELS as $channel) {
            $channels[$channel] = true;
        }

        $verifiedDir = $this->resolveVerifiedLogDir();
        if ($verifiedDir !== null) {
            $scanned = 0;
            foreach ($this->discoverLogFiles($verifiedDir) as $filePath) {
                foreach ($this->readLinesBackward($filePath) as $rawLine) {
                    $trimmed = trim($rawLine);
                    if ($trimmed === '') {
                        continue;
                    }

                    if ($scanned >= $this->maxScannedLines) {
                        break 2;
                    }
                    ++$scanned;

                    $entry = self::decodeLine($trimmed);
                    if ($entry !== null && $entry->channel !== '') {
                        $channels[$entry->channel] = true;
                    }
                }
            }
        }

        $list = array_keys($channels);
        sort($list);

        return $list;
    }

    private function resolveVerifiedLogDir(): ?string
    {
        $normalized = rtrim($this->logDir, '/\\');
        $path = $normalized !== '' ? $normalized : $this->logDir;

        if (is_link($path) || !is_dir($path)) {
            return null;
        }

        $real = realpath($path);

        return is_string($real) && is_dir($real) ? $real : null;
    }

    /**
     * @return list<string>
     */
    private function discoverLogFiles(string $verifiedDir): array
    {
        $entries = @scandir($verifiedDir);
        if (!is_array($entries)) {
            return [];
        }

        $matchedNames = [];
        foreach ($entries as $entry) {
            if (preg_match(RotatingJsonlFileHandler::FILENAME_PATTERN, $entry) !== 1) {
                continue;
            }

            $candidate = $verifiedDir . DIRECTORY_SEPARATOR . $entry;
            if (is_link($candidate) || !is_file($candidate)) {
                continue;
            }

            $realFile = realpath($candidate);
            if ($realFile === false || !str_starts_with($realFile, $verifiedDir . DIRECTORY_SEPARATOR)) {
                continue;
            }

            $matchedNames[] = $entry;
        }

        // Reverse chronological order (newest date first)
        rsort($matchedNames);

        return array_map(
            static fn(string $name): string => $verifiedDir . DIRECTORY_SEPARATOR . $name,
            $matchedNames,
        );
    }

    /**
     * Streams lines from the end of a file backward in bounded CHUNK_BYTES blocks.
     *
     * @return iterable<string>
     */
    private function readLinesBackward(string $filePath): iterable
    {
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return;
        }

        try {
            if (fseek($handle, 0, SEEK_END) !== 0) {
                return;
            }

            $position = ftell($handle);
            if ($position === false || $position <= 0) {
                return;
            }

            $buffer = '';

            while ($position > 0) {
                $readSize = min(self::CHUNK_BYTES, $position);
                $position -= $readSize;

                if (fseek($handle, $position, SEEK_SET) !== 0) {
                    break;
                }

                $chunk = fread($handle, $readSize);
                if (!is_string($chunk) || $chunk === '') {
                    break;
                }

                $buffer = $chunk . $buffer;
                $lines = explode("\n", $buffer);

                // Retain the first partial segment for prepending the next earlier chunk
                $buffer = array_shift($lines);

                for ($i = count($lines) - 1; $i >= 0; --$i) {
                    yield $lines[$i];
                }
            }

            if ($buffer !== '') {
                yield $buffer;
            }
        } finally {
            fclose($handle);
        }
    }

    private static function decodeLine(string $line): ?LogEntry
    {
        try {
            $decoded = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        $timestamp = $decoded['timestamp'] ?? null;
        $level = $decoded['level'] ?? null;
        $channel = $decoded['channel'] ?? null;
        $message = $decoded['message'] ?? null;

        if (!is_string($timestamp) || !is_string($level) || !is_string($channel) || !is_string($message)) {
            return null;
        }

        $context = isset($decoded['context']) && is_array($decoded['context']) ? self::normalizeStringKeyMap($decoded['context']) : [];
        $extra = isset($decoded['extra']) && is_array($decoded['extra']) ? self::normalizeStringKeyMap($decoded['extra']) : [];

        return new LogEntry(
            timestamp: $timestamp,
            level: strtolower($level),
            channel: $channel,
            message: $message,
            correlationId: is_string($decoded['correlation_id'] ?? null) ? $decoded['correlation_id'] : null,
            transport: is_string($decoded['transport'] ?? null) ? $decoded['transport'] : null,
            actorId: is_string($decoded['actor_id'] ?? null) ? $decoded['actor_id'] : null,
            actorType: is_string($decoded['actor_type'] ?? null) ? $decoded['actor_type'] : null,
            operation: is_string($decoded['operation'] ?? null) ? $decoded['operation'] : null,
            context: $context,
            extra: $extra,
            id: is_string($decoded['id'] ?? null) ? $decoded['id'] : null,
        );
    }

    /**
     * @param array<array-key, mixed> $map
     * @return array<string, mixed>
     */
    private static function normalizeStringKeyMap(array $map): array
    {
        $normalized = [];
        foreach ($map as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }
}
