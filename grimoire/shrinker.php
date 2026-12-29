<?php

/**
 * Shrinker: reduces heavy images of contents/. Requires the PHP gd extension.
 *
 * Usage: php grimoire/shrinker.php [folder] [--apply] [--size=1600] [--quality=82] [--min=300]
 *
 *   folder       Only process this folder of contents/ (default: all)
 *   --apply      Really replace images; without it, only show the possible gains
 *   --size       Maximum width and height, in pixels
 *   --quality    JPEG and WebP quality, from 1 to 100
 *   --min        Ignore images lighter than this, in KB
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

chdir(dirname(__DIR__));
require 'autoload.php';

function fail(string $message): void
{
    fwrite(STDERR, $message . "\n");
    exit(2);
}

$settings = ['size' => 1600, 'quality' => 82, 'min' => 300];
$apply = false;
$folder = null;

foreach (array_slice($argv, 1) as $arg) {

    if ($arg === '--apply') {
        $apply = true;
    } elseif (preg_match('/^--(size|quality|min)=(\d+)$/', $arg, $matches)) {
        $settings[$matches[1]] = (int) $matches[2];
    } elseif (!str_starts_with($arg, '-') && $folder === null) {
        $folder = trim($arg, '/');
    } else {
        fail("Unknown argument: $arg\nUsage: php grimoire/shrinker.php [folder] [--apply] [--size=1600] [--quality=82] [--min=300]");
    }
}

if (!Shrinker::isAvailable()) {
    fail("The PHP gd extension is missing. On Debian or Ubuntu: sudo apt install php-gd");
}

ini_set('memory_limit', '-1');

try {
    $shrinker = new Shrinker((string) $folder, $settings['size'], $settings['quality'], $settings['min']);
} catch (InvalidArgumentException $e) {
    fail($e->getMessage());
}

$result = $shrinker->run($apply);

foreach ($result['reduced'] as $image) {
    printf("%s: %d KB -> %d KB\n", $image['path'], $image['before'] / 1024, $image['after'] / 1024);
}

foreach (['skipped' => 'Skipped', 'errors' => 'Failed'] as $key => $label) {
    if ($result[$key]) {
        echo "\n$label (" . count($result[$key]) . ")\n  - " . implode("\n  - ", $result[$key]) . "\n";
    }
}

printf(
    "\n%d image(s) %s: %.1f MB -> %.1f MB\n",
    count($result['reduced']),
    $apply ? 'reduced' : 'can be reduced',
    array_sum(array_column($result['reduced'], 'before')) / 1048576,
    array_sum(array_column($result['reduced'], 'after')) / 1048576
);

if ($result['reduced'] && !$apply) {
    echo "Nothing was changed. Add --apply to replace them (originals are kept in " . Shrinker::ASHES . ").\n";
}

exit($result['errors'] ? 1 : 0);
