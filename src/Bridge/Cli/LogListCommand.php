<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Bridge\Cli;

use PhrameCms\Cli\Command\CliActor;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Logging\Formatter\SafeLineFormatter;
use PhrameCms\Logging\Model\LogQuery;
use PhrameCms\Logging\Operation\LogListOperation;

final readonly class LogListCommand implements CommandInterface
{
    public function __construct(
        private OperationBus $operationBus,
    ) {}

    public function name(): string
    {
        return 'log:list';
    }

    public function description(): string
    {
        return 'List redacted operational system log entries with optional filters';
    }

    /**
     * @return list<ArgumentDefinition>
     */
    public function arguments(): array
    {
        return [];
    }

    /**
     * @return list<OptionDefinition>
     */
    public function options(): array
    {
        return [
            new OptionDefinition('channel', null, 'Filter by subsystem channel name', acceptsValue: true),
            new OptionDefinition('level', null, 'Filter by exact PSR-3 level', acceptsValue: true),
            new OptionDefinition('min-level', null, 'Filter by minimum PSR-3 level', acceptsValue: true),
            new OptionDefinition('correlation-id', null, 'Filter by correlation ID', acceptsValue: true),
            new OptionDefinition('transport', null, 'Filter by transport (http, mcp, cli, internal)', acceptsValue: true),
            new OptionDefinition('search', null, 'Substring search across log messages', acceptsValue: true),
            new OptionDefinition('limit', 'l', 'Maximum entries to display (1..200)', acceptsValue: true, default: (string) LogQuery::DEFAULT_LIMIT),
            new OptionDefinition('offset', null, 'Pagination offset', acceptsValue: true, default: '0'),
        ];
    }

    public function execute(CliInput $input, CliOutputInterface $output): ExitCode
    {
        $limit = self::parseIntOption($input, 'limit', LogQuery::DEFAULT_LIMIT);
        $offset = self::parseIntOption($input, 'offset', 0);

        if ($limit === null || $offset === null) {
            $message = 'Options --limit and --offset must be integers.';

            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError($limit === null ? '/limit' : '/offset', $message, 'type'),
                ]),
                $message,
            );
        }

        $payload = [
            'limit' => $limit,
            'offset' => $offset,
        ];

        foreach ([
            'channel' => 'channel',
            'level' => 'level',
            'min-level' => 'min_level',
            'correlation-id' => 'correlation_id',
            'transport' => 'transport',
            'search' => 'search',
        ] as $optionName => $inputKey) {
            $val = $input->option($optionName);
            if (is_string($val) && trim($val) !== '') {
                $payload[$inputKey] = trim($val);
            }
        }

        $result = $this->operationBus->execute(new OperationRequest(
            operation: LogListOperation::NAME,
            input: $payload,
            context: new ExecutionContext(
                actor: new CliActor('cli', ActorType::Human, [LogListOperation::PERMISSION_READ]),
                correlationId: 'cli-' . bin2hex(random_bytes(8)),
            ),
        ));

        if ($output->isJsonMode()) {
            $output->json($result->data);

            return ExitCode::Ok;
        }

        $available = (bool) ($result->data['available'] ?? false);
        if (!$available) {
            $output->writeln('No queryable log store is enabled (logs may be streaming to stderr/syslog only).');

            return ExitCode::Ok;
        }

        $records = is_array($result->data['records'] ?? null) ? $result->data['records'] : [];
        if ($records === []) {
            $output->writeln('No matching log entries found.');

            return ExitCode::Ok;
        }

        $rows = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }

            $rows[] = [
                SafeLineFormatter::sanitize(is_string($record['timestamp'] ?? null) ? $record['timestamp'] : ''),
                SafeLineFormatter::sanitize(strtoupper(is_string($record['level'] ?? null) ? $record['level'] : '')),
                SafeLineFormatter::sanitize(is_string($record['channel'] ?? null) ? $record['channel'] : ''),
                SafeLineFormatter::sanitize(is_string($record['correlation_id'] ?? null) ? $record['correlation_id'] : '-'),
                SafeLineFormatter::sanitize(is_string($record['message'] ?? null) ? $record['message'] : ''),
            ];
        }

        $output->table(['Timestamp', 'Level', 'Channel', 'Correlation ID', 'Message'], $rows);

        return ExitCode::Ok;
    }

    private static function parseIntOption(CliInput $input, string $name, int $default): ?int
    {
        $raw = $input->option($name);
        if ($raw === null || $raw === '') {
            return $default;
        }

        if (!is_string($raw)) {
            return null;
        }

        $parsed = filter_var(trim($raw), FILTER_VALIDATE_INT);

        return is_int($parsed) ? $parsed : null;
    }
}
