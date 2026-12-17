<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Http\ErrorParser;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\Testing\FakeTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionObject;
use ReflectionParameter;

/**
 * The tables of the README are what a partner writes code from, so they are held to the code:
 * a method renamed or a refusal code moved to another class fails here until the README says so.
 */
final class ReadmeTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function services(): iterable
    {
        foreach (['bundles', 'account', 'lines', 'orders', 'refunds', 'sandbox'] as $service) {
            yield $service => [$service];
        }
    }

    #[DataProvider('services')]
    public function testTheMethodTableOfAServiceIsTheServiceItself(string $service): void
    {
        $documented = self::documentedMethods($service);
        $real = [];
        foreach ((new ReflectionObject(self::service($service)))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (! $method->isConstructor() && ! $method->isStatic()) {
                // $options, the last argument of every method, is left out of every row.
                $real[$method->getName()] = array_map(
                    self::asTheReadmeWritesIt(...),
                    array_values(array_filter($method->getParameters(), static fn (ReflectionParameter $p): bool => $p->getName() !== 'options')),
                );
            }
        }

        $names = array_keys($documented);
        $realNames = array_keys($real);
        sort($names);
        sort($realNames);
        self::assertSame($realNames, $names, 'The methods of ' . $service . '() and the rows of its table in the README differ');

        foreach ($documented as $method => $arguments) {
            self::assertSame(
                $real[$method],
                $arguments,
                $service . '()->' . $method . '(): the arguments in the README (their types, names, order and defaults) are not those of the code',
            );
        }
    }

    /**
     * An argument the way a row of the README writes it: the type without its namespace, the name,
     * and the default when it is not null (a "?" in front of the type already says "may be left out").
     */
    private static function asTheReadmeWritesIt(ReflectionParameter $parameter): string
    {
        $type = (string) preg_replace('/(?:\w+\\\\)+/', '', (string) $parameter->getType());
        $text = $type . ' $' . $parameter->getName();

        if ($parameter->isDefaultValueAvailable() && $parameter->getDefaultValue() !== null) {
            $default = $parameter->getDefaultValue();
            $text .= ' = ' . ($default instanceof \UnitEnum ? (new \ReflectionClass($default))->getShortName() . '::' . $default->name : var_export($default, true));
        }

        return $text;
    }

    public function testTheTableOfErrorClassesIsTheParsersOwn(): void
    {
        $section = self::between('## Errors', "\n## ");
        preg_match_all('/^\| `(\w+Exception)` \| (.*?) \|/m', $section, $rows, PREG_SET_ORDER);

        $documented = [];
        foreach ($rows as [, $class, $codes]) {
            preg_match_all('/`([a-z_]+)`/', $codes, $found);
            foreach ($found[1] as $code) {
                self::assertArrayNotHasKey($code, $documented, $code . ' is in two rows of the README');
                $documented[$code] = 'Esimba\\Sdk\\Exception\\' . $class;
            }
        }

        $real = ErrorParser::CLASS_BY_CODE;
        ksort($documented);
        ksort($real);

        self::assertSame($real, $documented);
    }

    /**
     * The rows of one service's table: method name to its arguments, each as the row writes it.
     *
     * @return array<string, list<string>>
     */
    private static function documentedMethods(string $service): array
    {
        $section = self::between('`$esimba->' . $service . '()`', "\n##");
        preg_match_all('/^\| `(\w+)\(([^`]*)\)`/m', $section, $rows, PREG_SET_ORDER);
        self::assertNotSame([], $rows, 'No table of methods for ' . $service . '() in the README');

        $methods = [];
        foreach ($rows as [, $method, $arguments]) {
            self::assertArrayNotHasKey($method, $methods, $service . '()->' . $method . '() has two rows in the README');
            // "\|" is how a table of Markdown writes the "|" of a type such as DateTimeInterface|string.
            $arguments = trim(str_replace('\\|', '|', $arguments));
            $methods[$method] = $arguments === '' ? [] : array_map(trim(...), explode(',', $arguments));
        }

        return $methods;
    }

    private static function service(string $name): object
    {
        $esimba = Esimba::fake(new FakeTransport());

        return match ($name) {
            'bundles' => $esimba->bundles(),
            'account' => $esimba->account(),
            'lines' => $esimba->lines(),
            'orders' => $esimba->orders(),
            'refunds' => $esimba->refunds(),
            'sandbox' => $esimba->sandbox(),
            default => self::fail('No such service: ' . $name),
        };
    }

    private static function between(string $start, string $end): string
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');
        $from = strpos($readme, $start);
        self::assertNotFalse($from, 'The README has no "' . $start . '"');
        $to = strpos($readme, $end, $from + strlen($start));

        return substr($readme, $from, $to === false ? null : $to - $from);
    }
}
