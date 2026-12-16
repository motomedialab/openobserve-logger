<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Enums;

enum Outcome: string
{
    case Success = 'success';
    case HttpError = 'http_error';
    case ConnectionFailed = 'connection_failed';
}
