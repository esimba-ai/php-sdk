<?php

declare(strict_types=1);

// The address esimba.ai sends webhooks to: checks that the event is esimba.ai's own, then acts on it.
// No Esimba object and no API keys are needed here, only the webhook key of the account.
//
// Put it behind your web server, with ESIMBA_WEBHOOK_KEY in the environment.

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\WebhookVerificationException;
use Esimba\Sdk\Webhook\EventType;
use Esimba\Sdk\Webhook\Webhooks;

// The SDK's own checkout, or the SDK installed as a package of your project.
foreach ([dirname(__DIR__) . '/vendor/autoload.php', dirname(__DIR__, 3) . '/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
        break;
    }
}

// The body byte for byte as it came: the signature is made over it. Do not decode and encode it again.
/** @var string $rawBody */
$rawBody ??= (string) file_get_contents('php://input');
/** @var string|null $signature */
$signature ??= $_SERVER['HTTP_X_KEEPGO_SIGNATURE'] ?? null;
// While the key is being changed, give both: [$newKey, $oldKey].
/** @var string|list<string> $webhookKey */
$webhookKey ??= (string) getenv('ESIMBA_WEBHOOK_KEY');

try {
    $event = Webhooks::verify($rawBody, $signature, $webhookKey);
} catch (InvalidArgumentException $e) {
    // The key is missing, empty, blank or has a character that cannot be seen, alone or in a list:
    // nothing can be checked. Say so in your own log, not to the caller.
    http_response_code(500);
    error_log('ESIMBA_WEBHOOK_KEY cannot be used: ' . $e->getMessage());

    return;
} catch (WebhookVerificationException $e) {
    // cameFromTheServer() is false for a missing or a wrong signature: someone else is calling this address.
    http_response_code(400);
    echo $e->cameFromTheServer() ? 'unreadable or too old' : 'not accepted', "\n";

    return;
}

// From here the answer is 200, which is what PHP sends when no other status is set.
//
// A delivery that failed is sent again with the same id: keep the ids you have handled (in your
// database, with a unique index) and answer 200 to a repeat without acting twice.
$alreadyHandled = false;   // yours to look up by $event->id

if (! $alreadyHandled) {
    switch ($event->type) {
        case EventType::SIMCARD_USAGE_LOW_DATA:
            // $event->data is the line.
            echo 'Low data on line ', $event->data['iccid'] ?? '?', "\n";
            break;
        case EventType::SIMCARD_STATUS_CHANGED:
            echo 'Status changed on line ', $event->data['iccid'] ?? '?', "\n";
            break;
        default:
            // An event this code does not act on is still answered with 200, or it is sent again.
            echo 'Ignored: ', $event->type, "\n";
    }
}
