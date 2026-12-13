<?php

declare(strict_types=1);

namespace PhrameCms\Logging;

use PhrameCms\Admin\Contract\AdminDashboardWidgetInterface;
use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Admin\Routing\AdminRoute;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Logging\AmbientLogContextStore;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Logging\Bridge\Admin\LogAdminController;
use PhrameCms\Logging\Bridge\Admin\LoggingAdminMenuProvider;
use PhrameCms\Logging\Bridge\Admin\LoggingAdminRouteProvider;
use PhrameCms\Logging\Bridge\Admin\LoggingAdminTemplateNamespaceProvider;
use PhrameCms\Logging\Bridge\Admin\LoggingDashboardWidget;
use PhrameCms\Logging\Bridge\Cli\LogListCommand;
use PhrameCms\Logging\Bridge\Cli\LogPruneCommand;
use PhrameCms\Logging\Bridge\Cli\LogTailCommand;
use PhrameCms\Logging\Bridge\Mcp\LogResourceProvider;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LoggingRuntimeSettings;
use PhrameCms\Logging\Config\LoggingSettingsSchemaProvider;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Logging\Contract\LogHandlerProviderInterface;
use PhrameCms\Logging\Contract\LogProcessorProviderInterface;
use PhrameCms\Logging\Contract\LogReaderInterface;
use PhrameCms\Logging\Error\PhpErrorHandler;
use PhrameCms\Logging\Handler\FallbackStreamWriter;
use PhrameCms\Logging\Operation\LogListOperation;
use PhrameCms\Logging\Operation\LogPruneOperation;
use PhrameCms\Logging\Reader\DatabaseLogReader;
use PhrameCms\Logging\Reader\JsonlFileLogReader;
use PhrameCms\Logging\Reader\NullLogReader;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use PhrameCms\Mcp\Contract\McpResourceProviderInterface;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

