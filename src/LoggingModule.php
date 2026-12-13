<?php

declare(strict_types=1);

namespace PhrameCms\Logging;

use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Logging\AmbientLogContextStore;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LoggingRuntimeSettings;
use PhrameCms\Logging\Config\LoggingSettingsSchemaProvider;
use PhrameCms\Logging\Contract\LogHandlerProviderInterface;
use PhrameCms\Logging\Contract\LogProcessorProviderInterface;
use PhrameCms\Logging\Error\PhpErrorHandler;
use PhrameCms\Logging\Handler\FallbackStreamWriter;
use PhrameCms\Logging\Schema\LoggingSchemaInstaller;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

final readonly class LoggingModule implements ModuleInterface
{
    public const string NAME = 'phrame.logging';

    private LoggingConfig $config;

    public function __construct(
        ?LoggingConfig $config = null,
    ) {
        $this->config = $config ?? LoggingConfig::defaults();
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
