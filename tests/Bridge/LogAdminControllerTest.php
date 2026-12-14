<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests\Bridge;

use DateTimeImmutable;
use DateTimeZone;
use Monolog\Level;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Logging\Bridge\Admin\LogAdminController;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Logging\LoggingModule;
use PhrameCms\Logging\Operation\LogListOperation;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\BearerAuthMiddleware;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class LogAdminControllerTest extends TestCase
{
    public function testAdminLogsRendersAdminTableAndFormattedUtcTimestampsWhilePreservingIsoPrecision(): void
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

        $rows = [
            [
                'id' => 'log-utc-micro',
                'occurred_at' => '  2026-12-13T21:10:53.210438+00:00  ',
                'message' => 'utc-microsecond-entry',
            ],
            [
                'id' => 'log-offset-micro',
                'occurred_at' => '2026-12-13T23:10:53.654321+02:00',
                'message' => 'offset-microsecond-entry',
            ],
            [
                'id' => 'log-z-suffix',
                'occurred_at' => '2026-12-13T09:05:04Z',
                'message' => 'z-suffix-entry',
            ],
            [
                'id' => 'log-relative-non-iso',
                'occurred_at' => 'yesterday',
                'message' => 'relative-non-iso-entry',
            ],
            [
                'id' => 'log-malformed-iso',
                'occurred_at' => '2026-12-13T99:99:99Z',
                'message' => 'malformed-iso-entry',
            ],
            [
                'id' => 'log-xss-timestamp',
                'occurred_at' => '2026-12-13"><script>alert(1)</script>',
                'message' => 'xss-timestamp-entry',
            ],
            [
                'id' => 'log-empty-ts',
                'occurred_at' => '',
                'message' => 'empty-timestamp-entry',
            ],
            [
                'id' => 'log-whitespace-ts',
                'occurred_at' => '   ',
                'message' => 'whitespace-timestamp-entry',
            ],
        ];

        foreach ($rows as $row) {
            $connection->query()
                ->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)
                ->insert([
                    'id' => $row['id'],
                    'occurred_at' => $row['occurred_at'],
                    'level' => 'error',
                    'level_rank' => Level::Error->value,
                    'channel' => 'app',
                    'message' => $row['message'],
                    'correlation_id' => null,
                    'transport' => 'http',
                    'actor_id' => null,
                    'actor_type' => null,
                    'operation' => null,
                    'context_json' => '{}',
                    'extra_json' => '{}',
                ]);
        }

        $roles = $container->getTyped(RoleRepositoryInterface::class, RoleRepositoryInterface::class);
        $users = $container->getTyped(UserRepositoryInterface::class, UserRepositoryInterface::class);
        $auth = $container->getTyped(SessionAuthenticatorInterface::class, SessionAuthenticatorInterface::class);
        $now = new DateTimeImmutable('2026-12-13T12:00:00Z', new DateTimeZone('UTC'));

        $roles->save(new Role('role_log', 'log_reader', 'Log Reader', ['log.read']));
        $hash = password_hash('test-password-123', PASSWORD_BCRYPT, ['cost' => 4]);
        $users->save(new User('u_log', 'ulog', 'ulog@example.test', true, ['role_log'], $now, $now, $hash));
        $session = $auth->loginWithPassword('ulog', 'test-password-123');

        $httpKernel = $container->getTyped(HttpKernel::class, HttpKernel::class);
        $response = $httpKernel->handle(
            $psr17->createServerRequest('GET', 'http://localhost/admin/logs?limit=20')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $session->plaintextToken]),
        );

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();

        // Uses .admin-table inside .table-wrap, never unstyled .table
        self::assertMatchesRegularExpression('/<div class="table-wrap">\s*<table class="admin-table">/', $html);
        self::assertStringNotContainsString('<table class="table">', $html);

        // Microsecond UTC ISO-8601 (trimmed) formatted cleanly without microseconds in visible text
        self::assertStringContainsString(
            '<time datetime="2026-12-13T21:10:53.210438+00:00" title="2026-12-13T21:10:53.210438+00:00" class="admin-time">2026-12-13 21:10:53 UTC</time>',
            $html,
        );
        self::assertStringNotContainsString('<code>2026-12-13T21:10:53.210438+00:00</code>', $html);

        // Non-UTC offset converted cleanly to UTC while preserving exact raw ISO-8601 in datetime/title
        self::assertStringContainsString(
            '<time datetime="2026-12-13T23:10:53.654321+02:00" title="2026-12-13T23:10:53.654321+02:00" class="admin-time">2026-12-13 21:10:53 UTC</time>',
            $html,
        );

        // ISO-8601 with Z suffix and no microseconds
        self::assertStringContainsString(
            '<time datetime="2026-12-13T09:05:04Z" title="2026-12-13T09:05:04Z" class="admin-time">2026-12-13 09:05:04 UTC</time>',
            $html,
        );

        // Relative non-ISO string preserved verbatim (not parsed by DateTimeImmutable as relative date)
        self::assertStringContainsString(
            '<time datetime="yesterday" title="yesterday" class="admin-time">yesterday</time>',
            $html,
        );

        // Malformed ISO-prefixed timestamp falls back verbatim without crashing
        self::assertStringContainsString(
            '<time datetime="2026-12-13T99:99:99Z" title="2026-12-13T99:99:99Z" class="admin-time">2026-12-13T99:99:99Z</time>',
            $html,
        );

        // Malformed timestamp with XSS payload is HTML-escaped
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('2026-12-13&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $html);

        // Empty and whitespace-only timestamps render muted em-dash placeholder instead of empty <time>
        self::assertStringNotContainsString('<time datetime=""', $html);
        self::assertMatchesRegularExpression('/<td class="admin-time-cell">\s*<span class="muted-text">—<\/span>\s*<\/td>/', $html);

        // Out-of-scope check: log.list JSON payload still preserves raw microsecond ISO-8601 timestamps
        $operationBus = $container->getTyped(OperationBus::class, OperationBus::class);
        $actor = new AuthenticatedActor('u_log', ActorType::Human, ['log.read']);
        $opResult = $operationBus->execute(new OperationRequest(
            operation: LogListOperation::NAME,
            input: ['search' => 'offset-microsecond-entry'],
            context: new ExecutionContext($actor, 'test-precision'),
        ));
        self::assertIsArray($opResult->data['records']);
        self::assertCount(1, $opResult->data['records']);
        self::assertIsArray($opResult->data['records'][0]);
        self::assertSame('2026-12-13T23:10:53.654321+02:00', $opResult->data['records'][0]['timestamp']);
    }

    public function testControllerHandlesMissingOrNonStringTimestampGracefully(): void
    {
        $registry = new OperationRegistry();
        $registry->register(new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: LogListOperation::NAME,
                    description: 'Stub log.list',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    requiredPermissions: [],
                    mutatesState: false,
                    supportsDryRun: false,
                );
            }

            /**
             * @param array<string, mixed> $input
             */
            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(
                    data: [
                        'records' => [
                            [
                                'level' => 'info',
                                'channel' => 'app',
                                'message' => 'missing-timestamp-key',
                            ],
                            [
                                'timestamp' => 123456,
                                'level' => 'warning',
                                'channel' => 'app',
                                'message' => 'non-string-timestamp',
                            ],
                        ],
                        'total' => 2,
                        'source' => 'db',
                        'available' => true,
                        'truncated' => false,
                        'channels' => ['app'],
                    ],
                    dryRun: false,
                );
            }
        });

        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );

        $psr17 = new Psr17Factory();

        $responder = new class ($psr17) implements AdminResponderInterface {
            /** @var array<string, mixed>|null */
            public ?array $captured = null;

            public function __construct(
                private readonly Psr17Factory $psr17,
            ) {}

            /**
             * @param array<string, mixed> $context
             */
            public function html(string $template, array $context = [], int $status = 200): ResponseInterface
            {
                return $this->psr17->createResponse($status);
            }

            /**
             * @param array<string, mixed> $context
             * @param list<array{label: string, href?: ?string}> $breadcrumbs
             * @param list<array{label: string, href: string, variant?: string, icon?: ?string}> $pageActions
             */
            public function renderPage(
                ServerRequestInterface $request,
                string $template,
                string $pageTitle,
                array $context = [],
                int $status = 200,
                array $breadcrumbs = [],
                array $pageActions = [],
            ): ResponseInterface {
                $this->captured = $context;

                return $this->psr17->createResponse($status);
            }

            public function error(ServerRequestInterface $request, int $status, string $title, string $message): ResponseInterface
            {
                return $this->psr17->createResponse($status);
            }

            public function forbidden(
                ServerRequestInterface $request,
                string $message = 'You do not have permission to perform this action.',
                string $title = 'Permission Denied',
            ): ResponseInterface {
                return $this->psr17->createResponse(403);
            }

            public function redirect(string $location, int $status = 302): ResponseInterface
            {
                return $this->psr17->createResponse($status);
            }
        };

        $controller = new LogAdminController($bus, $responder);
        $actor = new AuthenticatedActor('u_log', ActorType::Human, ['log.read']);
        $request = $psr17->createServerRequest('GET', 'http://localhost/admin/logs')
            ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, $actor);

        $response = $controller->index($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($responder->captured);
        self::assertIsArray($responder->captured['records']);
        self::assertCount(2, $responder->captured['records']);

        foreach ($responder->captured['records'] as $record) {
            self::assertIsArray($record);
            self::assertSame('', $record['timestamp']);
            self::assertSame('', $record['timestamp_display']);
        }
    }
}
