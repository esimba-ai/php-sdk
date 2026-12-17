<?php

declare(strict_types=1);

// Builds the SDK for the examples from the environment:
//
//   ESIMBA_BASE_URL=https://myaccount.sandbox.esimba.ai/api/v2 ESIMBA_API_KEY=... ESIMBA_ACCESS_TOKEN=... php examples/balance.php
//
// Use the keys of a sandbox account: some of the examples order lines and charge the account.

use Esimba\Sdk\Config;
use Esimba\Sdk\Exception\ConfigException;
use Esimba\Sdk\Esimba;
use Psr\SimpleCache\CacheInterface;

// An example takes this file with `require`, which runs it in the example's own scope: everything
// is done inside a function, so that no variable of this file replaces one of the example's.
// An example that has a PSR-16 cache in $cache gets an SDK that keeps the catalogue there.
return (static function (?CacheInterface $cache): Esimba {
    // The examples are scripts for the command line. They come with the package, and where the
    // vendor folder can be reached from the web, an example opened by its address would act with
    // the keys of the server's environment.
    if (! in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
        http_response_code(404);
        echo "The examples run from the command line.\n";
        exit(1);
    }

    // The SDK's own checkout, or the SDK installed as a package of your project.
    foreach ([dirname(__DIR__) . '/vendor/autoload.php', dirname(__DIR__, 3) . '/autoload.php'] as $autoload) {
        if (is_file($autoload)) {
            require_once $autoload;
            break;
        }
    }

    $settings = [];
    foreach (['base_url' => 'ESIMBA_BASE_URL', 'api_key' => 'ESIMBA_API_KEY', 'access_token' => 'ESIMBA_ACCESS_TOKEN'] as $key => $name) {
        $value = getenv($name);
        if (! is_string($value) || trim($value) === '') {
            fwrite(STDERR, "Set {$name} in the environment (see the top of examples/bootstrap.php).\n");
            exit(1);
        }
        $settings[$key] = $value;
    }

    $settings['user_agent'] = 'esimba-sdk-examples';
    // Only for a development server of your own that speaks http; never for a real API address.
    $settings['allow_insecure_http'] = getenv('ESIMBA_ALLOW_INSECURE_HTTP') === '1';

    try {
        $config = Config::fromArray($settings);
    } catch (ConfigException $e) {
        // A wrong address or a key with a character that cannot be seen: the message says which setting.
        fwrite(STDERR, 'Wrong setting: ' . $e->getMessage() . "\n");
        exit(1);
    }

    return new Esimba($config, cache: $cache);
})($cache ?? null);
