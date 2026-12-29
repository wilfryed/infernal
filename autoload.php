<?php
require_once __DIR__ . '/version.php';

// Parsedown needs mb_strlen(), but mbstring is not installed everywhere
if (!function_exists('mb_strlen')) {
    function mb_strlen(string $string, ?string $encoding = null): int
    {
        $length = preg_match_all('/./us', $string);

        return $length === false ? strlen($string) : $length;
    }
}

spl_autoload_register(function ($class) {

    foreach (['classes', 'libs', 'grimoire/classes'] as $directory) {

        $file = __DIR__ . '/' . $directory . '/' . $class . '.php';

        if (file_exists($file)) {
            require_once $file;
            return;
        }
    }
});
