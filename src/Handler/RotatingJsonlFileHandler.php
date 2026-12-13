<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Handler;

use DateTimeZone;
use Monolog\Formatter\FormatterInterface;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Formatter\CanonicalJsonLineFormatter;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Throwable;

final class RotatingJsonlFileHandler extends AbstractProcessingHandler
{
    public const string FILENAME_PATTERN = '/\Aphrame-\d{4}-\d{2}-\d{2}\.jsonl\z/';
    public const int DIRECTORY_MODE = 0o750;
    public const int FILE_MODE = 0o640;

    private bool $tripped = false;
    private ?string $lastRotatedDate = null;

    public function __construct(
        private readonly string $logDir,
        private readonly int $maxFiles = LoggingConfig::DEFAULT_MAX_FILES,
        int|string|Level $level = Level::Debug,
        bool $bubble = true,
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly FallbackStreamWriter $fallback = new FallbackStreamWriter(),
    ) {
        parent::__construct($level, $bubble);
    }

    public function isTripped(): bool
    {
        return $this->tripped;
    }

    public function currentFilePath(): string
    {
        $date = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');

        return rtrim($this->logDir, '/\\') . '/phrame-' . $date . '.jsonl';
    }

    protected function getDefaultFormatter(): FormatterInterface
    {
        return new CanonicalJsonLineFormatter();
    }

    protected function write(LogRecord $record): void
    {
        if ($this->tripped) {
            return;
        }

        try {
            $this->ensureDirectory();

            $date = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
            $path = rtrim($this->logDir, '/\\') . '/phrame-' . $date . '.jsonl';

            if (is_link($path)) {
                throw new RuntimeException(sprintf('Refusing to write log entry to symlink "%s".', $path));
            }

            $isNewFile = !file_exists($path);
            $formatted = is_string($record->formatted) ? $record->formatted : $this->getFormatter()->format($record);
            if (!is_string($formatted)) {
                throw new RuntimeException('Formatted log payload must be a string.');
            }

            $bytes = @file_put_contents($path, $formatted, FILE_APPEND | LOCK_EX);
            if ($bytes === false) {
                throw new RuntimeException(sprintf('Failed to append log entry to "%s".', $path));
            }

            if ($isNewFile) {
                @chmod($path, self::FILE_MODE);
            }

            if ($this->lastRotatedDate !== $date) {
                $this->pruneOldFiles();
                $this->lastRotatedDate = $date;
            }
        } catch (Throwable $e) {
            $this->tripped = true;
            $this->fallback->warn(sprintf(
                'RotatingJsonlFileHandler failed for "%s" (%s: %s); falling back to stderr.',
                $this->logDir,
                $e::class,
                $e->getMessage(),
            ));
        }
    }

    private function ensureDirectory(): void
    {
        if (is_link($this->logDir)) {
            throw new RuntimeException(sprintf('Refusing to use symlinked log directory "%s".', $this->logDir));
        }

        if (is_dir($this->logDir)) {
            return;
        }

        if (!@mkdir($this->logDir, self::DIRECTORY_MODE, true) && !is_dir($this->logDir)) {
            throw new RuntimeException(sprintf('Unable to create log directory "%s".', $this->logDir));
        }
    }

    private function pruneOldFiles(): void
    {
        $entries = @scandir($this->logDir);
        if (!is_array($entries)) {
            return;
        }

        $matching = [];
        foreach ($entries as $entry) {
            if (preg_match(self::FILENAME_PATTERN, $entry) !== 1) {
                continue;
            }

            $fullPath = rtrim($this->logDir, '/\\') . '/' . $entry;
            if (is_link($fullPath) || !is_file($fullPath)) {
                continue;
            }

            $matching[] = $entry;
        }

        sort($matching);
        $excess = count($matching) - $this->maxFiles;
        if ($excess <= 0) {
            return;
        }

        foreach (array_slice($matching, 0, $excess) as $stale) {
            @unlink(rtrim($this->logDir, '/\\') . '/' . $stale);
        }
    }
}
