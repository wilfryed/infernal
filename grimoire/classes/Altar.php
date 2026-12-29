<?php

/**
 * Web page of the grimoire, at /grimoire/.
 */
class Altar
{
    private const BATCH_SECONDS = 8;

    private Inferno $inferno;
    private Warden $warden;
    private string $nonce;

    public function __construct(Inferno $inferno)
    {
        $this->inferno = $inferno;
        $this->warden = new Warden((string) $inferno->getParam('grimoire_password'));
        $this->nonce = base64_encode(random_bytes(16));
    }

    public function respond(): array
    {
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; style-src 'nonce-{$this->nonce}'; "
            . "script-src 'nonce-{$this->nonce}'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

        return [
            'type' => 'text/html',
            'body' => $this->page($this->perform())
        ];
    }

    private function perform(): string
    {
        if (!$this->warden->isConnectionSafe()) {
            http_response_code(403);
            return '<p class="error">The grimoire only opens over HTTPS.</p>';
        }

        $this->warden->startSession();

        $action = $this->input('action');

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$this->warden->isTokenValid($_POST['token'] ?? null)) {
            http_response_code(403);
            return '<p class="error">This page has expired.</p>' . $this->backLink();
        }

        if (!$this->warden->isEnabled()) {
            return $this->setup($action === 'hash' ? $this->input('password') : null);
        }

        if (!$this->warden->isHashValid()) {
            http_response_code(500);
            return '<p class="error">grimoire_password must be a generated hash, not the password itself. '
                . 'Remove this line from config.ini to generate one here.</p>';
        }

        if (!$this->warden->isLoggedIn()) {

            $error = $action === 'login' ? $this->warden->logIn($this->input('password')) : null;

            if ($action !== 'login' || $error !== null) {
                http_response_code($error !== null ? 403 : 200);
                return $this->loginForm($error);
            }
        }

        if ($action === 'logout') {
            $this->warden->logOut();
            return $this->loginForm(null);
        }

        $token = $this->warden->getToken();

        // Long tasks must not block the other pages of the session
        session_write_close();

