<?php

/**
 * Announces the site to the outside world: RSS feed and sitemap.
 */
class Herald
{
    private const FEED_LIMIT = 20;

    private string $host;

    /**
     * @param string $host Scheme and host, such as https://example.com
     */
    public function __construct(string $host)
    {
        $this->host = $host;
    }

    /**
     * @param Entry[] $entries Entries, the most recent first
     */
    public function feed(array $entries, string $title, string $description): string
    {
        $items = '';

        foreach (array_slice($entries, 0, self::FEED_LIMIT) as $entry) {

            $url = $this->escape($this->host . $entry->getUrl());
            $content = $this->absolutize($entry->getContent());

            $items .= "<item>\n"
                . '<title>' . $this->escape($entry->getTitle()) . "</title>\n"
                . "<link>$url</link>\n"
                . "<guid isPermaLink=\"true\">$url</guid>\n";

            if ($entry->getDate()) {
                $items .= '<pubDate>' . (new DateTime($entry->getDate()))->format(DATE_RSS) . "</pubDate>\n";
            }

            foreach ($entry->getTags() as $tag) {
                $items .= '<category>' . $this->escape($tag) . "</category>\n";
            }

            $items .= '<description>' . $this->escape($this->excerpt($content)) . "</description>\n"
                . '<content:encoded>' . $this->escape($content) . "</content:encoded>\n"
                . "</item>\n";
        }

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:atom="http://www.w3.org/2005/Atom">' . "\n"
            . "<channel>\n"
            . '<title>' . $this->escape($title) . "</title>\n"
            . '<link>' . $this->escape($this->host . BASE_URL . '/') . "</link>\n"
            . '<description>' . $this->escape($description) . "</description>\n"
            . '<atom:link href="' . $this->escape($this->host . BASE_URL . '/feed/') . '" rel="self" type="application/rss+xml" />' . "\n"
            . $items
            . "</channel>\n</rss>\n";
    }

    /**
     * @param array<string, string> $urls Last modification dates (or ''), indexed by URL path
     */
    public function sitemap(array $urls): string
    {
        $items = '';

        foreach ($urls as $url => $date) {

            $items .= '<url><loc>' . $this->escape($this->host . $url) . '</loc>'
                . ($date !== '' ? '<lastmod>' . substr($date, 0, 10) . '</lastmod>' : '')
                . "</url>\n";
        }

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
            . $items
            . "</urlset>\n";
    }

    private function escape(string $text): string
    {
        // Control characters are forbidden in XML, even escaped
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text);

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Feed readers know nothing about the site: links must be absolute.
     */
    private function absolutize(string $html): string
    {
        return preg_replace('~(\s(?:href|src)=")/(?!/)~i', '${1}' . $this->host . '/', $html);
    }

    private function excerpt(string $html, int $length = 300): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/', ' ', $text));

        if (preg_match('/^.{' . $length . '}(?=.)/us', $text, $matches)) {
            return rtrim($matches[0]) . '…';
        }

        return $text;
    }
}
