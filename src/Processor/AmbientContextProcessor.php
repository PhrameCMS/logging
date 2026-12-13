<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Processor;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;

final readonly class AmbientContextProcessor implements ProcessorInterface
{
    public function __construct(
        private LogContextStoreInterface $contextStore,
    ) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        $ambient = $this->contextStore->all();
        if ($ambient === []) {
            return $record;
        }

        $extra = $record->extra;
        foreach ($ambient as $key => $value) {
            if (!array_key_exists($key, $extra)) {
                $extra[$key] = $value;
            }
        }

        return $record->with(extra: $extra);
    }
}
