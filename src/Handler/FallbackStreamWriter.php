<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Handler;

use Closure;
use DateTimeZone;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Logging\Formatter\SafeLineFormatter;
use PhrameCms\Logging\Processor\SecretRedactionProcessor;
use Psr\Clock\ClockInterface;

final readonly class FallbackStreamWriter
{
    /** @var Closure(string): void */
    private Closure $writer;

    /**
     * @param (callable(string): void)|null $writer
     */
    public function __construct(
        ?callable $writer = null,
        private ClockInterface $clock = new SystemClock(),
    ) {
        $this->writer = $writer !== null
            ? $writer(...)
            : static function (string $line): void {
                $stream = @fopen('php://stderr', 'wb');
                if ($stream !== false) {
                    @fwrite($stream, $line);
                    @fflush($stream);
                    @fclose($stream);
                }
            };
    }

    public function warn(string $message): void
    {
        $timestamp = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
        $scrubbed = SecretRedactionProcessor::scrubString($message);
        $line = sprintf('[%s] logging.WARNING: %s', $timestamp, SafeLineFormatter::sanitize($scrubbed)) . "\n";

        ($this->writer)($line);
    }
}
