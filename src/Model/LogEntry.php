<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Model;

use stdClass;

final readonly class LogEntry
{
    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $extra
     */
    public function __construct(
        public string $timestamp,
        public string $level,
        public string $channel,
        public string $message,
        public ?string $correlationId = null,
        public ?string $transport = null,
        public ?string $actorId = null,
        public ?string $actorType = null,
        public ?string $operation = null,
        public array $context = [],
        public array $extra = [],
        public ?string $id = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'timestamp' => $this->timestamp,
            'level' => $this->level,
            'channel' => $this->channel,
            'message' => $this->message,
            'correlation_id' => $this->correlationId,
            'transport' => $this->transport,
            'actor_id' => $this->actorId,
            'actor_type' => $this->actorType,
            'operation' => $this->operation,
            'context' => $this->context === [] ? new stdClass() : $this->context,
            'extra' => $this->extra === [] ? new stdClass() : $this->extra,
        ];
    }
}
