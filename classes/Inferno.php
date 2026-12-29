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

                    $perPage = max(1, (int) ($this->getParam('entries_per_page') ?: 24));
                    $query = $this->query($resource['path'])->orderBy('date', 'desc');

                    $pageCount = max(1, (int) ceil($query->count() / $perPage));
                    $currentPage = $this->getCurrentPage();

                    if ($currentPage === null || $currentPage > $pageCount) {
                        return $this->notFound();
                    }

                    return [
                        'template' => 'archive',
                        'data' => [
                            'title' => $resource['path'],
                            'entries' => $query
                                ->offset(($currentPage - 1) * $perPage)
                                ->limit($perPage)
                                ->get(),
                            'path' => $resource['path'],
                            'currentPage' => $currentPage,
                            'pageCount' => $pageCount
                        ]
                    ];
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

                return [
                    'template' => 'single',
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

                return [
                    'template' => '404',
                    'data' => []
                ];
        }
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
