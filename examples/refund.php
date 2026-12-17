<?php

declare(strict_types=1);

// Asks for a refund of one or several eSIM lines.
//
//   php examples/refund.php "Ordered by mistake" <iccid> [<iccid> ...]

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Exception\LineStateException;
use Esimba\Sdk\Exception\NotFoundException;
use Esimba\Sdk\Exception\PermissionException;
use Esimba\Sdk\Esimba;

/** @var Esimba $esimba */
$esimba ??= require __DIR__ . '/bootstrap.php';
/** @var string $reason */
$reason ??= (string) ($argv[1] ?? '');
// ICCIDs are strings: a number of 19 or 20 digits does not fit an integer.
/** @var list<string> $iccids */
$iccids ??= array_slice($argv ?? [], 2);

try {
    $refund = $esimba->refunds()->create($iccids, $reason);

    echo 'Refund request: ', $refund['refund_id'], ', status: ', $refund['status'], "\n";
} catch (InvalidArgumentException $e) {
    // A mistake in the arguments: nothing was sent.
    echo 'Wrong argument: ', $e->getMessage(), "\n";
    echo 'Usage: php examples/refund.php "reason" <iccid> [<iccid> ...]', "\n";
} catch (NotFoundException $e) {
    echo 'One of the lines is not on this account: ', $e->getMessage(), "\n";
} catch (LineStateException $e) {
    echo 'A refund of one of the lines is already being processed: ', $e->getMessage(), "\n";
} catch (PermissionException $e) {
    echo 'This account may not ask for refunds: ', $e->getMessage(), "\n";
} catch (EsimbaException $e) {
    echo 'Failed: ', $e->getMessage(), "\n";
}
