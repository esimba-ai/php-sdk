<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

use Esimba\Sdk\Http\QueryStrings;

/**
 * What an HTTP client, or a Transport of your own, threw: the cause of a TransportException, in
 * its getPrevious(). It is kept as text and is never thrown.
 *
 * The exception itself is not kept. A PSR-18 client's exception gives out the request it failed
 * on, and its stack trace has that request among the arguments of the calls: either way the API
 * keys in the request's headers would be shown by anything that prints the failure whole
 * (print_r(), a debugger's dump). What stays is the class of what was thrown, its words with the
 * query strings cut, its code, and where it was thrown without the arguments of the calls.
 */
final class TransportCause extends \RuntimeException
{
    private function __construct(
        string $message,
        int $code,
        private readonly string $thrownClass,
        private readonly string $thrownTrace,
        ?self $previous,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * The parameter is sensitive because this call is in the stack trace of the object it makes:
     * the exception it is given would otherwise be printed with that trace.
     */
    public static function of(#[\SensitiveParameter] \Throwable $thrown): self
    {
        $class = self::nameOf($thrown);
        $code = $thrown->getCode();
        $previous = $thrown->getPrevious();

        return new self(
            $class . ': ' . QueryStrings::cutFromText($thrown->getMessage()),
            is_int($code) ? $code : 0,
            $class,
            self::framesOf($thrown),
            $previous === null ? null : self::of($previous),
        );
    }

    /** The class of what was thrown, such as "GuzzleHttp\Exception\ConnectException". */
    public function thrownClass(): string
    {
        return $this->thrownClass;
    }

    /**
     * Where it was thrown and the calls that led there, one per line, without their arguments.
     * getTrace() of this object is another thing: the way to the place in the SDK that kept the cause.
     */
    public function thrownTrace(): string
    {
        return $this->thrownTrace;
    }

    private static function nameOf(\Throwable $thrown): string
    {
        // A class without a name is called by its parent, then a zero byte and the file it is in.
        $class = $thrown::class;
        $mark = strpos($class, '@anonymous');

        return $mark === false ? $class : substr($class, 0, $mark) . '@anonymous';
    }

    private static function framesOf(\Throwable $thrown): string
    {
        $lines = ['thrown in ' . $thrown->getFile() . '(' . $thrown->getLine() . ')'];
        foreach ($thrown->getTrace() as $number => $frame) {
            $lines[] = sprintf(
                '#%d %s: %s%s%s()',
                $number,
                isset($frame['file'], $frame['line']) ? $frame['file'] . '(' . $frame['line'] . ')' : '[internal function]',
                isset($frame['class']) ? self::withoutFile($frame['class']) : '',
                $frame['type'] ?? '',
                self::withoutFile($frame['function']),
            );
        }

        return implode("\n", $lines);
    }

    /** The name of a class or a closure without the zero byte and the file that follow "@anonymous". */
    private static function withoutFile(string $name): string
    {
        $mark = strpos($name, "\0");

        return $mark === false ? $name : substr($name, 0, $mark);
    }
}
