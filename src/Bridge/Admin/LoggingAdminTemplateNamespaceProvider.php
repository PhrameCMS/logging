<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Bridge\Admin;

use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Logging\LoggingModule;

final readonly class LoggingAdminTemplateNamespaceProvider implements AdminTemplateNamespaceProviderInterface
{
    public function namespaces(): array
    {
        return [
            LoggingModule::TEMPLATE_NAMESPACE => LoggingModule::templatesDir(),
        ];
    }
}
