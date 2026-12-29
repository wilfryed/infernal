<?php

/**
 * Inquisitor: tracks down problems in contents/. Never modifies anything.
 *
 * Usage: php grimoire/inquisitor.php [folder...] [--external]
 *
 *   folder       Only inspect these folders of contents/ (default: all)
 *   --external   Also test links to other websites (slow, needs network)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

chdir(dirname(__DIR__));
require 'autoload.php';

$options = array_filter(array_slice($argv, 1), fn($arg) => str_starts_with($arg, '-'));
$folders = array_diff(array_slice($argv, 1), $options);

if (array_diff($options, ['--external'])) {
    fwrite(STDERR, "Usage: php grimoire/inquisitor.php [folder...] [--external]\n");
    exit(2);
}

define('BASE_URL', rtrim((string) (new Codex())->get('base_url'), '/'));

$inquisitor = new Inquisitor($folders);

try {
    $inquisitor->inspect();
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}

$external = in_array('--external', $options, true);

if ($external) {
    $inquisitor->testExternalLinks(function (int $done, int $total) {
        fwrite(STDERR, sprintf("\rTesting external links: %d/%d", $done, $total));
    });
    fwrite(STDERR, "\n");
}

foreach ($inquisitor->getProblems() as $kind => $messages) {

    echo "\n$kind (" . count($messages) . ")\n";

    foreach ($messages as $message) {
        echo "  - $message\n";
    }
}

$total = $inquisitor->countProblems();

echo "\n" . $inquisitor->countFiles() . " files inspected, $total problem(s) found.\n";

if (!$external && $inquisitor->countExternalLinks()) {
    echo $inquisitor->countExternalLinks() . " external links not tested: add --external to test them.\n";
}

exit($total > 0 ? 1 : 0);
