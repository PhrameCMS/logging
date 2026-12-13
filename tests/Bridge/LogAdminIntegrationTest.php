<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests\Bridge;

use DateTimeImmutable;
use DateTimeZone;
use Monolog\Level;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminDashboardWidgetInterface;
use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Logging\Bridge\Admin\LoggingAdminMenuProvider;
use PhrameCms\Logging\Bridge\Admin\LoggingDashboardWidget;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Logging\LoggingModule;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use PHPUnit\Framework\TestCase;

final class LogAdminIntegrationTest extends TestCase
{
    public function testAdminLogsEnforcesRbacEscapesXssConditionallyCrossLinksAuditAndPopulatesDashboardWidget(): void
    {
        $psr17 = new Psr17Factory();
        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            new LoggingModule(new LoggingConfig(
                sinks: [LogSink::Db],
                level: Level::Debug,
                dbLevel: Level::Warning,
                registerErrorHandlers: false,
            )),
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $connection = $container->getTyped(ConnectionInterface::class, ConnectionInterface::class);
        (new LoggingSchemaInstaller($connection))->install();

        // Emit an error containing an XSS attempt + correlation_id
        $contextStore = $container->getTyped(LogContextStoreInterface::class, LogContextStoreInterface::class);
        $loggerFactory = $container->getTyped(LoggerChannelFactoryInterface::class, LoggerChannelFactoryInterface::class);
        $contextStore->with(['correlation_id' => 'corr-xss-42', 'transport' => 'http', 'operation' => 'entity.create'], static function () use ($loggerFactory): void {
            $loggerFactory->channel('routing')->error('Exploit <script>alert(1)</script> failed', [
                'user_agent' => '<img src=x onerror=alert(2)>',
                'password' => 'never-visible',
            ]);
        });

        // Seed 3 users: no-perms, log-reader-only, log+audit reader
        $roles = $container->getTyped(RoleRepositoryInterface::class, RoleRepositoryInterface::class);
        $users = $container->getTyped(UserRepositoryInterface::class, UserRepositoryInterface::class);
        $auth = $container->getTyped(SessionAuthenticatorInterface::class, SessionAuthenticatorInterface::class);
        $now = new DateTimeImmutable('2026-12-13T12:00:00Z', new DateTimeZone('UTC'));

        $roles->save(new Role('role_none', 'none', 'None', []));
        $roles->save(new Role('role_log_only', 'log_only', 'Log Reader', ['log.read']));
        $roles->save(new Role('role_log_audit', 'log_audit', 'Log & Audit Reader', ['log.read', 'audit.read']));

        $hash = password_hash('test-password-123', PASSWORD_BCRYPT, ['cost' => 4]);
        $users->save(new User('u_none', 'unone', 'unone@example.test', true, ['role_none'], $now, $now, $hash));
        $users->save(new User('u_log', 'ulog', 'ulog@example.test', true, ['role_log_only'], $now, $now, $hash));
        $users->save(new User('u_both', 'uboth', 'uboth@example.test', true, ['role_log_audit'], $now, $now, $hash));

        $httpKernel = $container->getTyped(HttpKernel::class, HttpKernel::class);

        // 1. User without log.read receives 403 Forbidden
        $noneSession = $auth->loginWithPassword('unone', 'test-password-123');
        $forbiddenResp = $httpKernel->handle(
            $psr17->createServerRequest('GET', 'http://localhost/admin/logs')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $noneSession->plaintextToken]),
        );
        self::assertSame(403, $forbiddenResp->getStatusCode());

        // 2. User with log.read ONLY gets 200, XSS escaped, redacted context, NO /admin/audit link
        $logSession = $auth->loginWithPassword('ulog', 'test-password-123');
        $logResp = $httpKernel->handle(
            $psr17->createServerRequest('GET', 'http://localhost/admin/logs?min_level=error')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $logSession->plaintextToken]),
        );
        self::assertSame(200, $logResp->getStatusCode());
        $logHtml = (string) $logResp->getBody();
        self::assertStringNotContainsString('<script>alert(1)</script>', $logHtml);
        self::assertStringNotContainsString('<img src=x onerror=alert(2)>', $logHtml);
        self::assertStringNotContainsString('never-visible', $logHtml);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $logHtml);
        self::assertStringContainsString('corr-xss-42', $logHtml);
        self::assertStringNotContainsString('/admin/audit?correlation_id=corr-xss-42', $logHtml);

        // 3. User with log.read + audit.read gets clickable /admin/audit cross-link
        $bothSession = $auth->loginWithPassword('uboth', 'test-password-123');
        $bothResp = $httpKernel->handle(
            $psr17->createServerRequest('GET', 'http://localhost/admin/logs')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $bothSession->plaintextToken]),
        );
        self::assertSame(200, $bothResp->getStatusCode());
        $bothHtml = (string) $bothResp->getBody();
        self::assertStringContainsString('/admin/audit?correlation_id=corr-xss-42', $bothHtml);

        // 4. Verify menu provider & dashboard widget are registered
        $menuProviders = $container->taggedAs(AdminMenuProviderInterface::SERVICE_TAG, AdminMenuProviderInterface::class);
        $foundMenu = false;
        foreach ($menuProviders as $provider) {
            if ($provider instanceof LoggingAdminMenuProvider) {
                $items = $provider->items();
                self::assertCount(1, $items);
                self::assertSame('/admin/logs', $items[0]->path);
                self::assertSame('log.read', $items[0]->requiredPermission);
                $foundMenu = true;
            }
        }
        self::assertTrue($foundMenu);

        $widgets = $container->taggedAs(AdminDashboardWidgetInterface::SERVICE_TAG, AdminDashboardWidgetInterface::class);
        $widget = null;
        foreach ($widgets as $candidate) {
            if ($candidate instanceof LoggingDashboardWidget) {
                $widget = $candidate;
            }
        }
        self::assertNotNull($widget);
        self::assertSame('log.read', $widget->requiredPermission());

        $logActor = new AuthenticatedActor('u_log', ActorType::Human, ['log.read']);
        $kpis = $widget->kpiItems($logActor, new ExecutionContext($logActor, 'dash-1'));
        self::assertCount(1, $kpis);
        self::assertSame(1, $kpis[0]['value']);
        self::assertSame('/admin/logs?min_level=error', $kpis[0]['href'] ?? null);

        $noneActor = new AuthenticatedActor('u_none', ActorType::Human, []);
        self::assertSame([], $widget->kpiItems($noneActor, new ExecutionContext($noneActor, 'dash-2')));
    }

    public function testAdminLogsRendersExternalStreamingBannerWhenSourceIsNone(): void
    {
        $psr17 = new Psr17Factory();
        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            new LoggingModule(new LoggingConfig(
                sinks: [LogSink::Stderr],
                registerErrorHandlers: false,
            )),
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $roles = $container->getTyped(RoleRepositoryInterface::class, RoleRepositoryInterface::class);
        $users = $container->getTyped(UserRepositoryInterface::class, UserRepositoryInterface::class);
        $auth = $container->getTyped(SessionAuthenticatorInterface::class, SessionAuthenticatorInterface::class);
        $now = new DateTimeImmutable('2026-12-13T12:00:00Z', new DateTimeZone('UTC'));

        $roles->save(new Role('role_log', 'log', 'Log Reader', ['log.read']));
        $hash = password_hash('test-password-123', PASSWORD_BCRYPT, ['cost' => 4]);
        $users->save(new User('u_log', 'ulog', 'ulog@example.test', true, ['role_log'], $now, $now, $hash));
        $session = $auth->loginWithPassword('ulog', 'test-password-123');

        $httpKernel = $container->getTyped(HttpKernel::class, HttpKernel::class);
        $response = $httpKernel->handle(
            $psr17->createServerRequest('GET', 'http://localhost/admin/logs')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $session->plaintextToken]),
        );

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Operational logs are streaming externally.', $html);
    }
}
