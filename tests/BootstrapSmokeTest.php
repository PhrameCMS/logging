<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests;

use Monolog\Logger;
use PhrameCms\Core\Kernel;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class BootstrapSmokeTest extends TestCase
{
    public function testDependenciesLoadCleanly(): void
    {
        self::assertTrue(class_exists(Kernel::class));
        self::assertTrue(class_exists(Logger::class));
        self::assertTrue(interface_exists(LoggerInterface::class));
    }
}
