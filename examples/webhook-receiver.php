<?php

declare(strict_types=1);

// The address esimba.ai sends webhooks to: checks that the event is esimba.ai's own, acts on it once,
// and answers a repeat of an event it has already handled without acting again.
// No Esimba object and no API keys are needed here, only the webhook key of the account.
//
// Put it behind your web server, with ESIMBA_WEBHOOK_KEY in the environment and, in
// ESIMBA_WEBHOOK_DB, the database the handled events are kept in: a PDO data source name such as
// "mysql:host=localhost;dbname=shop" (a file of SQLite in the temporary folder when it is not set).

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
// One event can come more than once: a delivery that failed is sent again with the same body, and
// a webhook someone caught on its way can be sent again while it is young enough to be accepted.
// Neither the signature nor the age tells such a repeat from the first delivery. So act on each
// event once: write its key down in the same transaction as what you do, in a table where the key
// is unique. The key is the id of the event; a server that sends no id sends a repeat with the same
// bytes, so the hash of the body serves instead.
$eventKey = $event->id ?? hash('sha256', $rawBody);

try {
    // A connection of your own must throw on errors (PDO::ERRMODE_EXCEPTION, the default since PHP 8):
    // a repeat is told by the exception of the duplicate key, not by a false that nobody looks at.
    /** @var PDO $db */
    $db ??= new PDO(
        (string) (getenv('ESIMBA_WEBHOOK_DB') ?: 'sqlite:' . sys_get_temp_dir() . '/esimba-webhook-events.sqlite'),
        options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    // Made once, by a migration of yours; made here so that the example runs as it is.
    $db->exec('CREATE TABLE IF NOT EXISTS esimba_webhook_events (event_key VARCHAR(100) PRIMARY KEY)');

    $db->beginTransaction();
    try {
        $db->prepare('INSERT INTO esimba_webhook_events (event_key) VALUES (?)')->execute([$eventKey]);
    } catch (PDOException $e) {
        // SQLSTATE of class 23: the key is in the table already, so the event has been handled.
        // Any other failure goes to the catch below and is answered 500.
        if (! str_starts_with((string) $e->getCode(), '23')) {
            throw $e;
        }
        // A failed statement may have ended the transaction already; rollBack() would then throw.
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        // A repeat is not a failure: answered with 200, it is not sent again.
        echo "Already handled\n";

        return;
    }

    // What you do goes here, in the same transaction. A rollback undoes only what is written to this
    // database: send mail or call another service from a job you queue here, run after the commit.
    $answer = match ($event->type) {
        // $event->data is the line.
        EventType::SIMCARD_USAGE_LOW_DATA => 'Low data on line ' . ($event->data['iccid'] ?? '?'),
        EventType::SIMCARD_STATUS_CHANGED => 'Status changed on line ' . ($event->data['iccid'] ?? '?'),
        // An event this code does not act on is still answered with 200, or it is sent again.
        default => 'Ignored: ' . $event->type,
    };

    $db->commit();
} catch (Throwable $e) {
    // Whatever failed, the connection included, the server must hear 500 to send the event again: an
    // exception left uncaught goes out as 200, with its text, where display_errors is on. So the
    // answer and the log come first, before the rollback, which can throw as well.
    http_response_code(500);
    error_log('esimba.ai webhook ' . $eventKey . ' failed: ' . $e->getMessage());

    // A failed statement or commit may have ended the transaction already: roll back only a live one.
    // On a connection that is gone the rollback fails too, and there is nothing left to undo: the
    // transaction went with the connection.
    try {
        if (isset($db) && $db->inTransaction()) {
            $db->rollBack();
        }
    } catch (Throwable) {
    }

    return;
}

// Only after the commit: an answer sent earlier would go out with 200, and the server would stop
// sending an event whose work was rolled back.
echo $answer, "\n";
