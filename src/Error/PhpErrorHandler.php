<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Error;

use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

final class PhpErrorHandler
{
    public const string LOG_CHANNEL = 'php';

    /** @var list<int> */
    private const array FATAL_ERROR_TYPES = [
        E_ERROR,
        E_PARSE,
        E_CORE_ERROR,
        E_COMPILE_ERROR,
    ];

    private bool $registered = false;
    private bool $shutdownRegistered = false;

    /** @var callable|null */
    private mixed $previousErrorHandler = null;

    public function __construct(
        private readonly LoggerChannelFactoryInterface $loggerFactory,
        private readonly bool $debug = false,
    ) {}

    public function isRegistered(): bool
    {
        return $this->registered;
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        $previous = set_error_handler($this->handleError(...));
        $this->previousErrorHandler = is_callable($previous) ? $previous : null;
        $this->registered = true;

        if (!$this->shutdownRegistered) {
            register_shutdown_function(function (): void {
                if ($this->registered) {
                    $this->handleShutdown();
                }
            });
            $this->shutdownRegistered = true;
        }
    }

    public function unregister(): void
    {
        if (!$this->registered) {
            return;
        }

        restore_error_handler();
        $this->previousErrorHandler = null;
        $this->registered = false;
    }

    public function handleError(int $severity, string $message, string $file, int $line): bool
    {
        if ((error_reporting() & $severity) === 0) {
            return false;
        }

        $this->phpLogger()->log($this->mapSeverity($severity), $message, [
            'severity' => $severity,
            'file' => $file,
            'line' => $line,
        ]);

        if ($this->previousErrorHandler !== null) {
            return (bool) ($this->previousErrorHandler)($severity, $message, $file, $line);
        }

        return false;
    }

    /**
     * @param array{type: int, message: string, file: string, line: int}|null $lastError
     */
    public function handleShutdown(?array $lastError = null): void
    {
        $error = $lastError ?? error_get_last();
        if ($error === null) {
            return;
        }

        if (!in_array($error['type'], self::FATAL_ERROR_TYPES, true)) {
            return;
        }

        $this->phpLogger()->critical($error['message'], [
            'severity' => $error['type'],
            'file' => $error['file'],
            'line' => $error['line'],
            'fatal' => true,
        ]);
    }

    private function mapSeverity(int $severity): string
    {
        return match ($severity) {
            E_DEPRECATED, E_USER_DEPRECATED => $this->debug ? LogLevel::WARNING : LogLevel::NOTICE,
            E_NOTICE, E_USER_NOTICE => LogLevel::NOTICE,
            E_WARNING, E_USER_WARNING, E_CORE_WARNING, E_COMPILE_WARNING => LogLevel::WARNING,
            E_USER_ERROR, E_RECOVERABLE_ERROR => LogLevel::ERROR,
            default => LogLevel::ERROR,
        };
    }

    private function phpLogger(): LoggerInterface
    {
        return $this->loggerFactory->channel(self::LOG_CHANNEL);
    }
}
