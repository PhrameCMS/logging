<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LoggingSettingsSchemaProvider;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Logging\Contract\LogHandlerProviderInterface;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Logging\Contract\LogReaderInterface;
use PhrameCms\Logging\Reader\DatabaseLogReader;
use PhrameCms\Logging\Reader\JsonlFileLogReader;
use PhrameCms\Logging\Reader\NullLogReader;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\Mcp\Contract\McpResourceProviderInterface;
use PhrameCms\Mcp\McpModule;
use PhrameCms\Logging\Bridge\Mcp\LogResourceProvider;
use PhrameCms\Logging\Error\PhpErrorHandler;
use PhrameCms\Logging\LoggingModule;
use PhrameCms\Logging\MonologChannelFactory;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

final class LoggingModuleTest extends TestCase
{
    public function testBootsStandaloneOverridesCoreFactoryAndAutoDiscoversCustomHandlers(): void
    {
        $testHandler = new TestHandler(Level::Debug);

        $customModule = new readonly class ($testHandler) implements ModuleInterface {
            public function __construct(private TestHandler $testHandler) {}

            public function name(): string
            {
                return 'test.custom';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $handler = $this->testHandler;
                $builder->singleton(
                    'test.log_handler_provider',
                    static fn(): LogHandlerProviderInterface => new readonly class ($handler) implements LogHandlerProviderInterface {
                        public function __construct(private TestHandler $handler) {}

                        public function handlersForChannel(string $channel): array
                        {
                            return [$this->handler];
                        }
                    },
                    [LogHandlerProviderInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new LoggingModule(new LoggingConfig(
                sinks: [LogSink::Null],
                level: Level::Info,
                registerErrorHandlers: false,
            )),
            $customModule,
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $factory = $container->get(LoggerChannelFactoryInterface::class);
        $defaultLogger = $container->get(LoggerInterface::class);
        $errorHandler = $container->get(PhpErrorHandler::class);

        self::assertInstanceOf(MonologChannelFactory::class, $factory);
        self::assertInstanceOf(Logger::class, $defaultLogger);
        self::assertSame('app', $defaultLogger->getName());
        self::assertInstanceOf(PhpErrorHandler::class, $errorHandler);
        self::assertFalse($errorHandler->isRegistered());

        $defaultLogger->info('hello from app', ['secret' => 'hidden']);

        $records = $testHandler->getRecords();
        self::assertCount(1, $records);
        self::assertSame('app', $records[0]->channel);
        self::assertSame('[REDACTED]', $records[0]->context['secret']);
    }

    public function testIntegratesWithOptionalDatabaseAndConfigModulesEndToEnd(): void
    {
        $configStorage = new InMemoryConfigStorage();
        $configStorage->write(LoggingSettingsSchemaProvider::CONFIG_NAME, [
            'channel_levels' => ['entity' => 'debug'],
            'db_max_rows' => 500,
            'db_retention_days' => 7,
        ]);

        $kernel = new Kernel([
            new DatabaseModule('memory://'),
            new ConfigModule(
                storage: $configStorage,
                snapshotStore: new InMemorySnapshotStore(),
            ),
            new LoggingModule(new LoggingConfig(
                sinks: [LogSink::Db],
                level: Level::Info,
                dbLevel: Level::Warning,
                dbMaxRows: 1000,
                registerErrorHandlers: false,
            )),
        ]);
        $kernel->boot();

        $container = $kernel->container();

        // Schema installer & config schema provider are tagged cleanly
        $installers = $container->taggedAs(SchemaInstallerInterface::SERVICE_TAG, SchemaInstallerInterface::class);
        $hasLoggingInstaller = false;
        foreach ($installers as $installer) {
            if ($installer instanceof LoggingSchemaInstaller) {
                $installer->install();
                $hasLoggingInstaller = true;
            }
        }
        self::assertTrue($hasLoggingInstaller);

        $schemaProviders = $container->taggedAs(ConfigSchemaProviderInterface::SERVICE_TAG, ConfigSchemaProviderInterface::class);
        $hasSettingsSchema = false;
        foreach ($schemaProviders as $provider) {
            if ($provider instanceof LoggingSettingsSchemaProvider) {
                $hasSettingsSchema = true;
            }
        }
        self::assertTrue($hasSettingsSchema);

        // ConfigManager validates logging.settings cleanly against registered schema
        $configManager = $container->get(ConfigManager::class);
        self::assertInstanceOf(ConfigManager::class, $configManager);
        $configManager->validate(LoggingSettingsSchemaProvider::CONFIG_NAME, [
            'channel_levels' => ['entity' => 'debug'],
            'db_max_rows' => 500,
            'db_retention_days' => 7,
        ]);

        // Ambient context + DB sink write end-to-end
        $contextStore = $container->get(LogContextStoreInterface::class);
        self::assertInstanceOf(LogContextStoreInterface::class, $contextStore);
        $factory = $container->get(LoggerChannelFactoryInterface::class);
        self::assertInstanceOf(MonologChannelFactory::class, $factory);

        $contextStore->with(['correlation_id' => 'corr-e2e-1', 'transport' => 'cli'], static function () use ($factory): void {
            $factory->channel('entity')->error('Persistence error', ['password' => 'nope']);
        });

        $connection = $container->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $connection);
        $rows = $connection->query()->table(LoggingSchemaInstaller::TABLE_LOG_ENTRIES)->get();

        self::assertCount(1, $rows);
        self::assertSame('entity', $rows[0]['channel']);
        self::assertSame('corr-e2e-1', $rows[0]['correlation_id']);
        self::assertSame('cli', $rows[0]['transport']);
        self::assertSame('{"password":"[REDACTED]"}', $rows[0]['context_json']);
    }

    public function testZeroArgConstructorSupportsAutoDiscoveryAndBootRegistersErrorHandler(): void
    {
        $module = new LoggingModule();
        self::assertSame(LoggingModule::NAME, $module->name());
        self::assertSame([], $module->dependencies());

        $kernel = new Kernel([$module]);
        $kernel->boot();

        $handler = $kernel->container()->get(PhpErrorHandler::class);
        self::assertInstanceOf(PhpErrorHandler::class, $handler);
        try {
            self::assertTrue($handler->isRegistered());
        } finally {
            $handler->unregister();
        }
    }

    public function testAutoSelectsLogReaderByConfiguredSinkAndRegistersCliAndMcpBridges(): void
    {
        $tempDir = sys_get_temp_dir() . '/phrame-mod-reader-' . bin2hex(random_bytes(5));
        mkdir($tempDir, 0o750, true);

        try {
            $policyModule = new readonly class implements ModuleInterface {
                public function name(): string
                {
                    return 'test.policy';
                }

                public function dependencies(): array
                {
                    return [];
                }

                public function register(ContainerBuilderInterface $builder): void
                {
                    $builder->singleton(PolicyEnforcerInterface::class, AllowAllPolicyEnforcer::class);
                }

                public function boot(ContainerInterface $container): void {}
            };

            // 1. file sink -> JsonlFileLogReader + CLI commands + MCP resource provider
            $fileKernel = new Kernel([
                $policyModule,
                new McpModule(),
                new LoggingModule(new LoggingConfig(
                    sinks: [LogSink::File],
                    logDir: $tempDir,
                    registerErrorHandlers: false,
                )),
            ]);
            $fileKernel->boot();

            $fileContainer = $fileKernel->container();
            self::assertInstanceOf(JsonlFileLogReader::class, $fileContainer->get(LogReaderInterface::class));

            $cliCommands = $fileContainer->taggedAs(CliApplication::COMMAND_TAG, CommandInterface::class);
            $cliNames = array_map(static fn(CommandInterface $c): string => $c->name(), $cliCommands);
            self::assertContains('log:list', $cliNames);
            self::assertContains('log:tail', $cliNames);
            self::assertContains('log:prune', $cliNames);

            $mcpProviders = $fileContainer->taggedAs(McpResourceProviderInterface::SERVICE_TAG, McpResourceProviderInterface::class);
            $hasLogResource = false;
            foreach ($mcpProviders as $provider) {
                if ($provider instanceof LogResourceProvider) {
                    $hasLogResource = true;
                }
            }
            self::assertTrue($hasLogResource);

            // 2. db sink without table falls back to JsonlFileLogReader; with table selects DatabaseLogReader
            $fallbackKernel = new Kernel([
                new DatabaseModule('memory://'),
                new LoggingModule(new LoggingConfig(
                    sinks: [LogSink::Db, LogSink::File],
                    logDir: $tempDir,
                    registerErrorHandlers: false,
                )),
            ]);
            $fallbackKernel->boot();
            self::assertInstanceOf(JsonlFileLogReader::class, $fallbackKernel->container()->get(LogReaderInterface::class));

            $dbKernel = new Kernel([
                new DatabaseModule('memory://'),
                new LoggingModule(new LoggingConfig(
                    sinks: [LogSink::Db, LogSink::File],
                    logDir: $tempDir,
                    registerErrorHandlers: false,
                )),
            ]);
            $dbKernel->boot();
            $dbConnection = $dbKernel->container()->get(ConnectionInterface::class);
            self::assertInstanceOf(ConnectionInterface::class, $dbConnection);
            (new LoggingSchemaInstaller($dbConnection))->install();
            self::assertInstanceOf(DatabaseLogReader::class, $dbKernel->container()->get(LogReaderInterface::class));

            // 3. stderr only -> NullLogReader
            $stderrKernel = new Kernel([
                new LoggingModule(new LoggingConfig(
                    sinks: [LogSink::Stderr],
                    registerErrorHandlers: false,
                )),
            ]);
            $stderrKernel->boot();
            self::assertInstanceOf(NullLogReader::class, $stderrKernel->container()->get(LogReaderInterface::class));
        } finally {
            @rmdir($tempDir);
        }
    }
}
