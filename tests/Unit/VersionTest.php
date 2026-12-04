<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Esimba;
use PHPUnit\Framework\TestCase;

final class VersionTest extends TestCase
{
    public function testTheVersionIsTheNewestOneInTheChangelog(): void
    {
        preg_match('/^## (\d+\.\d+\.\d+)\b/m', (string) file_get_contents(dirname(__DIR__, 2) . '/CHANGELOG.md'), $newest);

        // The version goes to the server in the User-Agent of every request: it must name the release.
        self::assertSame($newest[1] ?? null, Esimba::VERSION, 'Raise Esimba::VERSION together with a new section of CHANGELOG.md');
    }
}
