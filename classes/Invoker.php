<?php


class Invoker
{

    private $inferno;

    public function __construct($inferno)
    {
        $this->inferno = $inferno;

        $inferno->loadTheme();
    }

    public function castRendering(array $page)
    {
        // Raw documents, such as the feed, do not go through the theme
        if (isset($page['body'])) {
            header('Content-Type: ' . $page['type'] . '; charset=utf-8');
            echo $page['body'];
            return;
        }

        $template = $page['template'];
        $data = $page['data'];

        if ($template === '404') {
            http_response_code(404);
        }

        $this->inferno->loadTemplate($template, $data);
    }

    public function render(array $page)
    {
        $template = $page['template'];

        $data = $page['data'];

        include "themes/" . $theme . "/" . $template . ".php";
    }
}