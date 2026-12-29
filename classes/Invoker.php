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