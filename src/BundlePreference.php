<?php

declare(strict_types=1);

namespace Esimba\Sdk;

/**
 * Which bundle the server picks when several fit an order by country.
 */
enum BundlePreference: string
{
    case Default = 'default';
    case Fastest = 'fastest';
    case Cheapest = 'cheapest';
}
