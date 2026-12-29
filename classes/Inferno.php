<?php

/**
 * Core class for the Infernal CMS rendering workflow.
 *
 * Handles theme loading, template parts, asset injection, and error pages.
 */
class Inferno
{

    private $codex;
    private $_content;
    private $_js;
    private $_theme;
    private $param;
    private $markdown;
    private $query;
    private $vault;
    private string $themePath;

    public function __construct(Codex $codex, Markdown $markdown)
    {
        $this->codex = $codex;
        $this->markdown = $markdown;
        $this->vault = new Vault($markdown);
    }

    public function query(string ...$paths): Query
    {
        return new Query(
            $this->markdown,
            $paths
        );
    }

    public function dispatch(array $route): array
    {
        // The grimoire is optional: without its folder, this is a regular route
        if ($route['path'] === ['grimoire'] && class_exists('Altar')) {
            return (new Altar($this))->respond();
        }

        $path = implode('/', $route['path']);

        $resource = $this->vault->resolve($path);
        if ($route['name'] === 'homepage') {
            $this->ensureTrailingSlash();

            $page = $this->vault->load('contents/homepage.md');

            return [
                'template' => 'homepage',
                'data' => [
                    'title' => $resource['path'],
                    'entries' => $this->vault->getAllEntries(),
                    'page' => $page
                ]
            ];
        }

        if ($route['name'] !== 'path') {

            return [
                'template' => '404',
                'data' => []
            ];
        }

        switch ($resource['type']) {
            case 'archive':

                $this->ensureTrailingSlash();

                $vault = new Vault($this->markdown, $resource['path']);
                $config = $vault->loadConfig($resource['path']);

                if ($config['type'] === 'page') {
                    $page = $this->vault->load('contents/widmo/' . $resource['path'] . '.md');

                    return [
                        'template' => $config['template'],
                        'data' => [
                            'title' => $resource['path'],
                            'page' => $page,
                            'path' => $resource['path']
                        ]
                    ];
                } else {

                    return $this->archive(
                        $this->query($resource['path']),
                        $resource['path'],
                        $resource['path'],
                        $config['archive_template']
                    );
                }

            case 'single':

                $vault = new Vault(
                    $this->markdown,
                    $resource['path']
                );

                $entry = $vault->load($resource['file']);

                if ($entry->isDraft()) {
                    return $this->notFound();
                }

                $config = $vault->loadConfig($resource['path']);

                return [
                    'template' => $config['single_template'],
                    'data' => [
                        'entry' => $entry
                    ],
                    'path' => $resource['path']
                ];

            case 'page':

                $page = $this->vault->load(
                    $resource['file']
                );

                if ($page->isDraft()) {
                    return $this->notFound();
                }

                return [
                    'template' => 'page',
                    'data' => [
                        'page' => $page
                    ]
                ];

            default:

                return $this->dispatchVirtual($route['path']);
        }
    }

    /**
     * Routes without any matching file. Real content always comes first.
     */
    private function dispatchVirtual(array $path): array
    {
        if ($path === ['feed']) {
            return $this->feed();
        }

        if ($path === ['sitemap.xml']) {
            return $this->sitemap();
        }

        $fields = ['tag' => 'tags', 'category' => 'categories'];

        if (count($path) === 2 && isset($fields[$path[0]]) && $path[1] !== '') {

            $field = $fields[$path[0]];
            $query = $this->query(...$this->getCollections())->having($field, $path[1]);
            $first = $query->first();

            if ($first === null) {
                return $this->notFound();
            }

            $this->ensureTrailingSlash();

            // Display the name as written by the author, not the slug
            foreach ($first->get($field) as $name) {
                if (Scribe::slugify($name) === Scribe::slugify($path[1])) {
                    return $this->archive($query, $name, implode('/', $path));
                }
            }
        }

        return $this->notFound();
    }

    private function archive(Query $query, string $title, string $path, string $template = 'archive'): array
    {
        $perPage = max(1, (int) ($this->getParam('entries_per_page') ?: 24));
        $pageCount = max(1, (int) ceil($query->count() / $perPage));
        $currentPage = $this->getCurrentPage();

        if ($currentPage === null || $currentPage > $pageCount) {
            return $this->notFound();
        }

        return [
            'template' => $template,
            'data' => [
                'title' => $title,
                'entries' => $query
                    ->orderBy('date', 'desc')
                    ->offset(($currentPage - 1) * $perPage)
                    ->limit($perPage)
                    ->get(),
                'path' => $path,
                'currentPage' => $currentPage,
                'pageCount' => $pageCount
            ]
        ];
    }

