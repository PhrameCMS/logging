<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Bridge\Admin;

use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Admin\Navigation\AdminMenuItem;
use PhrameCms\Logging\Operation\LogListOperation;

final readonly class LoggingAdminMenuProvider implements AdminMenuProviderInterface
{
    public function items(): array
    {
        return [
            new AdminMenuItem(
                id: 'logging.logs',
                label: 'System Logs',
                path: '/admin/logs',
                group: 'system',
                weight: 75,
                requiredPermission: LogListOperation::PERMISSION_READ,
                icon: 'logs',
            ),
        ];
    }
}