final readonly class LoggingModule implements ModuleInterface
{
    public const string NAME = 'phrame.logging';
    public const string TEMPLATE_NAMESPACE = 'logging';

    private LoggingConfig $config;

    public function __construct(
        ?LoggingConfig $config = null,
    ) {
        $this->config = $config ?? LoggingConfig::defaults();
    }

    public static function templatesDir(): string
    {
        return dirname(__DIR__) . '/templates';
    }

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $config = $this->config;

        $builder->singleton(LoggingConfig::class, static fn(): LoggingConfig => $config);

        $builder->singleton(
            FallbackStreamWriter::class,
            static fn(TaggedContainerInterface $container): FallbackStreamWriter => new FallbackStreamWriter(
                clock: $container->has(ClockInterface::class)
                    ? $container->getTyped(ClockInterface::class, ClockInterface::class)
                    : new SystemClock(),
            ),
        );

        $builder->singleton(
            MonologChannelFactory::class,
            static function (TaggedContainerInterface $container) use ($config): MonologChannelFactory {
                $contextStore = $container->has(LogContextStoreInterface::class)
                    ? $container->getTyped(LogContextStoreInterface::class, LogContextStoreInterface::class)
                    : new AmbientLogContextStore();

                $clock = $container->has(ClockInterface::class)
                    ? $container->getTyped(ClockInterface::class, ClockInterface::class)
                    : new SystemClock();

                $fallback = $container->getTyped(FallbackStreamWriter::class, FallbackStreamWriter::class);

                $handlerProviders = $container->taggedAs(
                    LogHandlerProviderInterface::SERVICE_TAG,
                    LogHandlerProviderInterface::class,
                );

                $processorProviders = $container->taggedAs(
                    LogProcessorProviderInterface::SERVICE_TAG,
                    LogProcessorProviderInterface::class,
                );

                $runtimeSettingsLoader = static function () use ($container, $config): LoggingRuntimeSettings {
                    if (!class_exists(ConfigManager::class) || !$container->has(ConfigManager::class)) {
                        return LoggingRuntimeSettings::fromBaseConfig($config);
                    }

                    $configManager = $container->getTyped(ConfigManager::class, ConfigManager::class);
                    $raw = $configManager->get(LoggingSettingsSchemaProvider::CONFIG_NAME);

                    return is_array($raw)
                        ? LoggingRuntimeSettings::fromArray($raw, $config)
                        : LoggingRuntimeSettings::fromBaseConfig($config);
                };

                $connectionLoader = static function () use ($container): ?ConnectionInterface {
                    if (!interface_exists(ConnectionInterface::class) || !$container->has(ConnectionInterface::class)) {
                        return null;
                    }

                    return $container->getTyped(ConnectionInterface::class, ConnectionInterface::class);
                };

                return new MonologChannelFactory(
                    config: $config,
                    contextStore: $contextStore,
                    clock: $clock,
                    fallback: $fallback,
                    handlerProviders: $handlerProviders,
                    processorProviders: $processorProviders,
                    runtimeSettingsLoader: $runtimeSettingsLoader,
                    connectionLoader: $connectionLoader,
                );
            },
        );
        $builder->alias(LoggerChannelFactoryInterface::class, MonologChannelFactory::class);

        $builder->singleton(
            PhpErrorHandler::class,
            static fn(TaggedContainerInterface $container): PhpErrorHandler => new PhpErrorHandler(
                loggerFactory: $container->getTyped(LoggerChannelFactoryInterface::class, LoggerChannelFactoryInterface::class),
                debug: $config->debug,
            ),
        );

        if (interface_exists(SchemaInstallerInterface::class) && interface_exists(ConnectionInterface::class)) {
            $builder->singleton(
                LoggingSchemaInstaller::class,
                static fn(TaggedContainerInterface $container): LoggingSchemaInstaller => new LoggingSchemaInstaller(
                    connection: $container->getTyped(ConnectionInterface::class, ConnectionInterface::class),
                ),
                [SchemaInstallerInterface::SERVICE_TAG],
            );
        }

        if (interface_exists(ConfigSchemaProviderInterface::class)) {
            $builder->singleton(
                LoggingSettingsSchemaProvider::class,
                LoggingSettingsSchemaProvider::class,
                [ConfigSchemaProviderInterface::SERVICE_TAG],
            );
        }

        // Wave 3: Auto-selected LogReaderInterface (db > file > none)
        $builder->singleton(
            LogReaderInterface::class,
            static function (TaggedContainerInterface $container) use ($config): LogReaderInterface {
                if (
                    $config->hasSink(LogSink::Db)
                    && interface_exists(ConnectionInterface::class)
                    && $container->has(ConnectionInterface::class)
                ) {
                    $dbReader = new DatabaseLogReader(
                        $container->getTyped(ConnectionInterface::class, ConnectionInterface::class),
                    );
                    if ($dbReader->isAvailable()) {
                        return $dbReader;
                    }
                }

                if ($config->hasSink(LogSink::File) && $config->logDir !== null) {
                    return new JsonlFileLogReader($config->logDir);
                }

                return new NullLogReader();
            },
        );

        // Wave 3: RBAC-gated Operations (log.list, log.prune)
        $builder->singleton(
            LogListOperation::class,
            static fn(TaggedContainerInterface $container): LogListOperation => new LogListOperation(
                reader: $container->getTyped(LogReaderInterface::class, LogReaderInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            LogPruneOperation::class,
            static function (TaggedContainerInterface $container) use ($config): LogPruneOperation {
                $clock = $container->has(ClockInterface::class)
                    ? $container->getTyped(ClockInterface::class, ClockInterface::class)
                    : new SystemClock();

                $connectionLoader = static function () use ($container): ?ConnectionInterface {
                    if (!interface_exists(ConnectionInterface::class) || !$container->has(ConnectionInterface::class)) {
                        return null;
                    }

                    return $container->getTyped(ConnectionInterface::class, ConnectionInterface::class);
                };

                return new LogPruneOperation(
                    config: $config,
                    clock: $clock,
                    connectionLoader: $connectionLoader,
                );
            },
            [OperationRegistry::OPERATION_TAG],
        );

        // Wave 3: Optional CLI commands
        if (interface_exists(CommandInterface::class) && class_exists(CliApplication::class)) {
            $builder->singleton(
                LogListCommand::class,
                static fn(TaggedContainerInterface $container): LogListCommand => new LogListCommand(
                    operationBus: $container->getTyped(OperationBus::class, OperationBus::class),
                ),
                [CliApplication::COMMAND_TAG],
            );

            $builder->singleton(
                LogTailCommand::class,
                static fn(TaggedContainerInterface $container): LogTailCommand => new LogTailCommand(
                    reader: $container->getTyped(LogReaderInterface::class, LogReaderInterface::class),
                ),
                [CliApplication::COMMAND_TAG],
            );

            $builder->singleton(
                LogPruneCommand::class,
                static fn(TaggedContainerInterface $container): LogPruneCommand => new LogPruneCommand(
                    operationBus: $container->getTyped(OperationBus::class, OperationBus::class),
                ),
                [CliApplication::COMMAND_TAG],
            );
        }

        // Wave 3: Optional MCP resource provider (phrame://logs/recent)
        if (interface_exists(McpResourceProviderInterface::class)) {
            $builder->singleton(
                LogResourceProvider::class,
                static fn(TaggedContainerInterface $container): LogResourceProvider => new LogResourceProvider(
                    operationRegistry: $container->getTyped(OperationRegistry::class, OperationRegistry::class),
                    operationBus: $container->getTyped(OperationBus::class, OperationBus::class),
                    policyEnforcer: $container->has(PolicyEnforcerInterface::class)
                        ? $container->getTyped(PolicyEnforcerInterface::class, PolicyEnforcerInterface::class)
                        : null,
                ),
                [McpResourceProviderInterface::SERVICE_TAG],
            );
        }

        // Wave 3: Optional Admin UI (/admin/logs, menu, @logging templates, dashboard widget)
        if (
            interface_exists(AdminResponderInterface::class)
            && interface_exists(AdminMenuProviderInterface::class)
            && interface_exists(AdminTemplateNamespaceProviderInterface::class)
            && interface_exists(RouteProviderInterface::class)
            && class_exists(AdminRoute::class)
        ) {
            $builder->singleton(
                LogAdminController::class,
                static fn(TaggedContainerInterface $container): LogAdminController => new LogAdminController(
                    operationBus: $container->getTyped(OperationBus::class, OperationBus::class),
                    responder: $container->getTyped(AdminResponderInterface::class, AdminResponderInterface::class),
                    policyEnforcer: $container->has(PolicyEnforcerInterface::class)
                        ? $container->getTyped(PolicyEnforcerInterface::class, PolicyEnforcerInterface::class)
                        : null,
                ),
            );

            $builder->singleton(
                LoggingAdminRouteProvider::class,
                static fn(TaggedContainerInterface $container): LoggingAdminRouteProvider => new LoggingAdminRouteProvider(
                    container: $container,
                ),
                [RouteProviderInterface::SERVICE_TAG],
            );

            $builder->singleton(
                LoggingAdminMenuProvider::class,
                LoggingAdminMenuProvider::class,
                [AdminMenuProviderInterface::SERVICE_TAG],
            );

            $builder->singleton(
                LoggingAdminTemplateNamespaceProvider::class,
                LoggingAdminTemplateNamespaceProvider::class,
                [AdminTemplateNamespaceProviderInterface::SERVICE_TAG],
            );

            if (interface_exists(AdminDashboardWidgetInterface::class)) {
                $builder->singleton(
                    LoggingDashboardWidget::class,
                    static fn(TaggedContainerInterface $container): LoggingDashboardWidget => new LoggingDashboardWidget(
                        operationBus: $container->getTyped(OperationBus::class, OperationBus::class),
                        clock: $container->has(ClockInterface::class)
                            ? $container->getTyped(ClockInterface::class, ClockInterface::class)
                            : new SystemClock(),
                    ),
                    [AdminDashboardWidgetInterface::SERVICE_TAG],
                );
            }
        }
    }

    public function boot(ContainerInterface $container): void
    {
        if (!$this->config->registerErrorHandlers) {
            return;
        }

        $handler = $container->get(PhpErrorHandler::class);
        if ($handler instanceof PhpErrorHandler) {
            $handler->register();
        }
    }
}
