<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit\Support;

final class WarningsAsExceptions
{
    /**
     * Runs the call the way a framework runs an application: a warning is thrown as an ErrorException.
     * A field of an answer read plainly inside the SDK then ends the call with that exception in
     * place of the SDK's own.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    public static function run(\Closure $call): mixed
    {
        set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $level, $file, $line);
        });

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
