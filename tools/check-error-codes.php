<?php

declare(strict_types=1);

/**
 * Compares the SDK's list of refusal codes with the API's own list, given as a PHP file with
 * one `case NAME = 'code';` line per code.
 *
 *     php tools/check-error-codes.php <file with the API's list of codes>
 *
 * Exit code 0 when the lists match, 1 when they differ.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Esimba\Sdk\ErrorCode;

$file = $argv[1] ?? '';
$source = is_file($file) ? file_get_contents($file) : false;
if ($source === false) {
    fwrite(STDERR, "Usage: php tools/check-error-codes.php <file with the API's list of codes>\n");
    exit(2);
}

preg_match_all('/^\s*case\s+\w+\s*=\s*\'([a-z0-9_]+)\'\s*;/m', $source, $matches);
$server = $matches[1];
$sdk = ErrorCode::all();

$missing = array_values(array_diff($server, $sdk));
$extra = array_values(array_diff($sdk, $server));

echo 'Server: ' . count($server) . ' codes, SDK: ' . count($sdk) . " codes\n";
if ($missing !== []) {
    echo 'On the server but not in the SDK: ' . implode(', ', $missing) . "\n";
}
if ($extra !== []) {
    echo 'In the SDK but not on the server: ' . implode(', ', $extra) . "\n";
}

exit($missing === [] && $extra === [] ? 0 : 1);
