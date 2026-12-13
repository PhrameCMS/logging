<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Config;

use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;

final readonly class LoggingSettingsSchemaProvider implements ConfigSchemaProviderInterface
{
    public const string CONFIG_NAME = 'logging.settings';

    public function prefix(): string
    {
        return self::CONFIG_NAME;
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'channel_levels' => [
                    'type' => 'object',
                    'description' => 'Per-channel PSR-3 minimum severity overrides (e.g. {"entity": "debug", "routing": "warning"}).',
                    'additionalProperties' => [
                        'type' => 'string',
                        'enum' => ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'],
                    ],
                ],
                'slow_query_threshold_ms' => [
                    'type' => 'integer',
                    'minimum' => 0,
                    'maximum' => 60000,
                    'description' => 'Threshold in milliseconds above which database queries log a warning on the database channel (0 disables).',
                ],
                'log_http_4xx' => [
                    'type' => 'boolean',
                    'description' => 'When true, logs HTTP 4xx responses on the routing channel at info level.',
                ],
                'db_retention_days' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 365,
                    'description' => 'Maximum age in days for rows retained in phrame_log_entries when the db sink is enabled.',
                ],
                'db_max_rows' => [
                    'type' => 'integer',
                    'minimum' => LoggingConfig::MIN_DB_MAX_ROWS,
                    'maximum' => LoggingConfig::MAX_DB_MAX_ROWS,
                    'description' => 'Optional runtime row cap for phrame_log_entries; clamped to never exceed PHRAME_LOG_DB_MAX_ROWS.',
                ],
            ],
            'additionalProperties' => false,
        ];
    }
}
