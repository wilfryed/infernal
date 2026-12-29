<?php

/**
 * Shrinker: reduces heavy images of contents/. Requires the PHP gd extension.
 *
 * Usage: php grimoire/shrinker.php [folder] [--apply] [--size=1600] [--quality=82] [--min=300]
 *
 *   folder       Only process this folder of contents/ (default: all)
 *   --apply      Really replace images; without it, only show the possible gains
 *   --size       Maximum width and height, in pixels
 *   --quality    JPEG and WebP quality, from 1 to 100
 *   --min        Ignore images lighter than this, in KB
 *
 * File names never change, so links keep working. Originals are moved to
 * grimoire/ashes/, and an image that is already there is never processed again.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

chdir(dirname(__DIR__));

const ASHES = 'grimoire/ashes/';

function fail(string $message): void
{
    fwrite(STDERR, $message . "\n");
    exit(2);
}

$settings = ['size' => 1600, 'quality' => 82, 'min' => 300];
$apply = false;
$folder = null;

foreach (array_slice($argv, 1) as $arg) {

    if ($arg === '--apply') {
        $apply = true;
    } elseif (preg_match('/^--(size|quality|min)=(\d+)$/', $arg, $matches)) {
        $settings[$matches[1]] = (int) $matches[2];
    } elseif (!str_starts_with($arg, '-') && $folder === null) {
        $folder = trim($arg, '/');
    } else {
        fail("Unknown argument: $arg\nUsage: php grimoire/shrinker.php [folder] [--apply] [--size=1600] [--quality=82] [--min=300]");
    }
}

if (!extension_loaded('gd')) {
    fail("The PHP gd extension is missing. On Debian or Ubuntu: sudo apt install php-gd");
}

if ($settings['size'] < 1 || $settings['quality'] < 1 || $settings['quality'] > 100) {
    fail('--size must be at least 1, and --quality between 1 and 100.');
}

$root = rtrim('contents/' . $folder, '/');

if (!is_dir($root)) {
    fail("Unknown folder: $root");
}

ini_set('memory_limit', '-1');

/**
 * Return the reduced image as binary data, or null when it cannot be read.
 */
function shrink(string $path, int $type, array $settings): ?string
{
    $image = match ($type) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
        IMAGETYPE_PNG => @imagecreatefrompng($path),
        IMAGETYPE_WEBP => @imagecreatefromwebp($path),
    };

    if (!$image) {
        return null;
    }

    // Phones store the rotation as metadata, which gd drops
    if ($type === IMAGETYPE_JPEG) {

        $orientation = (int) ((@exif_read_data($path) ?: [])['Orientation'] ?? 1);

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }

        $angle = [3 => 180, 5 => 90, 6 => 270, 7 => 270, 8 => 90][$orientation] ?? 0;

        if ($angle) {
            $image = imagerotate($image, $angle, 0);
        }
    }

    $width = imagesx($image);
    $height = imagesy($image);
    $ratio = min(1, $settings['size'] / max($width, $height));

    if ($ratio < 1) {

        $newWidth = max(1, (int) round($width * $ratio));
        $newHeight = max(1, (int) round($height * $ratio));

        $resized = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($resized, false);
        imagefill($resized, 0, 0, imagecolorallocatealpha($resized, 0, 0, 0, 127));
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        $image = $resized;
    }

    imagesavealpha($image, true);

    ob_start();

    $done = match ($type) {
        IMAGETYPE_JPEG => imageinterlace($image, true) !== null && imagejpeg($image, null, $settings['quality']),
        IMAGETYPE_PNG => imagepng($image, null, 9),
        IMAGETYPE_WEBP => imagewebp($image, null, $settings['quality']),
    };

    $binary = ob_get_clean();

    return $done && $binary !== '' ? $binary : null;
}

$before = $after = $count = $errors = 0;
$skipped = [];

$paths = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->isFile() && !$file->isLink() && $file->getSize() >= $settings['min'] * 1024) {
        $paths[] = str_replace('\\', '/', $file->getPathname());
    }
}

sort($paths);

foreach ($paths as $path) {

    $type = (@getimagesize($path) ?: [])[2] ?? null;

    if ($type === null) {
        continue;
    }

    $size = filesize($path);
    $label = sprintf('%s (%d KB)', $path, $size / 1024);

    if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        $skipped[] = "$label: format not supported";
        continue;
    }

    $backup = ASHES . $path;

    if (file_exists($backup)) {
        continue;
    }

    if ($type === IMAGETYPE_JPEG && !function_exists('exif_read_data')) {
        $skipped[] = "$label: the PHP exif extension is needed to keep JPEG rotation";
        continue;
    }

    // Animations would lose all their frames but the first
    if ($type !== IMAGETYPE_JPEG && preg_match('/acTL|ANIM/', file_get_contents($path, false, null, 0, 4096))) {
        $skipped[] = "$label: animated";
        continue;
    }

    $binary = shrink($path, $type, $settings);

    if ($binary === null) {
        $skipped[] = "$label: unreadable";
        continue;
    }

    // Not worth a loss of quality
    if (strlen($binary) > $size * 0.9) {
        continue;
    }

    if ($apply) {

        $temporary = $path . '.tmp';

        if (!is_dir(dirname($backup)) && !mkdir(dirname($backup), 0775, true)) {
            fail('Cannot create ' . dirname($backup));
        }

        // The original is safe before the image is replaced
        if (
            file_put_contents($temporary, $binary) !== strlen($binary)
            || !copy($path, $backup)
            || filesize($backup) !== $size
            || !chmod($temporary, fileperms($path) & 0777)
            || !rename($temporary, $path)
        ) {
            @unlink($temporary);
            fwrite(STDERR, "Failed: $path\n");
            $errors++;
            continue;
        }
    }

    printf("%s: %d KB -> %d KB\n", $path, $size / 1024, strlen($binary) / 1024);

    $before += $size;
    $after += strlen($binary);
    $count++;
}

if ($skipped) {
    echo "\nSkipped (" . count($skipped) . ")\n  - " . implode("\n  - ", $skipped) . "\n";
}

printf(
    "\n%d image(s) %s: %.1f MB -> %.1f MB\n",
    $count,
    $apply ? 'reduced' : 'can be reduced',
    $before / 1048576,
    $after / 1048576
);

if ($count && !$apply) {
    echo "Nothing was changed. Add --apply to replace them (originals are kept in " . ASHES . ").\n";
}

exit($errors ? 1 : 0);
