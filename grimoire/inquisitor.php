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

$markdown = new Markdown();
$vault = new Vault($markdown);
$problems = [];
$external = [];

$report = function (string $kind, string $message) use (&$problems) {
    $problems[$kind][$message] = $message;
};

// Collect content files, skipping internal ones such as _config.md
$files = [];

foreach ($folders ?: [''] as $folder) {

    $root = rtrim('contents/' . trim($folder, '/'), '/');

    if (!is_dir($root)) {
        fwrite(STDERR, "Unknown folder: $root\n");
        exit(2);
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        $path = str_replace('\\', '/', $file->getPathname());

        if (preg_match('~\.(md|txt)$~', $path) && !str_contains($path, '/_')) {
            $files[$path] = $path;
        }
    }
}

sort($files);

// First pass: metadata, duplicates and links
$slugs = [];
$bodies = [];
$links = [];

foreach ($files as $path) {

    $raw = file_get_contents($path);
    $meta = Scribe::parse($raw);
    $data = Scribe::read($raw, $path);
    $directory = dirname($path);

    if (trim($data['content']) === '') {
        $report('Empty files', $path);
    } else {
        $bodies[$directory][md5(preg_replace('/\s+/', ' ', $data['content']))][] = $path;
    }

    $slugs[$directory][$data['slug']][] = $path;

    if (!empty($meta['date']) && $data['date'] === '') {
        $report('Invalid dates', $path . ' (' . (is_array($meta['date']) ? 'list' : $meta['date']) . ')');
    } elseif ($data['date'] === '' && $directory !== 'contents') {
        $report('Missing dates', $path);
    }

    preg_match_all('~<[a-z][^>]*?\s(?:href|src)\s*=\s*(["\'])(.*?)\1~is', $markdown->parse($data['content']), $matches);
    $targets = $matches[2];

    if (is_string($data['thumbnail'] ?? null) && $data['thumbnail'] !== '') {
        $targets[] = $data['thumbnail'];
    }

    foreach ($targets as $target) {
        $links[] = [$path, trim(html_entity_decode($target, ENT_QUOTES | ENT_HTML5))];
    }
}

foreach ([['Duplicate slugs', $slugs], ['Duplicate contents', $bodies]] as [$kind, $groups]) {
    foreach ($groups as $group) {
        foreach ($group as $paths) {
            if (count($paths) > 1) {
                $report($kind, implode(' = ', $paths));
            }
        }
    }
}

// Any host serving /contents/ files is this very site
$hosts = [];

foreach ($links as [, $url]) {
    if (preg_match('~^(?:https?:)?//([^/]+)/(?:[^/]+/)?contents/~i', $url, $matches)) {
        $hosts[strtolower(preg_replace('/^www\./i', '', $matches[1]))] = true;
    }
}

// Second pass: links
foreach ($links as [$path, $url]) {

    if ($url === '' || $url[0] === '#' || preg_match('~^(?!https?:)[a-z][a-z0-9+.-]*:~i', $url)) {
        continue;
    }

    if (preg_match('~^(?:https?:)?//([^/?#]+)([^?#]*)~i', $url, $matches)) {

        if (!isset($hosts[strtolower(preg_replace('/^www\./i', '', $matches[1]))])) {
            $external[$url][$path] = $path;
            continue;
        }

        $target = $matches[2];

    } else {

        $target = preg_split('/[?#]/', $url)[0];

        if ($target === '') {
            continue;
        }

        if ($target[0] !== '/') {
            // Relative links start from the folder of the entry
            $target = substr(dirname($path), strlen('contents')) . '/' . $target;
        }
    }

    $target = rawurldecode($target);

    if (BASE_URL !== '' && str_starts_with($target . '/', BASE_URL . '/')) {
        $target = substr($target, strlen(BASE_URL));
    }

    $target = trim($target, '/');

    if ($target === '' || is_file($target)) {
        continue;
    }

    $resource = $vault->resolve($target);

    if ($resource['type'] === '404') {
        $image = preg_match('~\.(jpe?g|png|gif|webp|bmp|svg|avif)$~i', $target);
        $report($image ? 'Missing images' : 'Dead internal links', "$path -> $url");
    } elseif (isset($resource['file']) && $vault->load($resource['file'])->isDraft()) {
        $report('Links to drafts', "$path -> $url");
    }
}

// Third pass: other websites, on demand only
if (in_array('--external', $options, true)) {

    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'timeout' => 10,
        'ignore_errors' => true,
        'follow_location' => 1,
        'user_agent' => 'Mozilla/5.0 (compatible; link-checker)'
    ]]);

    $done = 0;

    foreach ($external as $url => $paths) {

        fwrite(STDERR, sprintf("\rTesting external links: %d/%d", ++$done, count($external)));

        $address = str_starts_with($url, '//') ? 'https:' . $url : $url;
        $headers = @get_headers(str_replace(' ', '%20', $address), false, $context);
        $status = 0;

        foreach ($headers ?: [] as $header) {
            if (preg_match('~^HTTP/\S+ (\d{3})~', $header, $matches)) {
                $status = (int) $matches[1];
            }
        }

        // Many sites block robots: only 404 and 410 are a certain death
        if ($status === 404 || $status === 410) {
            $report('Dead external links', implode(', ', $paths) . " -> $url");
        } elseif ($status === 0 || $status >= 400) {
            $report('External links to check by hand', implode(', ', $paths) . " -> $url (" . ($status ?: 'no answer') . ')');
        }
    }

    fwrite(STDERR, "\n");
}

// Verdict
$total = 0;

foreach ($problems as $kind => $messages) {

    $total += count($messages);
    echo "\n$kind (" . count($messages) . ")\n";

    foreach ($messages as $message) {
        echo "  - $message\n";
    }
}

echo "\n" . count($files) . " files inspected, $total problem(s) found.\n";

if ($external && !in_array('--external', $options, true)) {
    echo count($external) . " external links not tested: add --external to test them.\n";
}

exit($total > 0 ? 1 : 0);
