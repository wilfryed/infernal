<?php

require dirname(__DIR__) . '/autoload.php';

define('BASE_URL', '');

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function removeTree(string $path): void
{
    if (is_dir($path)) {
        foreach (scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            removeTree($path . '/' . $entry);
        }

        rmdir($path);
        return;
    }

    unlink($path);
}

$root = sys_get_temp_dir() . '/infernal-vault-test-' . bin2hex(random_bytes(4));
mkdir($root . '/contents/uploads', 0777, true);
file_put_contents($root . '/contents/uploads/secret.md', '# Hidden');

$previous = getcwd();
chdir($root);

try {
    $vault = new Vault(new Markdown());

    check($vault->resolve('uploads')['type'] === '404', 'unconfigured folder is routable');
    check($vault->resolve('uploads/secret')['type'] === '404', 'file in unconfigured folder is routable');
    check(!$vault->isCollection('uploads'), 'unconfigured folder is a collection');

    file_put_contents($root . '/contents/uploads/_config.md', "type: archive\n");

    check($vault->isCollection('uploads'), 'configured folder is not a collection');
    check($vault->resolve('uploads')['type'] === 'archive', 'configured folder is not an archive');
    check($vault->resolve('uploads/secret')['type'] === 'single', 'file in configured folder is not routable');
} finally {
    chdir($previous);
    removeTree($root);
}

echo "Vault tests passed\n";
