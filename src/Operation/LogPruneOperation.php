<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Operation;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LoggingRuntimeSettings;
use PhrameCms\Logging\Handler\RotatingJsonlFileHandler;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use Psr\Clock\ClockInterface;
use Throwable;

final readonly class LogPruneOperation implements OperationInterface
{
    public const string NAME = 'log.prune';
    public const string PERMISSION_ADMIN = 'log.admin';

    /** @var (Closure(): ?ConnectionInterface)|null */
    private ?Closure $connectionLoader;

    /**
     * @param (callable(): ?ConnectionInterface)|null $connectionLoader
     */
    public function __construct(
        private LoggingConfig $config,
        private ClockInterface $clock = new SystemClock(),
        ?callable $connectionLoader = null,
        private int $defaultRetentionDays = LoggingRuntimeSettings::DEFAULT_DB_RETENTION_DAYS,
    ) {
        $this->connectionLoader = $connectionLoader !== null ? $connectionLoader(...) : null;
    }

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: self::NAME,
            description: 'Prune expired operational log files and/or database ring-buffer rows beyond retention limits.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'older_than_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365],
                    'max_rows' => [
                        'type' => 'integer',
                        'minimum' => LoggingConfig::MIN_DB_MAX_ROWS,
                        'maximum' => LoggingConfig::MAX_DB_MAX_ROWS,
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['dry_run', 'files_pruned', 'db_rows_pruned', 'pruned_files', 'older_than_days', 'max_rows'],
                'properties' => [
                    'dry_run' => ['type' => 'boolean'],
                    'files_pruned' => ['type' => 'integer'],
                    'db_rows_pruned' => ['type' => 'integer'],
                    'pruned_files' => ['type' => 'array'],
                    'older_than_days' => ['type' => 'integer'],
                    'max_rows' => ['type' => 'integer'],
                ],
            ],
            requiredPermissions: [self::PERMISSION_ADMIN],
            mutatesState: true,
            supportsDryRun: true,
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $olderThanDays = isset($input['older_than_days']) && is_int($input['older_than_days'])
            ? $input['older_than_days']
            : $this->defaultRetentionDays;

        $requestedMaxRows = isset($input['max_rows']) && is_int($input['max_rows'])
            ? $input['max_rows']
            : $this->config->dbMaxRows;
        $effectiveMaxRows = min($requestedMaxRows, $this->config->dbMaxRows);

        $nowUtc = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $cutoffDateTime = $nowUtc->modify(sprintf('-%d days', $olderThanDays));

        $prunedFiles = $this->pruneLogFiles($cutoffDateTime, $context->dryRun);
        $dbRowsPruned = $this->pruneDatabaseRows($cutoffDateTime, $effectiveMaxRows, $context->dryRun);

        return new OperationResult(
            data: [
                'dry_run' => $context->dryRun,
                'files_pruned' => count($prunedFiles),
                'db_rows_pruned' => $dbRowsPruned,
                'pruned_files' => $prunedFiles,
                'older_than_days' => $olderThanDays,
                'max_rows' => $effectiveMaxRows,
            ],
            dryRun: $context->dryRun,
            target: 'logging',
        );
    }

    /**
     * @return list<string>
     */
    private function pruneLogFiles(DateTimeImmutable $cutoffDateTime, bool $dryRun): array
    {
        $logDir = $this->config->logDir;
        if ($logDir === null) {
            return [];
        }

        $normalized = rtrim($logDir, '/\\');
        $dirPath = $normalized !== '' ? $normalized : $logDir;
        if (is_link($dirPath) || !is_dir($dirPath)) {
            return [];
        }

        $verifiedDir = realpath($dirPath);
        if (!is_string($verifiedDir) || !is_dir($verifiedDir)) {
            return [];
        }

        $entries = @scandir($verifiedDir);
        if (!is_array($entries)) {
            return [];
        }

        $cutoffDate = $cutoffDateTime->format('Y-m-d');
        $pruned = [];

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

            // Filename format: phrame-YYYY-MM-DD.jsonl
            $fileDate = substr($entry, 7, 10);
            if ($fileDate >= $cutoffDate) {
                continue;
            }

            if (!$dryRun && !@unlink($realFile)) {
                continue;
            }

            $pruned[] = $entry;
        }

        sort($pruned);

        return $pruned;
    }

    private function pruneDatabaseRows(DateTimeImmutable $cutoffDateTime, int $maxRows, bool $dryRun): int
    {
        if ($this->connectionLoader === null) {
            return 0;
        }

        try {
            $connection = ($this->connectionLoader)();
        } catch (Throwable) {
            return 0;
        }

        if ($connection === null) {
            return 0;
        }

        try {
            if (!$connection->schema()->hasTable(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)) {
                return 0;
            }
        } catch (Throwable) {
            return 0;
        }

        $cutoffIso = $cutoffDateTime->format('Y-m-d\TH:i:s.uP');

        if ($dryRun) {
            $expiredCount = $connection->query()
                ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
                ->where('occurred_at', '<', $cutoffIso)
                ->count();

            $remainingCount = $connection->query()
                ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
                ->where('occurred_at', '>=', $cutoffIso)
                ->count();

            $excessCount = max(0, $remainingCount - $maxRows);

            return $expiredCount + $excessCount;
        }

        $deleted = $connection->query()
            ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
            ->where('occurred_at', '<', $cutoffIso)
            ->delete();

        $total = $connection->query()
            ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
            ->count();

        if ($total > $maxRows) {
            $boundary = $connection->query()
                ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
                ->select('seq')
                ->orderBy('seq', 'DESC')
                ->offset($maxRows - 1)
                ->limit(1)
                ->first();

            if ($boundary !== null && isset($boundary['seq']) && is_numeric($boundary['seq'])) {
                $deleted += $connection->query()
                    ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
                    ->where('seq', '<', (int) $boundary['seq'])
                    ->delete();
            }
        }

        return $deleted;
    }
}
