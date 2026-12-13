<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Config;

use Monolog\Level;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;

final readonly class LoggingRuntimeSettings
{
    public const int DEFAULT_SLOW_QUERY_THRESHOLD_MS = 200;
    public const int DEFAULT_DB_RETENTION_DAYS = 14;

    /**
     * @param array<string, Level> $channelLevels
     */
    public function __construct(
        public array $channelLevels = [],
        public int $slowQueryThresholdMs = self::DEFAULT_SLOW_QUERY_THRESHOLD_MS,
        public bool $logHttp4xx = false,
        public int $dbRetentionDays = self::DEFAULT_DB_RETENTION_DAYS,
        public int $dbMaxRows = LoggingConfig::DEFAULT_DB_MAX_ROWS,
    ) {}

    public static function fromBaseConfig(LoggingConfig $baseConfig): self
    {
        return new self(
            channelLevels: [],
            slowQueryThresholdMs: self::DEFAULT_SLOW_QUERY_THRESHOLD_MS,
            logHttp4xx: false,
            dbRetentionDays: self::DEFAULT_DB_RETENTION_DAYS,
            dbMaxRows: $baseConfig->dbMaxRows,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, LoggingConfig $baseConfig): self
    {
        $channelLevels = [];
        if (isset($data['channel_levels']) && is_array($data['channel_levels'])) {
            foreach ($data['channel_levels'] as $channel => $rawLevel) {
                if (!is_string($channel) || !is_string($rawLevel)) {
                    continue;
                }

                if (preg_match(LoggerChannelFactoryInterface::CHANNEL_NAME_PATTERN, $channel) !== 1) {
                    continue;
                }

                try {
                    $channelLevels[$channel] = LoggingConfig::parseLevel($rawLevel);
                } catch (\InvalidArgumentException) {
                    continue;
                }
            }
        }

        $slowQueryThresholdMs = self::DEFAULT_SLOW_QUERY_THRESHOLD_MS;
        if (isset($data['slow_query_threshold_ms']) && is_int($data['slow_query_threshold_ms'])) {
            $slowQueryThresholdMs = max(0, min(60_000, $data['slow_query_threshold_ms']));
        }

        $logHttp4xx = isset($data['log_http_4xx']) && is_bool($data['log_http_4xx'])
            ? $data['log_http_4xx']
            : false;

        $dbRetentionDays = self::DEFAULT_DB_RETENTION_DAYS;
        if (isset($data['db_retention_days']) && is_int($data['db_retention_days'])) {
            $dbRetentionDays = max(1, min(365, $data['db_retention_days']));
        }

        $dbMaxRows = $baseConfig->dbMaxRows;
        if (isset($data['db_max_rows']) && is_int($data['db_max_rows'])) {
            $clamped = max(LoggingConfig::MIN_DB_MAX_ROWS, min(LoggingConfig::MAX_DB_MAX_ROWS, $data['db_max_rows']));
            $dbMaxRows = min($clamped, $baseConfig->dbMaxRows);
        }

        return new self(
            channelLevels: $channelLevels,
            slowQueryThresholdMs: $slowQueryThresholdMs,
            logHttp4xx: $logHttp4xx,
            dbRetentionDays: $dbRetentionDays,
            dbMaxRows: $dbMaxRows,
        );
    }

    public function levelForChannel(string $channel, Level $fallback): Level
    {
        return $this->channelLevels[$channel] ?? $fallback;
    }
}
