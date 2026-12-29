<?php

class Query
{
    private array $paths;
    private Markdown $markdown;
    private ?int $limit = null;
    private int $offset = 0;
    private array $filters = [];
    private string $orderBy = 'date';
    private string $direction = 'desc';

    public function __construct(Markdown $markdown, array $paths)
    {
        $this->markdown = $markdown;
        $this->paths = $paths;
    }
    /**
     * 
     * Alias to return the latest published items of a collection.
     *
     * @param int $limit Number of items to return.
     * @return self
     */
    public function latest(int $limit = 10): self
    {
        return $this
            ->orderBy('date', 'desc')
            ->limit($limit);
    }

    public function limit(int $limit): self
    {
        $this->limit = $limit;

        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offset = $offset;

        return $this;
    }

    /**
     * Keep entries having a value in a list field: tags or categories.
     *
     * Values are compared as slugs: "Pixel Art" and "pixel-art" are the same.
     */
    public function having(string $field, string $value): self
    {
        $this->filters[$field] = Scribe::slugify($value);

        return $this;
    }

    /**
     * Number of entries, regardless of limit and offset.
     */
    public function count(): int
    {
        return count($this->getSortedEntries());
    }

    public function first(): ?Entry
    {
        return $this->get()[0] ?? null;
    }

    public function get(): array
    {
        $entries = $this->getSortedEntries();

        return array_slice(
            $entries,
            $this->offset,
            $this->limit
        );
    }

    public function previous(Entry $current): ?Entry
    {
        $entries = $this->getSortedEntries();

        foreach ($entries as $i => $entry) {

            if ($entry->getId() === $current->getId()) {

                return $entries[$i - 1] ?? null;
            }
        }

        return null;
    }

    public function next(Entry $current): ?Entry
    {
        $entries = $this->getSortedEntries();

        foreach ($entries as $i => $entry) {

            if ($entry->getId() === $current->getId()) {

                return $entries[$i + 1] ?? null;
            }
        }

        return null;
    }

    public function orderBy(string $field, string $direction = 'asc'): self
    {
        $this->orderBy = $field;
        $this->direction = strtolower($direction);

        return $this;
    }

    private function getSortedEntries(): array
    {
        $entries = [];

        foreach ($this->paths as $path) {

            $vault = new Vault(
                $this->markdown,
                $path
            );

            $entries = array_merge(
                $entries,
                $vault->getAllEntries()
            );
        }

        foreach ($this->filters as $field => $slug) {

            $entries = array_values(array_filter(
                $entries,
                fn(Entry $entry) => in_array($slug, array_map([Scribe::class, 'slugify'], (array) $entry->get($field)), true)
            ));
        }

        usort($entries, function ($a, $b) {

            $valueA = $a->get($this->orderBy);
            $valueB = $b->get($this->orderBy);

            $compare = $valueA <=> $valueB;

            return $this->direction === 'desc'
                ? -$compare
                : $compare;
        });

        return $entries;
    }
}
