<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Model;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Monolog\Level;
use PhrameCms\Logging\Config\LoggingConfig;

final readonly class LogQuery
{
    public const int DEFAULT_LIMIT = 50;
    public const int MIN_LIMIT = 1;
    public const int MAX_LIMIT = 200;

    public function __construct(
        public int $limit = self::DEFAULT_LIMIT,
        public int $offset = 0,
        public ?Level $level = null,
        public ?Level $minLevel = null,
        public ?string $channel = null,
        public ?string $correlationId = null,
        public ?string $transport = null,
        public ?string $actorId = null,
        public ?string $operation = null,
        public ?string $search = null,
        public ?DateTimeImmutable $since = null,
        public ?DateTimeImmutable $until = null,
    ) {
        if ($this->limit < self::MIN_LIMIT || $this->limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException(sprintf(
                'Log query limit must be between %d and %d, got %d.',
                self::MIN_LIMIT,
                self::MAX_LIMIT,
                $this->limit,
            ));
        }

        if ($this->offset < 0) {
            throw new InvalidArgumentException(sprintf(
                'Log query offset must be a non-negative integer, got %d.',
                $this->offset,
            ));
        }
    }

    public function matchesEntry(LogEntry $entry): bool
    {
        if ($this->level !== null && strtolower($entry->level) !== strtolower($this->level->name)) {
            return false;
        }

        if ($this->minLevel !== null) {
            try {
                $entryLevel = LoggingConfig::parseLevel($entry->level);
            } catch (InvalidArgumentException) {
                return false;
            }

            if ($entryLevel->value < $this->minLevel->value) {
                return false;
            }
        }

        if ($this->channel !== null && $entry->channel !== $this->channel) {
            return false;
        }

        if ($this->correlationId !== null && $entry->correlationId !== $this->correlationId) {
            return false;
        }

        if ($this->transport !== null && $entry->transport !== $this->transport) {
            return false;
        }

        if ($this->actorId !== null && $entry->actorId !== $this->actorId) {
            return false;
        }

        if ($this->operation !== null && $entry->operation !== $this->operation) {
            return false;
        }

        if ($this->search !== null && $this->search !== '' && stripos($entry->message, $this->search) === false) {
            return false;
        }

        if ($this->since !== null || $this->until !== null) {
            try {
                $entryTime = (new DateTimeImmutable($entry->timestamp))->setTimezone(new DateTimeZone('UTC'));
            } catch (\Throwable) {
                return false;
            }

            if ($this->since !== null && $entryTime < $this->since->setTimezone(new DateTimeZone('UTC'))) {
                return false;
            }

            if ($this->until !== null && $entryTime > $this->until->setTimezone(new DateTimeZone('UTC'))) {
                return false;
            }
        }

        return true;
    }
}
