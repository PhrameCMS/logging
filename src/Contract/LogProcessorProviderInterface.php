<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Contract;

use Monolog\Processor\ProcessorInterface;

interface LogProcessorProviderInterface
{
    public const string SERVICE_TAG = 'phrame.log_processor';

    /**
     * Returns one or more Monolog processors to run before final-stage secret redaction
     * on the given channel.
     *
     * @return list<ProcessorInterface>
     */
    public function processorsForChannel(string $channel): array;
}