    private function feed(): array
    {
        return [
            'type' => 'application/rss+xml',
            'body' => (new Herald($this->getHost()))->feed(
                $this->query(...$this->getCollections())->latest(20)->get(),
                (string) $this->getParam('site_title'),
                (string) $this->getParam('site_subtitle')
            )
        ];
    }

    private function sitemap(): array
    {
        $urls = [BASE_URL . '/' => ''];

        foreach ($this->vault->getAllEntries() as $page) {

            // Skip empty pages, and the technical files left by some note apps
            if (
                $page->getSlug() !== 'homepage'
                && $page->getContent() !== ''
                && !preg_match('/^[0-9a-f]{32}$/', $page->getSlug())
            ) {
                $urls[$page->getUrl()] = $page->getDate();
            }
        }

        foreach ($this->getCollections() as $collection) {

            // "widmo/blog" also announces "widmo"
            $parent = '';

            foreach (explode('/', $collection) as $folder) {
                $parent .= '/' . $folder;
                $urls[BASE_URL . $parent . '/'] = '';
            }

            foreach ($this->query($collection)->latest(PHP_INT_MAX)->get() as $entry) {

                $urls[$entry->getUrl()] = $entry->getDate();

                foreach ($entry->getTags() as $tag) {
                    $urls[$this->getTagUrl($tag)] = '';
                }
            }
        }

        return [
            'type' => 'application/xml',
            'body' => (new Herald($this->getHost()))->sitemap($urls)
        ];
    }

    /**
     * Folders announced in the feed, the sitemap, and the tag pages.
     */
    public function getCollections(): array
    {
        $collections = array_map(
            fn($folder) => trim($folder, " /"),
            explode(',', (string) ($this->getParam('collections') ?: 'blog'))
        );

        return array_values(array_filter(
            $collections,
            fn($folder) => $folder !== '' && is_dir('contents/' . $folder)
        ));
    }

    /**
     * Scheme and host of the site, from the configuration or the request.
     */
    private function getHost(): string
    {
        if (preg_match('~^https?://[^/]+~i', (string) $this->getParam('site_url'), $matches)) {
            return $matches[0];
        }

        $host = $_SERVER['HTTP_HOST'] ?? '';

        if (!preg_match('/^[a-z0-9.-]+(:\d+)?$/i', $host)) {
            $host = 'localhost';
        }

        return (Gatekeeper::isSecure() ? 'https://' : 'http://') . $host;
    }

    public function getTagUrl(string $tag): string
    {
        return BASE_URL . '/tag/' . Scribe::slugify($tag) . '/';
    }

    private function notFound(): array
    {
        return [
            'template' => '404',
            'data' => []
        ];
    }

    /**
     * Page number from ?page=N, or null when it is not a valid one.
     */
    private function getCurrentPage(): ?int
    {
        $page = filter_var(
            $_GET['page'] ?? 1,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        return $page === false ? null : $page;
    }

    /**
     * Redirect to the same URL with a trailing slash, keeping the query string.
     */
    private function ensureTrailingSlash(): void
    {
        $parts = explode('?', $_SERVER['REQUEST_URI'], 2);

        if (str_ends_with($parts[0], '/')) {
            return;
        }

        // A single leading slash, so the target always stays on this host
        $location = '/' . ltrim($parts[0], '/') . '/';

        if (isset($parts[1])) {
            $location .= '?' . $parts[1];
        }

        header('Location: ' . $location, true, 301);
        exit;
    }

    public function getParam(string $param)
    {
        return $this->codex->get($param);
    }

    public function loadTheme()
    {
        if ($this->getParam("theme")) {
            $this->_theme = $this->getParam("theme");
            $this->themePath = "themes/" . $this->_theme;
            return true;
        } else {
            return false;
        }
    }

    public function loadTemplate($template, $data = [])
    {
        // A custom template may belong to another theme: use the regular one instead
        if (!is_file($this->themePath . '/' . $template . '.php')) {
            $template = match (true) {
                isset($data['page']) => 'page',
                isset($data['entry']) => 'single',
                isset($data['entries']) => 'archive',
                default => $template
            };
        }

        $inferno = $this;
        extract($data);
        include 'themes/' . $this->_theme . '/' . $template . '.php';
    }

    public function getTemplatePart(string $part): void
    {
        $file = $this->themePath . "/" . $part . ".php";

        if (!file_exists($file)) {
            return;
        }
        include $file;
    }

    public function getThemeUrl(): string
    {
        return BASE_URL . '/themes/' . $this->getParam('theme');
    }
}
