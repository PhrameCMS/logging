<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Bridge\Admin;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Logging\Model\LogQuery;
use PhrameCms\Logging\Operation\LogListOperation;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\User\Http\HttpRequestContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;
use Throwable;

final readonly class LogAdminController
{
    /** @var list<string> */
    private const array ALLOWED_LEVELS = [
        'debug',
        'info',
        'notice',
        'warning',
        'error',
        'critical',
        'alert',
        'emergency',
    ];

    /** @var list<string> */
    private const array ALLOWED_TRANSPORTS = [
        'http',
        'mcp',
        'cli',
        'internal',
    ];

    private const int JSON_PRETTY_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    private const string ISO_DATE_PREFIX_PATTERN = '/\A\d{4}-\d{2}-\d{2}/';

    public function __construct(
        private OperationBus $operationBus,
        private AdminResponderInterface $responder,
        private ?PolicyEnforcerInterface $policyEnforcer = null,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $context = HttpRequestContext::fromRequest($request, 'admin-logs-index')->toExecutionContext();
        $query = $request->getQueryParams();

        $minLevel = self::normalizeEnum($query['min_level'] ?? null, self::ALLOWED_LEVELS);
        $channel = RequestHelper::stringParam($query, 'channel');
        $transport = self::normalizeEnum($query['transport'] ?? null, self::ALLOWED_TRANSPORTS);
        $correlationId = RequestHelper::stringParam($query, 'correlation_id');
        $search = RequestHelper::stringParam($query, 'search');
        $limit = self::normalizeLimit($query['limit'] ?? null);
        $offset = self::normalizeOffset($query['offset'] ?? null);

        $input = [
            'limit' => $limit,
            'offset' => $offset,
        ];

        if ($minLevel !== '') {
            $input['min_level'] = $minLevel;
        }
        if ($channel !== '') {
            $input['channel'] = $channel;
        }
        if ($transport !== '') {
            $input['transport'] = $transport;
        }
        if ($correlationId !== '') {
            $input['correlation_id'] = $correlationId;
        }
        if ($search !== '') {
            $input['search'] = $search;
        }

        $formErrors = [];
        $records = [];
        $total = 0;
        $source = 'none';
        $available = false;
        $truncated = false;
        $channels = [];
        $status = 200;

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: LogListOperation::NAME,
                input: $input,
                context: $context,
            ));

            $data = $result->data;
            $rawRecords = is_array($data['records'] ?? null) ? $data['records'] : [];
            $records = self::formatRecordsForView($rawRecords);
            $total = is_int($data['total'] ?? null) ? $data['total'] : count($records);
            $source = is_string($data['source'] ?? null) ? $data['source'] : 'none';
            $available = (bool) ($data['available'] ?? false);
            $truncated = (bool) ($data['truncated'] ?? false);
            $channels = is_array($data['channels'] ?? null) ? $data['channels'] : [];
        } catch (AuthorizationException) {
            return $this->responder->forbidden(
                request: $request,
                message: 'You do not have permission to view operational system logs (requires log.read).',
            );
        } catch (ValidationException $e) {
            $status = 422;
            foreach ($e->validationResult()->errors as $error) {
                $formErrors[] = $error->message;
            }
            if ($formErrors === []) {
                $formErrors[] = $e->getMessage();
            }
        }

        $filters = [
            'min_level' => $minLevel,
            'channel' => $channel,
            'transport' => $transport,
            'correlation_id' => $correlationId,
            'search' => $search,
            'limit' => $limit,
            'offset' => $offset,
        ];

        $hasPrev = $offset > 0;
        $prevOffset = max(0, $offset - $limit);
        $hasNext = ($offset + count($records)) < $total;
        $nextOffset = $offset + $limit;

        return $this->responder->renderPage(
            request: $request,
            template: '@logging/logs/index.html.twig',
            pageTitle: 'System Logs',
            context: [
                'records' => $records,
                'record_count' => count($records),
                'total_count' => $total,
                'source' => $source,
                'available' => $available,
                'truncated' => $truncated,
                'channels' => $channels,
                'levels' => self::ALLOWED_LEVELS,
                'transports' => self::ALLOWED_TRANSPORTS,
                'filters' => $filters,
                'form_errors' => $formErrors,
                'can_view_audit' => $this->canViewAudit($context->actor),
                'prev_url' => $hasPrev ? self::buildPageUrl($filters, $prevOffset) : null,
                'next_url' => $hasNext ? self::buildPageUrl($filters, $nextOffset) : null,
            ],
            breadcrumbs: [
                ['label' => 'Dashboard', 'href' => '/admin'],
                ['label' => 'System Logs', 'href' => null],
            ],
            status: $status,
        );
    }

    private function canViewAudit(ActorInterface $actor): bool
    {
        if ($this->policyEnforcer === null) {
            return false;
        }

        try {
            $this->policyEnforcer->assertAllowed($actor, 'audit.list', ['audit.read']);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /**
     * @param array<array-key, mixed> $rawRecords
     * @return list<array<string, mixed>>
     */
    private static function formatRecordsForView(array $rawRecords): array
    {
        $formatted = [];
        foreach ($rawRecords as $raw) {
            if (!is_array($raw)) {
                continue;
            }

            $contextPayload = $raw['context'] ?? null;
            $extraPayload = $raw['extra'] ?? null;

            $contextPretty = self::encodePrettyIfNonEmpty($contextPayload);
            $extraPretty = self::encodePrettyIfNonEmpty($extraPayload);

            $correlationId = is_string($raw['correlation_id'] ?? null) && $raw['correlation_id'] !== ''
                ? $raw['correlation_id']
                : null;

            $timestamp = is_string($raw['timestamp'] ?? null) ? trim($raw['timestamp']) : '';

            $formatted[] = [
                'timestamp' => $timestamp,
                'timestamp_display' => self::formatDisplayTimestamp($timestamp),
                'level' => is_string($raw['level'] ?? null) ? strtolower($raw['level']) : 'info',
                'channel' => is_string($raw['channel'] ?? null) ? $raw['channel'] : 'app',
                'message' => is_string($raw['message'] ?? null) ? $raw['message'] : '',
                'correlation_id' => $correlationId,
                'audit_url' => $correlationId !== null
                    ? '/admin/audit?' . http_build_query(['correlation_id' => $correlationId])
                    : null,
                'transport' => is_string($raw['transport'] ?? null) ? $raw['transport'] : null,
                'actor_id' => is_string($raw['actor_id'] ?? null) ? $raw['actor_id'] : null,
                'operation' => is_string($raw['operation'] ?? null) ? $raw['operation'] : null,
                'context_pretty' => $contextPretty,
                'extra_pretty' => $extraPretty,
                'has_details' => $contextPretty !== null || $extraPretty !== null,
            ];
        }

        return $formatted;
    }

    private static function formatDisplayTimestamp(string $timestamp): string
    {
        if (preg_match(self::ISO_DATE_PREFIX_PATTERN, $timestamp) !== 1) {
            return $timestamp;
        }

        try {
            $utc = new DateTimeZone('UTC');

            return (new DateTimeImmutable($timestamp, $utc))
                ->setTimezone($utc)
                ->format('Y-m-d H:i:s \U\T\C');
        } catch (Throwable) {
            return $timestamp;
        }
    }

    private static function encodePrettyIfNonEmpty(mixed $value): ?string
    {
        if ($value === null || $value === []) {
            return null;
        }

        if ($value instanceof stdClass && get_object_vars($value) === []) {
            return null;
        }

        $encoded = json_encode($value, self::JSON_PRETTY_FLAGS);

        return is_string($encoded) && $encoded !== '{}' && $encoded !== '[]' ? $encoded : null;
    }

    /**
     * @param list<string> $allowed
     */
    private static function normalizeEnum(mixed $raw, array $allowed): string
    {
        if (!is_string($raw)) {
            return '';
        }

        $normalized = strtolower(trim($raw));

        return in_array($normalized, $allowed, true) ? $normalized : '';
    }

    private static function normalizeLimit(mixed $raw): int
    {
        if (!is_string($raw) && !is_int($raw)) {
            return LogQuery::DEFAULT_LIMIT;
        }

        $parsed = filter_var($raw, FILTER_VALIDATE_INT);
        if (!is_int($parsed)) {
            return LogQuery::DEFAULT_LIMIT;
        }

        return max(LogQuery::MIN_LIMIT, min(LogQuery::MAX_LIMIT, $parsed));
    }

    private static function normalizeOffset(mixed $raw): int
    {
        if (!is_string($raw) && !is_int($raw)) {
            return 0;
        }

        $parsed = filter_var($raw, FILTER_VALIDATE_INT);

        return is_int($parsed) && $parsed >= 0 ? $parsed : 0;
    }

    /**
     * @param array{
     *     min_level: string,
     *     channel: string,
     *     transport: string,
     *     correlation_id: string,
     *     search: string,
     *     limit: int,
     *     offset: int,
     * } $filters
     */
    private static function buildPageUrl(array $filters, int $offset): string
    {
        $params = [];
        foreach (['min_level', 'channel', 'transport', 'correlation_id', 'search'] as $key) {
            if ($filters[$key] !== '') {
                $params[$key] = $filters[$key];
            }
        }
        $params['limit'] = $filters['limit'];
        if ($offset > 0) {
            $params['offset'] = $offset;
        }

        return '/admin/logs?' . http_build_query($params);
    }
}
