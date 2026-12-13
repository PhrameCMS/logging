<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Bridge\Admin;

use DateTimeZone;
use PhrameCms\Admin\Contract\AdminDashboardWidgetInterface;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Logging\Operation\LogListOperation;
use Psr\Clock\ClockInterface;

final readonly class LoggingDashboardWidget implements AdminDashboardWidgetInterface
{
    public function __construct(
        private OperationBus $operationBus,
        private ClockInterface $clock = new SystemClock(),
    ) {}

    public function id(): string
    {
        return 'logging.errors_24h';
    }

    public function title(): string
    {
        return 'System Errors (24h)';
    }

    public function weight(): int
    {
        return 75;
    }

    public function requiredPermission(): string
    {
        return LogListOperation::PERMISSION_READ;
    }

    public function kpiItems(ActorInterface $actor, ExecutionContext $context): array
    {
        $since = $this->clock->now()
            ->setTimezone(new DateTimeZone('UTC'))
            ->modify('-24 hours')
            ->format('Y-m-d\TH:i:s.uP');

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: LogListOperation::NAME,
                input: [
                    'limit' => 1,
                    'min_level' => 'error',
                    'since' => $since,
                ],
                context: $context,
            ));
        } catch (AuthorizationException) {
            return [];
        }

        $available = (bool) ($result->data['available'] ?? false);
        $total = is_int($result->data['total'] ?? null) ? $result->data['total'] : 0;

        return [
            [
                'label' => 'System Errors (24h)',
                'value' => $available ? $total : 'Streaming',
                'href' => '/admin/logs?min_level=error',
                'link_label' => 'View logs',
            ],
        ];
    }

    public function template(): ?string
    {
        return null;
    }

    public function templateContext(ActorInterface $actor, ExecutionContext $context): array
    {
        return [];
    }
}