        return match ($action) {
            'inspect' => $this->inspect($this->input('scope') === 'all'),
            'shrink' => $this->shrink($token),
            default => $this->home($token)
        };
    }

    private function setup(?string $password): string
    {
        $html = '<h2>The grimoire is closed</h2>'
            . '<p>Choose a password of 12 to 72 characters. It is not saved: you get a line to add to config.ini.</p>';

        if ($password !== null) {

            $hash = Warden::hashPassword($password);

            $html .= $hash === null
                ? '<p class="error">The password must be 12 to 72 characters long.</p>'
                : '<p>Add this line to config.ini, then reload this page:</p><pre>grimoire_password = \''
                    . $this->escape($hash) . '\'</pre>';
        }

        return $html . $this->form($this->warden->getToken(), 'hash', 'Generate', $this->passwordField('new-password'));
    }

    private function loginForm(?string $error): string
    {
        return ($error !== null ? '<p class="error">' . $this->escape($error) . '</p>' : '')
            . $this->form($this->warden->getToken(), 'login', 'Open', $this->passwordField('current-password'));
    }

    private function home(string $token): string
    {
        $html = '<h2>Inquisitor</h2><p>Tracks down duplicates, bad dates, missing images and dead links. Changes nothing.</p>'
            . $this->form($token, 'inspect', 'Inspect published folders')
            . $this->form($token, 'inspect', 'Inspect everything', '<input type="hidden" name="scope" value="all">');

        $html .= '<h2>Shrinker</h2>';

        if (!Shrinker::isAvailable()) {
            $html .= '<p class="error">The PHP gd extension is missing on this server.</p>';
        } else {

            $candidates = (new Shrinker())->getCandidates();

            $html .= '<p>' . count($candidates) . ' heavy image(s), '
                . $this->megabytes(array_sum($candidates)) . '. Originals are kept in ' . Shrinker::ASHES . '.</p>';

            if ($candidates) {
                $html .= '<details><summary>Show images</summary><ul>';

                foreach ($candidates as $path => $size) {
                    $html .= '<li>' . $this->escape($path) . ' (' . intdiv($size, 1024) . ' KB)</li>';
                }

                $html .= '</ul></details>' . $this->form($token, 'shrink', 'Reduce images');
            }
        }

        return $html . '<hr>' . $this->form($token, 'logout', 'Log out');
    }

    private function inspect(bool $everything): string
    {
        $inquisitor = new Inquisitor($everything ? [] : $this->inferno->getCollections());
        $inquisitor->inspect();

        $html = '<h2>' . $inquisitor->countProblems() . ' problem(s) in ' . $inquisitor->countFiles() . ' files</h2>';

        foreach ($inquisitor->getProblems() as $kind => $messages) {

            $html .= '<h3>' . $this->escape($kind) . ' (' . count($messages) . ')</h3><ul>';

            foreach ($messages as $message) {
                $html .= '<li>' . $this->escape($message) . '</li>';
            }

            $html .= '</ul>';
        }

        return $html . $this->backLink();
    }

    /**
     * Reduce images in short batches, as hosts limit the duration of a page.
     */
    private function shrink(string $token): string
    {
        if (!Shrinker::isAvailable()) {
            return '<p class="error">The PHP gd extension is missing on this server.</p>' . $this->backLink();
        }

        $result = (new Shrinker())->run(true, $this->input('after'), self::BATCH_SECONDS);

        $html = '<h2>' . ($result['next'] === null ? 'Done' : 'Working…') . '</h2><ul>';

        foreach ($result['reduced'] as $image) {
            $html .= '<li>' . $this->escape($image['path']) . ': '
                . intdiv($image['before'], 1024) . ' KB → ' . intdiv($image['after'], 1024) . ' KB</li>';
        }

        foreach ($result['skipped'] as $message) {
            $html .= '<li>Skipped: ' . $this->escape($message) . '</li>';
        }

        foreach ($result['errors'] as $path) {
            $html .= '<li class="error">Failed, check the folder permissions: ' . $this->escape($path) . '</li>';
        }

        $html .= '</ul>';

        if ($result['next'] !== null) {

            $html .= $this->form(
                $token,
                'shrink',
                'Continue',
                '<input type="hidden" name="after" value="' . $this->escape($result['next']) . '">',
                'next'
            );

            // Stop on failure, so that the message can be read
            if (!$result['errors']) {
                $html .= '<p>The next batch starts by itself. Close this page to stop.</p>'
                    . '<script nonce="' . $this->nonce . '">'
                    . 'setTimeout(() => document.getElementById("next").submit(), 1000);</script>';
            }
        }

        return $html . $this->backLink();
    }

    private function input(string $name): string
    {
        $value = $_POST[$name] ?? '';

        return is_string($value) ? $value : '';
    }

    private function form(string $token, string $action, string $label, string $fields = '', string $id = ''): string
    {
        return '<form method="post" action="' . $this->escape(BASE_URL . '/grimoire/') . '"'
            . ($id !== '' ? ' id="' . $id . '"' : '') . '>'
            . '<input type="hidden" name="token" value="' . $token . '">'
            . '<input type="hidden" name="action" value="' . $action . '">'
            . $fields . '<button>' . $label . '</button></form>';
    }

    private function passwordField(string $autocomplete): string
    {
        return '<label>Password <input type="password" name="password" required autofocus autocomplete="'
            . $autocomplete . '"></label> ';
    }

    private function backLink(): string
    {
        return '<p><a href="' . $this->escape(BASE_URL . '/grimoire/') . '">Back to the grimoire</a></p>';
    }

    private function megabytes(int $bytes): string
    {
        return number_format($bytes / 1048576, 1) . ' MB';
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function page(string $content): string
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Grimoire</title><style nonce="' . $this->nonce . '">'
            . 'body{max-width:50rem;margin:2rem auto;padding:0 1rem;font:1rem/1.5 system-ui,sans-serif;background:#161214;color:#e9e1dc}'
            . 'h1,h2{color:#e2583e}a{color:#f0a08e}li,pre{overflow-wrap:anywhere;white-space:pre-wrap}'
            . 'pre{background:#000;padding:1rem}form{margin:.5rem 0}.error{color:#ffb4a5;font-weight:bold}'
            . 'button,input{font:inherit;padding:.4rem .8rem}button{cursor:pointer}'
            . '</style></head><body><h1>Grimoire</h1>' . $content . '</body></html>';
    }
}
