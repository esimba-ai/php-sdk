<?php

declare(strict_types=1);

// How to test code of yours that uses the SDK: no network, the answers are the ones you queue.
// Needs no keys:
//
//   php examples/testing-without-network.php

use Esimba\Sdk\Exception\PaymentException;
use Esimba\Sdk\Exception\TransportException;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\Testing\FakeTransport;

// A script for the command line. It sends nothing and needs no keys, but the examples come with
// the package, and where the vendor folder can be reached from the web one opened by its address
// does not run, the same as the examples that order.
if (! in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
    http_response_code(404);
    echo "The examples run from the command line.\n";

    return;
}

// The SDK's own checkout, or the SDK installed as a package of your project.
foreach ([dirname(__DIR__) . '/vendor/autoload.php', dirname(__DIR__, 3) . '/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
        break;
    }
}

// Answers come back in the order they were queued. An exception stands for a failure of the network.
$transport = (new FakeTransport())->push(
    FakeTransport::json(['ack' => 'success', 'account_balance' => 12.5]),
    FakeTransport::json(['ack' => 'fail', 'error_info' => ['code' => 'payment_failed', 'message' => 'Card declined']], 422),
    TransportException::noAnswer('timed out'),
);

// Give this object to the code under test in place of the real one. It sends nothing, repeats
// nothing, and waiting for an asynchronous order does not really wait.
$esimba = Esimba::fake($transport);

echo 'Balance: ', $esimba->account()->balance()['account_balance'], "\n";

try {
    $esimba->lines()->refill('8910300000005211234', amountMb: 1024);
} catch (PaymentException $e) {
    echo 'Refused with the code ', $e->errorCode(), "\n";
}

try {
    $esimba->account()->balance();
} catch (TransportException $e) {
    echo 'No answer: ', $e->getMessage(), "\n";
}

// What the code under test sent, to assert on. Check it here, after the calls, not inside a transport.
foreach ($transport->requests() as $request) {
    echo $request->method, ' ', $request->url, "\n";
}
