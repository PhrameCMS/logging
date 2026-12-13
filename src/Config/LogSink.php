<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Config;

enum LogSink: string
{
    case Stderr = 'stderr';
    case File = 'file';
    case Syslog = 'syslog';
    case Db = 'db';
    case Null = 'null';
}
