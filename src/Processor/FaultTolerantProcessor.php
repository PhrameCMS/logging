<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Processor;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PhrameCms\Logging\Handler\FallbackStreamWriter;
use Throwable;

final class FaultTolerantProcessor implements ProcessorInterface
{
    private bool $tripped = false;

    public function __construct(
        private readonly ProcessorInterface $inner,
        private readonly FallbackStreamWriter $fallback,
        private readonly string $label = '',
    ) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        if ($this->tripped) {
            return $record;
        }

        try {
            return ($this->inner)($record);
        } catch (Throwable $e) {
            $this->tripped = true;
            $processorName = $this->label !== '' ? $this->label : $this->inner::class;

            $this->fallback->warn(sprintf(
                'Log processor "%s" failed (%s: %s); disabling processor for remaining records in this process.',
                $processorName,
                $e::class,
                $e->getMessage(),
            ));

            return $record;
        }
    }

    public function isTripped(): bool
    {
        return $this->tripped;
    }
}
