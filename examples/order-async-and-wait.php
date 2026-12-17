<?php

declare(strict_types=1);

// Orders a line of a bundle that is ordered asynchronously, and waits until the order is done.
// THIS CHARGES THE ACCOUNT: run it with the keys of a sandbox account.
//
//   php examples/order-async-and-wait.php <bundle id> [days]

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Exception\OrderFailedException;
use Esimba\Sdk\Exception\OrderPendingException;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\LineOrder;
use Esimba\Sdk\RequestOptions;

/** @var Esimba $esimba */
$esimba ??= require __DIR__ . '/bootstrap.php';
// An argument that is not a whole number must not be read as one: "37x" would order bundle 37.
/** @var int|null $bundleId */
$bundleId ??= filter_var($argv[1] ?? 0, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
/** @var int|null $days */
$days ??= filter_var($argv[2] ?? 7, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
if ($bundleId === null || $days === null) {
    echo "The bundle id and the days must be whole numbers\n";

    return;
}

// One key for one order, saved with your record of the order before the call.
$key = Esimba::newIdempotencyKey();

try {
    $placed = $esimba->orders()->createAsync(
        LineOrder::forBundle($bundleId, refillDays: $days),
        new RequestOptions(idempotencyKey: $key),
    );
} catch (InvalidArgumentException $e) {
    // A mistake in the arguments: nothing was sent.
    echo 'Wrong argument: ', $e->getMessage(), "\n";

    return;
} catch (EsimbaException $e) {
    if ($e->certainlyNotPerformed()) {
        echo 'Not ordered: ', $e->getMessage(), "\n";
    } else {
        echo 'Outcome unknown: ', $e->getMessage(), "\n";
        echo 'Key of the call: ', $key, "\n";
    }

    return;
}

// Save this id with your record of the order: it is how you ask about the order later.
$orderRequestId = $placed['request_id'];
echo 'Order request: ', $orderRequestId, "\n";

try {
    // Asks every 3 seconds, for a minute at most.
    $done = $esimba->orders()->waitUntilCompleted($orderRequestId, timeout: 60.0, interval: 3.0);

    foreach ($done['result']['sim_cards'] as $line) {
        echo 'ICCID: ', $line['iccid'], "\n";
    }
} catch (OrderFailedException $e) {
    // The server has given the order up. It was charged and is not refunded by itself: do not
    // order again from code, take the id to support.
    echo 'The order failed: ', $e->reason(), "\n";
    echo 'Quote this id to support: ', $e->orderRequestId(), "\n";
} catch (OrderPendingException $e) {
    // Still being processed, not failed: ask again later with the same id.
    echo 'Still being processed. Ask again later: orders()->status("', $e->orderRequestId(), '")', "\n";
} catch (EsimbaException $e) {
    echo 'The order was placed, asking about it failed: ', $e->getMessage(), "\n";
}
