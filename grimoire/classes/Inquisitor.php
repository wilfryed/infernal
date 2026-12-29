<?php

/**
 * Tracks down problems in contents/. Never modifies anything.
 */
class Inquisitor
{
    private Markdown $markdown;
    private Vault $vault;
    private array $folders;
    private array $files = [];
    private array $external = [];
    private array $problems = [];

    /**
     * @param string[] $folders Folders of contents/ to inspect, or none for all of them
     */
    public function __construct(array $folders = [])
    {
        $this->markdown = new Markdown();
        $this->vault = new Vault($this->markdown);
        $this->folders = $folders;
    }

    /**
     * Problems found so far, grouped by kind.
     *
     * @return array<string, string[]>
     */
    public function getProblems(): array
    {
        return array_map('array_values', $this->problems);
    }

    public function countProblems(): int
    {
        return array_sum(array_map('count', $this->problems));
    }

    public function countFiles(): int
    {
        return count($this->files);
    }

    public function countExternalLinks(): int
    {
        return count($this->external);
    }

    private function report(string $kind, string $message): void
    {
        $this->problems[$kind][$message] = $message;
    }

    /**
     * Inspect metadata, duplicates, images and internal links.
     */
    public function inspect(): void
    {
        // Collect content files, skipping internal ones such as _config.md
        $this->files = [];

        foreach ($this->folders ?: [''] as $folder) {

            $root = rtrim('contents/' . trim($folder, '/'), '/');

            if (!is_dir($root)) {
                throw new InvalidArgumentException("Unknown folder: $root");
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                $path = str_replace('\\', '/', $file->getPathname());

                if (preg_match('~\.(md|txt)$~', $path) && !str_contains($path, '/_')) {
                    $this->files[$path] = $path;
                }
            }
        }

        sort($this->files);

        // First pass: metadata, duplicates and links
        $slugs = [];
        $bodies = [];
        $links = [];

        foreach ($this->files as $path) {

            $raw = file_get_contents($path);
            $meta = Scribe::parse($raw);
            $data = Scribe::read($raw, $path);
            $directory = dirname($path);

            if (trim($data['content']) === '') {
                $this->report('Empty files', $path);
            } else {
                $bodies[$directory][md5(preg_replace('/\s+/', ' ', $data['content']))][] = $path;
            }

            $slugs[$directory][$data['slug']][] = $path;

            if (!empty($meta['date']) && $data['date'] === '') {
                $this->report('Invalid dates', $path . ' (' . (is_array($meta['date']) ? 'list' : $meta['date']) . ')');
            } elseif ($data['date'] === '' && $directory !== 'contents') {
                $this->report('Missing dates', $path);
            }

            preg_match_all('~<[a-z][^>]*?\s(?:href|src)\s*=\s*(["\'])(.*?)\1~is', $this->markdown->parse($data['content']), $matches);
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
                        $this->report($kind, implode(' = ', $paths));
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
                    $this->external[$url][$path] = $path;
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

            $resource = $this->vault->resolve($target);

            if ($resource['type'] === '404') {
                $image = preg_match('~\.(jpe?g|png|gif|webp|bmp|svg|avif)$~i', $target);
                $this->report($image ? 'Missing images' : 'Dead internal links', "$path -> $url");
            } elseif (isset($resource['file']) && $this->vault->load($resource['file'])->isDraft()) {
                $this->report('Links to drafts', "$path -> $url");
            }
        }
    }

    /**
     * Test links to other websites: slow, and needs network.
     *
     * @param callable $progress Called with the current and total number of links
     */
    public function testExternalLinks(callable $progress): void
    {
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => 10,
            'ignore_errors' => true,
            'follow_location' => 1,
            'user_agent' => 'Mozilla/5.0 (compatible; link-checker)'
        ]]);

        $done = 0;

        foreach ($this->external as $url => $paths) {

            $progress(++$done, count($this->external));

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
                $this->report('Dead external links', implode(', ', $paths) . " -> $url");
            } elseif ($status === 0 || $status >= 400) {
                $this->report('External links to check by hand', implode(', ', $paths) . " -> $url (" . ($status ?: 'no answer') . ')');
            }
        }
    }
}
