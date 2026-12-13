<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Config;

enum LogFormat: string
{
    case Auto = 'auto';
    case Json = 'json';
    case Line = 'line';
}
