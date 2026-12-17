<?php

declare(strict_types=1);

// The first call: the balance of the account, and what a refusal looks like.
//
//   php examples/balance.php

use Esimba\Sdk\Exception\ApiException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Exception\TransportException;
use Esimba\Sdk\Esimba;

/** @var Esimba $esimba */
$esimba ??= require __DIR__ . '/bootstrap.php';

try {
    $balance = $esimba->account()->balance();

    echo 'Balance: ', $balance['account_balance'], "\n";
    echo 'Request id: ', $balance->requestId() ?? 'none', "\n";
} catch (ApiException $e) {
    // The server answered with a refusal: wrong keys, a suspended account and so on.
    echo 'Refused: ', $e->getMessage(), "\n";
    echo 'Code: ', $e->errorCode() ?? 'none', ', request id: ', $e->requestId() ?? 'none', "\n";
} catch (TransportException $e) {
    // No answer at all: no connection, a timeout.
    echo 'No answer: ', $e->getMessage(), "\n";
} catch (EsimbaException $e) {
    // Anything else the SDK throws, such as an answer that is not the API's: a wrong base URL.
    echo 'Failed: ', $e->getMessage(), "\n";
}
