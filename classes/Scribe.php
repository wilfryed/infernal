<?php

/**
 * Reads raw content files.
 *
 * Splits front matter from the body and fills in whatever the author left
 * out, so that dropping a plain Markdown file is always enough to publish it.
 */
class Scribe
{
    /**
     * Parse a content file into entry data.
     */
    public static function read(string $content, string $filename): array
    {
        $data = self::parse($content) + [
            'title' => '',
            'slug' => '',
            'date' => '',
            'categories' => [],
            'tags' => [],
            'draft' => ''
        ];

        $name = pathinfo($filename, PATHINFO_FILENAME);

        if (!is_string($data['title']) || $data['title'] === '') {
            $data = self::guessTitle($data, $name);
        }

        if (!is_string($data['slug']) || $data['slug'] === '') {
            $data['slug'] = self::slugify($name);
        }

        foreach (['categories', 'tags'] as $list) {
            if (!is_array($data[$list])) {
                $data[$list] = $data[$list] === '' ? [] : array_map('trim', explode(',', $data[$list]));
            }
        }

        $data['date'] = self::normalizeDate($data['date']);
        $data['draft'] = is_string($data['draft'])
            && in_array(strtolower($data['draft']), ['true', 'yes', 'on', '1'], true);

        return $data;
    }

    /**
     * Split front matter and body, without any default value.
     */
    public static function parse(string $content): array
    {
        $content = self::normalizeText($content);

        // Delimiters must be alone on their line: a title may contain "---"
        if (!preg_match('/^---[ \t]*\n(.*?\n)??---[ \t]*(?:\n(.*))?$/s', $content, $matches)) {
            return ['content' => $content];
        }

        $data = [];

        foreach (explode("\n", $matches[1] ?? '') as $line) {

            if (!str_contains($line, ':')) {
                continue;
            }

            [$key, $value] = explode(':', $line, 2);

            $data[strtolower(trim($key))] = self::parseValue(trim($value));
        }

        $data['content'] = trim($matches[2] ?? '');

        // Some note apps add their own front matter above the original one:
        // merge both, the original one wins
        if (preg_match('/^---[ \t]*\n(?:[\w-]+[ \t]*:[^\n]*\n)+---[ \t]*(?:\n|$)/', $data['content'])) {
            return self::parse($data['content']) + $data;
        }

        return $data;
    }

    /**
     * Turn any text into a URL-friendly slug.
     */
    public static function slugify(string $text): string
    {
        $accents = [
            'a' => 'àáâãäåÀÁÂÃÄÅ', 'c' => 'çÇ', 'e' => 'èéêëÈÉÊË', 'i' => 'ìíîïÌÍÎÏ',
            'n' => 'ñÑ', 'o' => 'òóôõöøÒÓÔÕÖØ', 'u' => 'ùúûüÙÚÛÜ', 'y' => 'ýÿÝŸ',
            'oe' => 'œŒ', 'ae' => 'æÆ'
        ];

        // Some systems store "é" as "e" followed by a combining accent
        $slug = preg_replace('/\p{Mn}+/u', '', $text) ?? $text;

        foreach ($accents as $ascii => $letters) {
            $slug = preg_replace('/[' . $letters . ']/u', $ascii, $slug) ?? $slug;
        }

        $slug = trim(preg_replace('/[^a-z0-9_]+/', '-', strtolower($slug)), '-');

        return $slug !== '' ? $slug : substr(md5($text), 0, 12);
    }

    private static function normalizeText(string $content): string
    {
        // UTF-8 byte order mark added by some editors
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        if (!preg_match('//u', $content) && function_exists('iconv')) {
            $content = @iconv('Windows-1252', 'UTF-8//IGNORE', $content) ?: $content;
        }

        return ltrim(str_replace(["\r\n", "\r"], "\n", $content), "\n");
    }

    private static function parseValue(string $value): string|array
    {
        // Simple list: ["a", "b"]
        if (str_starts_with($value, '[') && str_ends_with($value, ']')) {

            $value = trim(substr($value, 1, -1));

            if ($value === '') {
                return [];
            }

            return array_map(
                fn($item) => trim($item, " \"'"),
                explode(',', $value)
            );
        }

        return trim($value, "\"'");
    }

    /**
     * Use the leading "# Heading" as title, or else the file name.
     */
    private static function guessTitle(array $data, string $name): array
    {
        if (preg_match('/^\s*#[ \t]+([^\n]+?)[ \t#]*(?:\n(.*))?$/s', $data['content'], $matches)) {

            // Themes already display the title: do not repeat it in the body
            $data['title'] = $matches[1];
            $data['content'] = trim($matches[2] ?? '');

            return $data;
        }

        $data['title'] = ucfirst(trim(str_replace(['-', '_'], ' ', $name)));

        return $data;
    }

    /**
     * Return a sortable date, or an empty string when it is not usable.
     */
    private static function normalizeDate(mixed $date): string
    {
        if (!is_string($date) || trim($date) === '') {
            return '';
        }

        // French format: 25/12/2026
        $date = preg_replace('~^(\d{1,2})/(\d{1,2})/(\d{4})~', '$3-$2-$1', trim($date));

        try {
            return (new DateTime($date))->format('Y-m-d\TH:i:s');
        } catch (Exception $e) {
            return '';
        }
    }
}
