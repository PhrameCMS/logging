<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests\Error;

use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Logging\Error\PhpErrorHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

final class PhpErrorHandlerTest extends TestCase
{
    public function testMapsSeveritiesRespectsAtSuppressionAndChainsPreviousHandler(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        $factory = new class ($logger) implements LoggerChannelFactoryInterface {
            /** @var list<string> */
            public array $channels = [];

            public function __construct(private readonly LoggerInterface $logger) {}

            public function channel(string $channel): LoggerInterface
            {
                $this->channels[] = $channel;

                return $this->logger;
            }
        };

        $chainedCalls = 0;
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$chainedCalls): bool {
            ++$chainedCalls;

            return true;
        });

        $originalReporting = error_reporting(E_ALL);
        $handler = new PhpErrorHandler($factory, debug: false);
        try {
            self::assertFalse($handler->isRegistered());
            $handler->register();
            $handler->register(); // idempotent
            self::assertTrue($handler->isRegistered());

            // Non-suppressed errors
            self::assertTrue($handler->handleError(E_USER_DEPRECATED, 'old api', '/app/a.php', 10));
            self::assertTrue($handler->handleError(E_USER_NOTICE, 'some notice', '/app/a.php', 11));
            self::assertTrue($handler->handleError(E_USER_WARNING, 'some warning', '/app/a.php', 12));
            self::assertTrue($handler->handleError(E_USER_ERROR, 'some error', '/app/a.php', 13));

            // @ suppression respected
            $previousReporting = error_reporting(0);
            try {
                self::assertFalse($handler->handleError(E_USER_WARNING, 'suppressed', '/app/a.php', 14));
            } finally {
                error_reporting($previousReporting);
            }

            $handler->unregister();
            $handler->unregister(); // idempotent
            self::assertFalse($handler->isRegistered());
        } finally {
            if ($handler->isRegistered()) {
                $handler->unregister();
            }
            restore_error_handler();
            error_reporting($originalReporting);
        }

        self::assertSame(4, $chainedCalls);
        self::assertCount(4, $logger->records);
        self::assertSame(LogLevel::NOTICE, $logger->records[0]['level']);
        self::assertSame(LogLevel::NOTICE, $logger->records[1]['level']);
        self::assertSame(LogLevel::WARNING, $logger->records[2]['level']);
        self::assertSame(LogLevel::ERROR, $logger->records[3]['level']);
        self::assertSame(['php', 'php', 'php', 'php'], $factory->channels);

        // Debug mode promotes deprecations to warning
        $debugReporting = error_reporting(E_ALL);
        try {
            $debugHandler = new PhpErrorHandler($factory, debug: true);
            self::assertFalse($debugHandler->handleError(E_DEPRECATED, 'debug-dep', '/app/b.php', 20));
        } finally {
            error_reporting($debugReporting);
        }
        self::assertSame(LogLevel::WARNING, $logger->records[4]['level']);
    }

    public function testHandleShutdownLogsFatalErrorsAtCriticalAndIgnoresNonFatal(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        $factory = new readonly class ($logger) implements LoggerChannelFactoryInterface {
            public function __construct(private LoggerInterface $logger) {}

            public function channel(string $channel): LoggerInterface
            {
                return $this->logger;
            }
        };

        $handler = new PhpErrorHandler($factory);

        // Non-fatal ignored
        $handler->handleShutdown(['type' => E_WARNING, 'message' => 'warn', 'file' => '/a.php', 'line' => 1]);
        self::assertCount(0, $logger->records);

        // Fatal logged at critical
        $handler->handleShutdown(['type' => E_ERROR, 'message' => 'Allowed memory size exhausted', 'file' => '/a.php', 'line' => 42]);
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::CRITICAL, $logger->records[0]['level']);
        self::assertSame('Allowed memory size exhausted', $logger->records[0]['message']);
        self::assertSame([
            'severity' => E_ERROR,
            'file' => '/a.php',
            'line' => 42,
            'fatal' => true,
        ], $logger->records[0]['context']);
    }
}
