<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Bridge\Admin;

use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Routing\AdminRoute;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\RouteCollection;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class LoggingAdminRouteProvider implements RouteProviderInterface
{
    public const string ROUTE_INDEX = 'admin.logging.index';

    public function __construct(
        private TaggedContainerInterface $container,
        private string $sessionAuthMiddlewareId = AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE,
    ) {}

    public function registerRoutes(RouteCollection $routes): void
    {
        if (
            !$this->container->has(AdminResponderInterface::class)
            || !$this->container->has($this->sessionAuthMiddlewareId)
        ) {
            return;
        }

        $routes->add(AdminRoute::get(
            name: self::ROUTE_INDEX,
            path: '/admin/logs',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->container
                ->getTyped(LogAdminController::class, LogAdminController::class)
                ->index($request),
            sessionAuthMiddlewareId: $this->sessionAuthMiddlewareId,
        ));
    }
}
