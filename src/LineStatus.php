<?php

declare(strict_types=1);

namespace Esimba\Sdk;

/**
 * What the list of lines can be narrowed to. The same ids come from `GET /lines/filter_data`.
 */
enum LineStatus: int
{
    case Registered = 1;
    case Activated = 2;
    case Deactivated = 3;
}
