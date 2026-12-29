<?php

/**
 * Markdown to HTML converter.
 *
 * Thin wrapper around the bundled Parsedown library, so that the rest of
 * Infernal never depends on it directly.
 */
class Markdown
{
    private Parsedown $parser;

    public function __construct()
    {
        $this->parser = new class extends Parsedown {

            // Infernal links: [text]{url}
            protected function inlineLink($Excerpt)
            {
                if (preg_match('/^\[([^][]*)\]\{([^{}\s]+)\}/', $Excerpt['text'], $matches)) {

                    return [
                        'extent' => strlen($matches[0]),
                        'element' => [
                            'name' => 'a',
                            'handler' => [
                                'function' => 'lineElements',
                                'argument' => $matches[1],
                                'destination' => 'elements',
                            ],
                            'nonNestables' => ['Url', 'Link'],
                            'attributes' => ['href' => $matches[2]],
                        ],
                    ];
                }

                return parent::inlineLink($Excerpt);
            }
        };

        // A single line break in the source stays a line break on the page
        $this->parser->setBreaksEnabled(true);
    }

    public function parse(string $content): string
    {
        return $this->parser->text($content);
    }
}
