<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests\Bridge;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Monolog\Level;
use Monolog\LogRecord;
use PhrameCms\Core\Audit\InMemoryAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Logging\Bridge\Mcp\LogResourceProvider;
use PhrameCms\Logging\Handler\DatabaseLogHandler;
use PhrameCms\Logging\Operation\LogListOperation;
use PhrameCms\Logging\Reader\DatabaseLogReader;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use PhrameCms\Mcp\Exception\ResourceNotFoundException;
use PHPUnit\Framework\TestCase;

final class LogResourceProviderTest extends TestCase
{
    public function testEnforcesLogReadPermissionAndReturnsWarningAndAboveEntries(): void
    {
        $connection = new InMemoryConnection();
        (new LoggingSchemaInstaller($connection))->install();

        $handler = new DatabaseLogHandler($connection, Level::Debug, pruneInterval: 0);
        $handler->handle(new LogRecord(new DateTimeImmutable('2026-12-13T10:00:00+00:00', new DateTimeZone('UTC')), 'app', Level::Info, 'info-ignored'));
        $handler->handle(new LogRecord(new DateTimeImmutable('2026-12-13T10:01:00+00:00', new DateTimeZone('UTC')), 'routing', Level::Warning, 'warn-included'));
        $handler->handle(new LogRecord(new DateTimeImmutable('2026-12-13T10:02:00+00:00', new DateTimeZone('UTC')), 'database', Level::Error, 'error-included'));

        $registry = new OperationRegistry([new LogListOperation(new DatabaseLogReader($connection))]);
        $policy = new readonly class implements PolicyEnforcerInterface {
            public function assertAllowed(ActorInterface $actor, string $operation, array $requiredPermissions, array $context = []): void
            {
                foreach ($requiredPermissions as $perm) {
                    if (!in_array($perm, $actor->scopes(), true)) {
                        throw AuthorizationException::denied($actor->id(), $operation, $requiredPermissions);
                    }
                }
            }
        };

        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: $policy,
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
        );

        $provider = new LogResourceProvider($registry, $bus, 50, $policy);

        self::assertTrue($provider->supports(LogResourceProvider::RECENT_URI));
        self::assertFalse($provider->supports('phrame://audit/recent'));

        $unprivileged = self::actor('agent:none', []);
        $authorized = self::actor('agent:ops', ['log.read']);

        self::assertSame([], $provider->listResources($unprivileged));
        $resources = $provider->listResources($authorized);
        self::assertCount(1, $resources);
        self::assertSame(LogResourceProvider::RECENT_URI, $resources[0]->uri);

        // Unauthorized read denied via OperationBus
        try {
            $provider->read(LogResourceProvider::RECENT_URI, $unprivileged);
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Authorized read returns warning+ entries as valid JSON
        $content = $provider->read(LogResourceProvider::RECENT_URI, $authorized);
        self::assertSame('application/json', $content->mimeType);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($content->text, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $decoded['count']);
        self::assertIsArray($decoded['records']);
        self::assertIsArray($decoded['records'][0]);
        self::assertIsArray($decoded['records'][1]);
        self::assertSame('error-included', $decoded['records'][0]['message']);
        self::assertSame('warn-included', $decoded['records'][1]['message']);

        // Unsupported URI throws ResourceNotFoundException
        try {
            $provider->read('phrame://logs/unknown', $authorized);
            self::fail('Expected ResourceNotFoundException.');
        } catch (ResourceNotFoundException) {
            $this->addToAssertionCount(1);
        }

        // Custom defaultLimit is honored when reading
        $limitedProvider = new LogResourceProvider($registry, $bus, 1, $policy);
        $limitedContent = $limitedProvider->read(LogResourceProvider::RECENT_URI, $authorized);
        /** @var array<string, mixed> $limitedDecoded */
        $limitedDecoded = json_decode($limitedContent->text, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $limitedDecoded['count']);
        self::assertSame(1, $limitedDecoded['limit']);

        // Out-of-range limits rejected (both < 1 and > 200)
        try {
            new LogResourceProvider($registry, $bus, 201, $policy);
            self::fail('Expected InvalidArgumentException for defaultLimit 201.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        new LogResourceProvider($registry, $bus, 0, $policy);
    }

    /**
     * @param list<string> $scopes
     */
    private static function actor(string $id, array $scopes): ActorInterface
    {
        return new readonly class ($id, $scopes) implements ActorInterface {
            /** @param list<string> $scopes */
            public function __construct(private string $id, private array $scopes) {}

            public function id(): string
            {
                return $this->id;
            }

            public function type(): ActorType
            {
                return ActorType::Agent;
            }

            public function scopes(): array
            {
                return $this->scopes;
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): ?string
            {
                return null;
            }
        };
    }
}
