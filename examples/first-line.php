<?php

declare(strict_types=1);

// The whole first path: a bundle from the catalogue, a line ordered, what the phone needs to
// install it, and what is left on the line.
// THIS CHARGES THE ACCOUNT: run it with the keys of a sandbox account.
//
//   php examples/first-line.php [<bundle id>]
//
// Without a bundle id the first bundle of the catalogue is ordered. The refill is the first one
// the bundle has.

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\LineOrder;
use Esimba\Sdk\RequestOptions;

/** @var Esimba $esimba */
$esimba ??= require __DIR__ . '/bootstrap.php';
// No bundle id is 0, the first bundle of the catalogue. An id that is not a whole number must not
// turn into that 0: "#24", pasted as the example prints it, would order a bundle nobody asked for.
/** @var int|null $bundleId */
$bundleId ??= filter_var($argv[1] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0], 'flags' => FILTER_NULL_ON_FAILURE]);
if ($bundleId === null) {
    echo "The bundle id must be a whole number\n";

    return;
}

// 1. The catalogue. Bundles that are ordered only asynchronously are not in this list: they come
// with bundles()->list(withAsync: true) and are ordered as order-async-and-wait.php shows.
try {
    $bundles = $esimba->bundles()->list()['bundles'];
} catch (EsimbaException $e) {
    // A read charges nothing: its failure is final and says so.
    echo 'Could not read the catalogue: ', $e->getMessage(), "\n";

    return;
}

$bundle = null;
foreach ($bundles as $candidate) {
    if ($bundleId === 0 || $candidate['id'] === $bundleId) {
        $bundle = $candidate;
        break;
    }
}
if ($bundle === null || ($bundle['refills'] ?? []) === []) {
    echo "No such bundle in the catalogue, or it has nothing to order\n";

    return;
}

// What a line of the bundle is ordered with: megabytes, and days as well for a bundle sold by the day.
$refill = $bundle['refills'][0];
echo 'Bundle: #', $bundle['id'], ' ', $bundle['name'], ', ', $refill['title'], ' for ', $refill['price_usd'], " USD\n";

// 2. The order. One key for one order: in your application make it when the customer pays and save
// it with your record of the order BEFORE the call, as the README shows.
/** @var string $key */
$key ??= Esimba::newIdempotencyKey();

try {
    $order = $esimba->orders()->create(
        LineOrder::forBundle($bundle['id'], refillMb: $refill['amount_mb'], refillDays: $refill['amount_days'] ?? null),
        new RequestOptions(idempotencyKey: $key),
    );
} catch (InvalidArgumentException $e) {
    // A mistake in the arguments: nothing was sent.
    echo 'Wrong argument: ', $e->getMessage(), "\n";

    return;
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

    return;
}

// 3. What the phone needs to install the eSIM. Save the ICCID: it is how every later call names the line.
$iccid = (string) $order['sim_card']['iccid'];
echo 'ICCID: ', $iccid, "\n";
echo 'Install code: ', $order['sim_card']['lpa_code'], "\n";

// 4. What is left on the line. The line is ordered whatever this read answers.
try {
    $line = $esimba->lines()->get($iccid)['sim_card'];

    echo 'Left: ', intdiv((int) $line['remaining_usage_kb'], 1024), ' MB of ', intdiv((int) $line['allowed_usage_kb'], 1024), ', status: ', $line['status'], "\n";
} catch (EsimbaException $e) {
    echo 'The line is ordered; reading it failed: ', $e->getMessage(), "\n";
}
