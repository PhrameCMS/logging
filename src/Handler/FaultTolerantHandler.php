<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Handler;

use Monolog\Handler\HandlerInterface;
use Monolog\LogRecord;
use Throwable;

final class FaultTolerantHandler implements HandlerInterface
{
    private bool $tripped = false;

    public function __construct(
        private readonly HandlerInterface $inner,
        private readonly FallbackStreamWriter $fallback,
        private readonly string $label = '',
    ) {}

    public function isHandling(LogRecord $record): bool
    {
        if ($this->tripped) {
            return false;
        }

        try {
            return $this->inner->isHandling($record);
        } catch (Throwable $e) {
            $this->trip($e);

            return false;
        }
    }

    public function handle(LogRecord $record): bool
    {
        if ($this->tripped) {
            return false;
        }

        try {
            return $this->inner->handle($record);
        } catch (Throwable $e) {
            $this->trip($e);

            return false;
        }
    }

    /**
     * @param array<LogRecord> $records
     */
    public function handleBatch(array $records): void
    {
        if ($this->tripped) {
            return;
        }

        try {
            $this->inner->handleBatch($records);
        } catch (Throwable $e) {
            $this->trip($e);
        }
    }

    public function close(): void
    {
        try {
            $this->inner->close();
        } catch (Throwable $e) {
            $this->trip($e);
        }
    }

    public function isTripped(): bool
    {
        return $this->tripped;
    }

    private function trip(Throwable $exception): void
    {
        if ($this->tripped) {
            return;
        }

        $this->tripped = true;
        $handlerName = $this->label !== '' ? $this->label : $this->inner::class;

        $this->fallback->warn(sprintf(
            'Log handler "%s" failed (%s: %s); disabling handler for remaining requests in this process.',
            $handlerName,
            $exception::class,
            $exception->getMessage(),
        ));
    }
}
