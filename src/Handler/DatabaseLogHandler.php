<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Handler;

use DateTimeZone;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LoggingRuntimeSettings;
use PhrameCms\Logging\Formatter\CanonicalJsonLineFormatter;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use Psr\Clock\ClockInterface;
use stdClass;
use Throwable;

final class DatabaseLogHandler extends AbstractProcessingHandler
{
    public const int DEFAULT_PRUNE_INTERVAL = 100;

    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    private bool $writing = false;
    private bool $tripped = false;

    public function __construct(
        private readonly ConnectionInterface $connection,
        int|string|Level $level = Level::Warning,
        bool $bubble = true,
        private readonly int $maxRows = LoggingConfig::DEFAULT_DB_MAX_ROWS,
        private readonly int $retentionDays = LoggingRuntimeSettings::DEFAULT_DB_RETENTION_DAYS,
        private readonly int $pruneInterval = self::DEFAULT_PRUNE_INTERVAL,
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly FallbackStreamWriter $fallback = new FallbackStreamWriter(),
    ) {
        parent::__construct($level, $bubble);
    }

    public function isTripped(): bool
    {
        return $this->tripped;
    }

    public function pruneNow(): int
    {
        $deleted = 0;

        $cutoffDate = $this->clock->now()
            ->setTimezone(new DateTimeZone('UTC'))
            ->modify(sprintf('-%d days', max(1, $this->retentionDays)))
            ->format('Y-m-d\TH:i:s.uP');

        $deleted += $this->connection->query()
            ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
            ->where('occurred_at', '<', $cutoffDate)
            ->delete();

        $total = $this->connection->query()
            ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
            ->count();

        if ($total > $this->maxRows) {
            $boundary = $this->connection->query()
                ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
                ->select('seq')
                ->orderBy('seq', 'DESC')
                ->offset($this->maxRows - 1)
                ->limit(1)
                ->first();

            if ($boundary !== null && isset($boundary['seq']) && is_numeric($boundary['seq'])) {
                $cutoffSeq = (int) $boundary['seq'];
                $deleted += $this->connection->query()
                    ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
                    ->where('seq', '<', $cutoffSeq)
                    ->delete();
            }
        }

        return $deleted;
    }

    protected function write(LogRecord $record): void
    {
        if ($this->tripped || $this->writing) {
            return;
        }

        $this->writing = true;

        try {
            $extra = $record->extra;
            $correlationId = self::extractString($extra, 'correlation_id');
            $transport = self::extractString($extra, 'transport');
            $actorId = self::extractString($extra, 'actor_id');
            $actorType = self::extractString($extra, 'actor_type');
            $operation = self::extractString($extra, 'operation');

            $message = $record->message;
            if (strlen($message) > CanonicalJsonLineFormatter::MAX_MESSAGE_BYTES) {
                $message = mb_strcut($message, 0, CanonicalJsonLineFormatter::MAX_MESSAGE_BYTES, 'UTF-8');
                $extra['_truncated'] = true;
            }

            $contextJson = json_encode($record->context === [] ? new stdClass() : $record->context, self::JSON_FLAGS);
            if (!is_string($contextJson)) {
                $contextJson = '{}';
            }

            $extraJson = json_encode($extra === [] ? new stdClass() : $extra, self::JSON_FLAGS);
            if (!is_string($extraJson)) {
                $extraJson = '{}';
            }

            $this->connection->query()
                ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
                ->insert([
                    'id' => self::generateUuidV4(),
                    'occurred_at' => $record->datetime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
                    'level' => strtolower($record->level->name),
                    'level_rank' => $record->level->value,
                    'channel' => $record->channel,
                    'message' => $message,
                    'correlation_id' => $correlationId,
                    'transport' => $transport,
                    'actor_id' => $actorId,
                    'actor_type' => $actorType,
                    'operation' => $operation,
                    'context_json' => $contextJson,
                    'extra_json' => $extraJson,
                ]);

            if ($this->pruneInterval > 0 && random_int(1, $this->pruneInterval) === 1) {
                $this->pruneNow();
            }
        } catch (Throwable $e) {
            $this->tripped = true;
            $this->fallback->warn(sprintf(
                'DatabaseLogHandler failed (%s: %s); disabling DB sink for remaining requests in this process.',
                $e::class,
                $e->getMessage(),
            ));
        } finally {
            $this->writing = false;
        }
    }

    /**
     * @param array<array-key, mixed> $extra
     */
    private static function extractString(array &$extra, string $key): ?string
    {
        $val = $extra[$key] ?? null;
        unset($extra[$key]);

        return is_string($val) && $val !== '' ? $val : null;
    }

    private static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
