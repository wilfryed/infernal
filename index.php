<?php
require 'autoload.php';

$codex = new Codex();
$markdown = new Markdown();
$inferno = new Inferno($codex, $markdown);

// No trailing slash, so that BASE_URL . '/path' is always valid
define('BASE_URL', rtrim((string) $inferno->getParam('base_url'), '/'));

$invoker = new Invoker($inferno);
$gatekeeper = new Gatekeeper();

$route = $gatekeeper->getRoute();
$response = $inferno->dispatch($route);
$invoker->castRendering($response);