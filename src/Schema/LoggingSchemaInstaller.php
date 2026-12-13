<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Schema;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;
use PhrameCms\Logging\LoggingModule;

final class LoggingSchemaInstaller implements SchemaInstallerInterface
{
    public const string TABLE_LOG_ENTRIES = 'phrame_log_entries';

    private readonly SchemaBuilderInterface $schema;

    public function __construct(
        ConnectionInterface $connection,
        ?SchemaBuilderInterface $schema = null,
    ) {
        $this->schema = $schema ?? $connection->schema();
    }

    public function name(): string
    {
        return LoggingModule::NAME;
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        return [
            self::TABLE_LOG_ENTRIES,
        ];
    }

    /**
     * @throws SchemaException
     */
    public function isInstalled(): bool
    {
        return $this->schema->hasTable(self::TABLE_LOG_ENTRIES);
    }

    /**
     * @throws SchemaException
     */
    public function install(): void
    {
        if ($this->schema->hasTable(self::TABLE_LOG_ENTRIES)) {
            return;
        }

        $this->schema->createTable(self::TABLE_LOG_ENTRIES, static function (TableBlueprint $table): void {
            $table->column('seq', ColumnType::Integer, autoIncrement: true);
            $table->column('id', ColumnType::String, length: 64);
            $table->column('occurred_at', ColumnType::String, length: 64);
            $table->column('level', ColumnType::String, length: 16);
            $table->column('level_rank', ColumnType::Integer);
            $table->column('channel', ColumnType::String, length: 64);
            $table->column('message', ColumnType::Text);
            $table->column('correlation_id', ColumnType::String, nullable: true, length: 191);
            $table->column('transport', ColumnType::String, nullable: true, length: 32);
            $table->column('actor_id', ColumnType::String, nullable: true, length: 191);
            $table->column('actor_type', ColumnType::String, nullable: true, length: 32);
            $table->column('operation', ColumnType::String, nullable: true, length: 191);
            $table->column('context_json', ColumnType::Text);
            $table->column('extra_json', ColumnType::Text);

            $table->primaryKey('seq');
            $table->uniqueIndex(['id'], 'uniq_phrame_log_entries_id');
            $table->index(['occurred_at'], 'idx_phrame_log_entries_occurred_at');
            $table->index(['level'], 'idx_phrame_log_entries_level');
            $table->index(['level_rank'], 'idx_phrame_log_entries_level_rank');
            $table->index(['channel'], 'idx_phrame_log_entries_channel');
            $table->index(['correlation_id'], 'idx_phrame_log_entries_correlation_id');
            $table->index(['transport'], 'idx_phrame_log_entries_transport');
            $table->index(['actor_id'], 'idx_phrame_log_entries_actor_id');
            $table->index(['operation'], 'idx_phrame_log_entries_operation');
        });
    }
}
