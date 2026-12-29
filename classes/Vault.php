<?php

/**
 * Vault content handler.
 *
 * Loads content files and transforms them into Entry objects.
 */
class Vault
{
    private string $path;
    private string $urlPath;
    private Markdown $markdown;


    public function __construct(Markdown $markdown, string $path = '')
    {
        $this->markdown = $markdown;

        $this->path = "contents";

        $this->urlPath = str_replace('contents/', '', $path);

        if ($path !== '') {
            $this->path .= "/" . trim($path, "/");
        }
    }

    public function resolve(string $path): array
    {
        if (!$this->isSafePath($path)) {
            return [
                'type' => '404'
            ];
        }

        $directory = "contents/" . $path;
        $file = "contents/" . $path . ".md";

        if (is_dir($directory)) {
            $configFile = $directory . '/_config.md';

            if (!is_file($configFile)) {
                return [
                    'type' => '404'
                ];
            }

            return [
                'type' => 'archive',
                'path' => $path,
                'config' => $configFile
            ];
        }

        $parent = dirname($path);
        if ($parent !== '.' && !$this->isCollection($parent)) {
            return [
                'type' => '404'
            ];
        }

        if (!is_file($file)) {
            $file = $this->findBySlug($path);
        }

        if ($file !== null) {

            // Est-ce un fichier à la racine ?
            if (substr_count($path, '/') === 0) {

                return [
                    'type' => 'page',
                    'file' => $file,
                    'path' => ''
                ];
            }

            return [
                'type' => 'single',
                'file' => $file,
                'path' => dirname($path)
            ];
        }


        return [
            'type' => '404'
        ];
    }

    /**
     * Reject paths that could escape the contents directory.
     */
    private function isSafePath(string $path): bool
    {
        if (str_contains($path, "\0") || str_contains($path, '\\')) {
            return false;
        }

        return !in_array('..', explode('/', $path), true);
    }

    /**
     * Return all entries.
     */
    private function getData(): array
    {
        $entries = [];

        foreach ($this->getFiles() as $filename) {

            $entries[] = $this->createEntry($filename);
        }

        return $entries;
    }

    public function load(string $filename): Entry
    {
        return $this->createEntry($filename);
    }

    public function loadConfig(string $filename): array
    {
        return $this->getCollectionConfig($filename);
    }

    /**
     * Whether a folder is an announced collection.
     */
    public function isCollection(string $path): bool
    {
        if (!$this->isSafePath($path)) {
            return false;
        }

        return is_file('contents/' . trim($path, '/') . '/_config.md');
    }

    /**
     * Create an Entry object from a file.
     */
    private function createEntry(string $filename): Entry
    {
        $content = file_get_contents($filename);
        $data = Scribe::read($content, $filename);

        $data['file'] = $filename;

        return new Entry($data, $this->markdown, $this->urlPath);
    }

    private function getCollectionConfig(string $filename): array
    {
        $file = 'contents/' . $filename . '/_config.md';
        $data = is_file($file) ? Scribe::parse(file_get_contents($file)) : [];

        return $data + [
            'type' => '',
            'template' => ''
        ];
    }

    /**
     * Find markdown and text files, except internal ones such as _config.md.
     */
    private function getFiles(): array
    {
        return array_merge(
            glob($this->path . '/[!_]*.md') ?: [],
            glob($this->path . '/[!_]*.txt') ?: []
        );
    }

    /**
     * Return published entries. Drafts are never listed.
     */
    public function getAllEntries(): array
    {
        return array_values(array_filter(
            $this->getData(),
            fn(Entry $entry) => !$entry->isDraft()
        ));
    }

    /**
     * Find the file of an entry from its slug, when it differs from the file name.
     */
    private function findBySlug(string $path): ?string
    {
        $directory = dirname($path);

        if ($directory !== '.' && !$this->isCollection($directory)) {
            return null;
        }

        $vault = new Vault($this->markdown, $directory === '.' ? '' : $directory);

        foreach ($vault->getFiles() as $filename) {

            if ($vault->load($filename)->getSlug() === basename($path)) {
                return $filename;
            }
        }

        return null;
    }
}
