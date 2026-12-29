<?php

class Gatekeeper
{

    /**
     * Whether the visitor uses HTTPS, directly or through a proxy.
     */
    public static function isSecure(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    public function getRoute()
    {
        if (!isset($_GET['route']) || empty($_GET['route'])) {
            
            return [
                'name' => 'homepage',
                'path' => []
            ];

        }

        if (!is_string($_GET['route'])) {

            return [
                'name' => 'invalid',
                'path' => []
            ];

        }

        return [
            'name' => 'path',
            'path' => explode('/', trim($_GET['route'], '/'))
        ];
    }
}