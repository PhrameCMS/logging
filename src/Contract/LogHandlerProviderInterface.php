<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Contract;

use Monolog\Handler\HandlerInterface;

interface LogHandlerProviderInterface
{
    public const string SERVICE_TAG = 'phrame.log_handler';

    /**
     * Returns one or more Monolog handlers (e.g., Sentry, Datadog, Loki, Slack)
     * to attach to the given channel (or all channels when channel-agnostic).
     *
     * @return list<HandlerInterface>
     */
    public function handlersForChannel(string $channel): array;
}
