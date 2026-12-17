<?php

declare(strict_types=1);

// Shows what a line can be refilled with, then refills it.
// THE REFILL CHARGES THE ACCOUNT: run it with the keys of a sandbox account.
//
//   php examples/refill.php <iccid> <megabytes>

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Exception\NotFoundException;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\RequestOptions;

/** @var Esimba $esimba */
$esimba ??= require __DIR__ . '/bootstrap.php';
/** @var string $iccid */
$iccid ??= (string) ($argv[1] ?? '');
// An amount that is not a whole number must not be read as one: "100mb" would refill 100 megabytes.
/** @var int|null $megabytes */
$megabytes ??= filter_var($argv[2] ?? 1024, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
if ($megabytes === null) {
    echo "The megabytes must be a whole number\n";

    return;
}

// A read charges nothing, so its refusal is final and may be told by its class.
try {
    $refills = $esimba->lines()->availableRefills($iccid);
} catch (InvalidArgumentException $e) {
    echo 'Wrong argument: ', $e->getMessage(), "\n";

    return;
} catch (NotFoundException $e) {
    echo 'No such line on this account: ', $e->getMessage(), "\n";

    return;
} catch (EsimbaException $e) {
    echo 'Could not read the refills: ', $e->getMessage(), "\n";

    return;
}

echo 'Available refills: ', json_encode($refills->toArray()), "\n";

// One key for one refill of one line, saved before the call. Never the same key for two lines:
// the server refuses the second with idempotency_key_mismatch and refills nothing.
$key = Esimba::newIdempotencyKey();

try {
    $refill = $esimba->lines()->refill($iccid, amountMb: $megabytes, options: new RequestOptions(idempotencyKey: $key));

    echo 'Refilled. Request id: ', $refill->requestId() ?? 'none', "\n";
} catch (InvalidArgumentException $e) {
    echo 'Wrong argument: ', $e->getMessage(), "\n";
} catch (EsimbaException $e) {
    // The refill charges, so the class of the refusal does not tell whether it happened: a line
    // may be refused as blocked after the money is taken. Only certainlyNotPerformed() tells.
    if ($e->certainlyNotPerformed()) {
        echo 'Not refilled: ', $e->getMessage(), "\n";
    } else {
        echo 'Outcome unknown, look at the line first: ', $e->getMessage(), "\n";
        echo 'Key of the call: ', $key, "\n";
    }
}
