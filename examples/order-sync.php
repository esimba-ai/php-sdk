<?php

declare(strict_types=1);

// Orders one eSIM line and answers with what the phone needs to install it.
// THIS CHARGES THE ACCOUNT: run it with the keys of a sandbox account.
//
//   php examples/order-sync.php <bundle id> [megabytes]
//
// A call that charges waits up to 90 seconds and longer: run it from a console command or a queue
// job, not inside a web request.

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\LineOrder;
use Esimba\Sdk\RequestOptions;

/** @var Esimba $esimba */
$esimba ??= require __DIR__ . '/bootstrap.php';
/** @var int $bundleId */
$bundleId ??= (int) ($argv[1] ?? 0);
/** @var int $megabytes */
$megabytes ??= (int) ($argv[2] ?? 1024);

// One key for one order. In your application make it when the customer pays and save it with your
// record of the order BEFORE the call: a job that is run again then repeats the same order instead
// of placing a second one. The README shows the whole pattern.
/** @var string $key */
$key ??= Esimba::newIdempotencyKey();

try {
    $order = $esimba->orders()->create(
        LineOrder::forBundle($bundleId, refillMb: $megabytes),
        new RequestOptions(idempotencyKey: $key),
    );

    echo 'ICCID: ', $order['sim_card']['iccid'], "\n";
    echo 'Install code: ', $order['sim_card']['lpa_code'], "\n";
} catch (InvalidArgumentException $e) {
    // A mistake in the arguments: nothing was sent.
    echo 'Wrong argument: ', $e->getMessage(), "\n";
} catch (EsimbaException $e) {
    if ($e->certainlyNotPerformed()) {
        // Nothing was ordered and nothing was charged: the call may be made again.
        echo 'Not ordered: ', $e->getMessage(), "\n";
    } else {
        // Unknown: the order may have gone through. Look at the account's lines and transactions
        // before ordering again, and keep the key for support.
        echo 'Outcome unknown: ', $e->getMessage(), "\n";
        echo 'Key of the call: ', $e->idempotencyKey() ?? 'none', "\n";
    }
}
