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
use PhrameCms\Logging\Operation\LogPruneOperation;

final readonly class LogPruneCommand implements CommandInterface
{
    public function __construct(
        private OperationBus $operationBus,
    ) {}

    public function name(): string
    {
        return 'log:prune';
    }

    public function description(): string
    {
        return 'Prune expired operational log files and database ring-buffer rows';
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
            new OptionDefinition('older-than-days', null, 'Delete entries/files older than N days (1..365)', acceptsValue: true),
            new OptionDefinition('max-rows', null, 'Cap database ring-buffer row count (100..100000)', acceptsValue: true),
            new OptionDefinition('dry-run', null, 'Preview prune counts without deleting files or rows', acceptsValue: false),
        ];
    }

    public function execute(CliInput $input, CliOutputInterface $output): ExitCode
    {
        $payload = [];

        $rawDays = $input->option('older-than-days');
        if (is_string($rawDays) && trim($rawDays) !== '') {
            $parsed = filter_var(trim($rawDays), FILTER_VALIDATE_INT);
            if (!is_int($parsed)) {
                $message = 'Option --older-than-days must be an integer.';

                throw ValidationException::fromResult(
                    ValidationResult::invalid([new ValidationError('/older-than-days', $message, 'type')]),
                    $message,
                );
            }
            $payload['older_than_days'] = $parsed;
        }

        $rawMaxRows = $input->option('max-rows');
        if (is_string($rawMaxRows) && trim($rawMaxRows) !== '') {
            $parsed = filter_var(trim($rawMaxRows), FILTER_VALIDATE_INT);
            if (!is_int($parsed)) {
                $message = 'Option --max-rows must be an integer.';

                throw ValidationException::fromResult(
                    ValidationResult::invalid([new ValidationError('/max-rows', $message, 'type')]),
                    $message,
                );
            }
            $payload['max_rows'] = $parsed;
        }

        $dryRun = $input->option('dry-run') === true;

        $result = $this->operationBus->execute(new OperationRequest(
            operation: LogPruneOperation::NAME,
            input: $payload,
            context: new ExecutionContext(
                actor: new CliActor('cli', ActorType::Human, [LogPruneOperation::PERMISSION_ADMIN]),
                correlationId: 'cli-' . bin2hex(random_bytes(8)),
                dryRun: $dryRun,
            ),
        ));

        if ($output->isJsonMode()) {
            $output->json($result->data);

            return ExitCode::Ok;
        }

        $filesPruned = is_int($result->data['files_pruned'] ?? null) ? $result->data['files_pruned'] : 0;
        $dbRowsPruned = is_int($result->data['db_rows_pruned'] ?? null) ? $result->data['db_rows_pruned'] : 0;
        $prefix = $dryRun ? '[dry-run] Would prune' : 'Pruned';

        $output->writeln(sprintf('%s %d log file(s) and %d database row(s).', $prefix, $filesPruned, $dbRowsPruned));

        return ExitCode::Ok;
    }
}
