<?php

declare(strict_types=1);

namespace Esimba\Sdk;

/**
 * The kinds of bundles `GET /bundles/{type}` can list.
 */
enum BundleType: string
{
    case Country = 'country';
    case Regional = 'regional';
    case Global = 'global';
    case Lifetime = 'lifetime';
    case Physical = 'physical';
    case Unlimited = 'unlimited';
}
