<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Operation;

use DateTimeImmutable;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Contract\LogReaderInterface;
use PhrameCms\Logging\Model\LogEntry;
use PhrameCms\Logging\Model\LogQuery;
use Throwable;

final readonly class LogListOperation implements OperationInterface
{
    public const string NAME = 'log.list';
    public const string PERMISSION_READ = 'log.read';

    /** @var list<string|null> */
    private const array LEVEL_ENUM = [
        'debug',
        'info',
        'notice',
        'warning',
        'error',
        'critical',
        'alert',
        'emergency',
        null,
    ];

    /** @var list<string|null> */
    private const array TRANSPORT_ENUM = [
        'http',
        'mcp',
        'cli',
        'internal',
        null,
    ];

    public function __construct(
        private LogReaderInterface $reader,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: self::NAME,
            description: 'Query redacted operational system logs with optional server-side filters and offset pagination.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'minimum' => LogQuery::MIN_LIMIT, 'maximum' => LogQuery::MAX_LIMIT],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'level' => ['type' => ['string', 'null'], 'enum' => self::LEVEL_ENUM],
                    'min_level' => ['type' => ['string', 'null'], 'enum' => self::LEVEL_ENUM],
                    'channel' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 64],
                    'correlation_id' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 191],
                    'transport' => ['type' => ['string', 'null'], 'enum' => self::TRANSPORT_ENUM],
                    'actor_id' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 191],
                    'operation' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 191],
                    'search' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 200],
                    'since' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 64],
                    'until' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 64],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['records', 'count', 'total', 'limit', 'offset', 'source', 'available', 'truncated', 'channels'],
                'properties' => [
                    'records' => ['type' => 'array'],
                    'count' => ['type' => 'integer'],
                    'total' => ['type' => 'integer'],
                    'limit' => ['type' => 'integer'],
                    'offset' => ['type' => 'integer'],
                    'source' => ['type' => 'string'],
                    'available' => ['type' => 'boolean'],
                    'truncated' => ['type' => 'boolean'],
                    'channels' => ['type' => 'array'],
                ],
            ],
            requiredPermissions: [self::PERMISSION_READ],
            mutatesState: false,
            supportsDryRun: false,
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $limit = isset($input['limit']) && is_int($input['limit']) ? $input['limit'] : LogQuery::DEFAULT_LIMIT;
        $offset = isset($input['offset']) && is_int($input['offset']) ? $input['offset'] : 0;

        $levelRaw = self::optionalString($input, 'level');
        $minLevelRaw = self::optionalString($input, 'min_level');

        $query = new LogQuery(
            limit: $limit,
            offset: $offset,
            level: $levelRaw !== null ? LoggingConfig::parseLevel($levelRaw) : null,
            minLevel: $minLevelRaw !== null ? LoggingConfig::parseLevel($minLevelRaw) : null,
            channel: self::optionalString($input, 'channel'),
            correlationId: self::optionalString($input, 'correlation_id'),
            transport: self::optionalString($input, 'transport'),
            actorId: self::optionalString($input, 'actor_id'),
            operation: self::optionalString($input, 'operation'),
            search: self::optionalString($input, 'search'),
            since: self::parseDateTime($input, 'since'),
            until: self::parseDateTime($input, 'until'),
        );

        $result = $this->reader->query($query);
        $records = array_map(static fn(LogEntry $entry): array => $entry->toArray(), $result->records);

        return new OperationResult(
            data: [
                'records' => $records,
                'count' => count($records),
                'total' => $result->total,
                'limit' => $result->limit,
                'offset' => $result->offset,
                'source' => $result->source,
                'available' => $result->available,
                'truncated' => $result->truncated,
                'channels' => $this->reader->channels(),
            ],
            dryRun: false,
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function optionalString(array $input, string $key): ?string
    {
        $value = $input[$key] ?? null;
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function parseDateTime(array $input, string $key): ?DateTimeImmutable
    {
        $raw = self::optionalString($input, $key);
        if ($raw === null) {
            return null;
        }

        try {
            return new DateTimeImmutable($raw);
        } catch (Throwable) {
            $message = sprintf('Invalid ISO-8601 timestamp for "%s": "%s".', $key, $raw);

            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError(path: '/' . $key, message: $message, keyword: 'format'),
                ]),
                $message,
            );
        }
    }
}
