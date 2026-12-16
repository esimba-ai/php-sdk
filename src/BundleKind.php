<?php

declare(strict_types=1);

namespace Esimba\Sdk;

/**
 * The kind of bundle to pick when a line is ordered by country instead of by a bundle id.
 */
enum BundleKind: string
{
    case Lifetime = 'lifetime';
    case Travel = 'travel';
}
