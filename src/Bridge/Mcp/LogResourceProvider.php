<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Bridge\Mcp;

use InvalidArgumentException;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationVisibilityEnforcerInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Logging\Model\LogQuery;
use PhrameCms\Logging\Operation\LogListOperation;
use PhrameCms\Mcp\Contract\McpResourceProviderInterface;
use PhrameCms\Mcp\Exception\ResourceNotFoundException;
use PhrameCms\Mcp\Protocol\ResourceContent;
use PhrameCms\Mcp\Protocol\ResourceDefinition;

final readonly class LogResourceProvider implements McpResourceProviderInterface
{
    public const string RECENT_URI = 'phrame://logs/recent';
    public const int DEFAULT_LIMIT = 50;

    private const int JSON_ENCODE_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(
        private OperationRegistry $operationRegistry,
        private OperationBus $operationBus,
        private int $defaultLimit = self::DEFAULT_LIMIT,
        private ?PolicyEnforcerInterface $policyEnforcer = null,
    ) {
        if ($defaultLimit < LogQuery::MIN_LIMIT || $defaultLimit > LogQuery::MAX_LIMIT) {
            throw new InvalidArgumentException(sprintf(
                'Default log resource limit must be between %d and %d, got %d.',
                LogQuery::MIN_LIMIT,
                LogQuery::MAX_LIMIT,
                $defaultLimit,
            ));
        }
    }

    public function listResources(ActorInterface $actor): array
    {
        if (!$this->operationRegistry->has(LogListOperation::NAME)) {
            return [];
        }

        if ($this->policyEnforcer !== null) {
            $metadata = $this->operationRegistry->get(LogListOperation::NAME)->metadata();

            if ($this->policyEnforcer instanceof OperationVisibilityEnforcerInterface) {
                if (!$this->policyEnforcer->canDiscover($actor, $metadata)) {
                    return [];
                }
            } else {
                try {
                    $this->policyEnforcer->assertAllowed(
                        $actor,
                        $metadata->name,
                        $metadata->requiredPermissions,
                    );
                } catch (AuthorizationException) {
                    return [];
                }
            }
        }

        return [
            new ResourceDefinition(
                uri: self::RECENT_URI,
                name: 'Recent System Logs',
                description: 'Latest redacted warning-and-above operational system log entries.',
                mimeType: 'application/json',
            ),
        ];
    }

    public function supports(string $uri): bool
    {
        return $uri === self::RECENT_URI;
    }

    public function read(string $uri, ActorInterface $actor): ResourceContent
    {
        if ($uri !== self::RECENT_URI) {
            throw ResourceNotFoundException::forUri($uri);
        }

        $result = $this->operationBus->execute(new OperationRequest(
            operation: LogListOperation::NAME,
            input: [
                'limit' => $this->defaultLimit,
                'min_level' => 'warning',
            ],
            context: new ExecutionContext(
                actor: $actor,
                correlationId: 'mcp-log-' . bin2hex(random_bytes(8)),
            ),
        ));

        return new ResourceContent(
            uri: $uri,
            mimeType: 'application/json',
            text: json_encode($result->data, self::JSON_ENCODE_FLAGS),
        );
    }
}
