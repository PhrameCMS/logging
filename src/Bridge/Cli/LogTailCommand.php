<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Bridge\Cli;

use InvalidArgumentException;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Contract\LogReaderInterface;
use PhrameCms\Logging\Formatter\SafeLineFormatter;
use PhrameCms\Logging\Model\LogEntry;
use PhrameCms\Logging\Model\LogQuery;

final readonly class LogTailCommand implements CommandInterface
{
    public const int DEFAULT_LINES = 50;
    public const int DEFAULT_MAX_SEEN = 1_000;

    public function __construct(
        private LogReaderInterface $reader,
        private int $pollIntervalMicroseconds = 500_000,
        private ?int $maxFollowPolls = null,
        private int $maxSeenEntries = self::DEFAULT_MAX_SEEN,
    ) {}

    public function name(): string
    {
        return 'log:tail';
    }

    public function description(): string
    {
        return 'Display the latest operational system log entries (with optional --follow polling)';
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
            new OptionDefinition('lines', null, 'Number of recent lines to display (1..200)', acceptsValue: true, default: (string) self::DEFAULT_LINES),
            new OptionDefinition('min-level', null, 'Minimum PSR-3 severity level', acceptsValue: true),
            new OptionDefinition('channel', null, 'Filter by subsystem channel', acceptsValue: true),
            new OptionDefinition('correlation-id', null, 'Filter by correlation ID', acceptsValue: true),
            new OptionDefinition('follow', 'f', 'Poll for newly appended log entries', acceptsValue: false),
        ];
    }

    public function execute(CliInput $input, CliOutputInterface $output): ExitCode
    {
        $rawLines = $input->option('lines');
        $lines = self::DEFAULT_LINES;
        if (is_string($rawLines) && trim($rawLines) !== '') {
            $parsed = filter_var(trim($rawLines), FILTER_VALIDATE_INT);
            if (!is_int($parsed) || $parsed < LogQuery::MIN_LIMIT || $parsed > LogQuery::MAX_LIMIT) {
                $message = sprintf('Option --lines must be an integer between %d and %d.', LogQuery::MIN_LIMIT, LogQuery::MAX_LIMIT);

                throw ValidationException::fromResult(
                    ValidationResult::invalid([new ValidationError('/lines', $message, 'range')]),
                    $message,
                );
            }
            $lines = $parsed;
        }

        $minLevel = null;
        $rawMinLevel = $input->option('min-level');
        if (is_string($rawMinLevel) && trim($rawMinLevel) !== '') {
            try {
                $minLevel = LoggingConfig::parseLevel($rawMinLevel);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::fromResult(
                    ValidationResult::invalid([new ValidationError('/min-level', $e->getMessage(), 'enum')]),
                    $e->getMessage(),
                );
            }
        }

        $channel = self::optionalString($input, 'channel');
        $correlationId = self::optionalString($input, 'correlation-id');
        $follow = $input->option('follow') === true;

        $query = new LogQuery(
            limit: $lines,
            offset: 0,
            minLevel: $minLevel,
            channel: $channel,
            correlationId: $correlationId,
        );

        $initial = $this->reader->query($query);
        if (!$initial->available) {
            if ($output->isJsonMode()) {
                $output->json(['available' => false, 'source' => $initial->source, 'records' => []]);
            } else {
                $output->writeln('No queryable log store is enabled (logs may be streaming to stderr/syslog only).');
            }

            return ExitCode::Ok;
        }

        // Render oldest -> newest for natural tail reading
        $ordered = array_reverse($initial->records);

        if ($output->isJsonMode()) {
            $output->json([
                'available' => true,
                'source' => $initial->source,
                'records' => array_map(static fn(LogEntry $e): array => $e->toArray(), $ordered),
            ]);

            return ExitCode::Ok;
        }

        $maxSeen = max($this->maxSeenEntries, $lines * 4);
        $seen = [];
        foreach ($ordered as $entry) {
            $seen[self::fingerprint($entry)] = true;
            $output->writeln(self::formatEntry($entry));
        }

        if (!$follow) {
            return ExitCode::Ok;
        }

        $polls = 0;
        while ($this->maxFollowPolls === null || $polls < $this->maxFollowPolls) {
            if ($this->pollIntervalMicroseconds > 0) {
                usleep($this->pollIntervalMicroseconds);
            }

            ++$polls;
            $batch = array_reverse($this->reader->query($query)->records);
            foreach ($batch as $entry) {
                $fp = self::fingerprint($entry);
                if (isset($seen[$fp])) {
                    continue;
                }
                $seen[$fp] = true;
                $output->writeln(self::formatEntry($entry));
            }

            if (count($seen) > $maxSeen) {
                $seen = array_slice($seen, -$maxSeen, null, true);
            }
        }

        return ExitCode::Ok;
    }

    private static function optionalString(CliInput $input, string $name): ?string
    {
        $val = $input->option($name);
        if (!is_string($val)) {
            return null;
        }

        $trimmed = trim($val);

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function fingerprint(LogEntry $entry): string
    {
        return hash(
            'xxh128',
            ($entry->id ?? '')
            . "\0" . $entry->timestamp
            . "\0" . $entry->channel
            . "\0" . $entry->level
            . "\0" . ($entry->correlationId ?? '')
            . "\0" . $entry->message,
        );
    }

    private static function formatEntry(LogEntry $entry): string
    {
        $corr = $entry->correlationId !== null
            ? ' [corr=' . SafeLineFormatter::sanitize($entry->correlationId) . ']'
            : '';

        return sprintf(
            '[%s] %s.%s: %s%s',
            SafeLineFormatter::sanitize($entry->timestamp),
            SafeLineFormatter::sanitize($entry->channel),
            SafeLineFormatter::sanitize(strtoupper($entry->level)),
            SafeLineFormatter::sanitize($entry->message),
            $corr,
        );
    }
}
