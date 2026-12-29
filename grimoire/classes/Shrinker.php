<?php

/**
 * Reduces heavy images of contents/ without renaming them.
 *
 * Originals are kept in grimoire/ashes/, and a reduced image is never processed
 * again, unless its original is uploaded once more.
 */
class Shrinker
{
    public const ASHES = 'grimoire/ashes/';

    private const FORMATS = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

    private string $root;
    private int $size;
    private int $quality;
    private int $min;

    /**
     * @param string $folder Folder of contents/, or '' for all of them
     * @param int $size Maximum width and height, in pixels
     * @param int $quality JPEG and WebP quality, from 1 to 100
     * @param int $min Ignore images lighter than this, in KB
     */
    public function __construct(string $folder = '', int $size = 1600, int $quality = 82, int $min = 300)
    {
        $this->root = rtrim('contents/' . $folder, '/');
        $this->size = $size;
        $this->quality = $quality;
        $this->min = $min;

        if (!is_dir($this->root)) {
            throw new InvalidArgumentException("Unknown folder: {$this->root}");
        }

        if ($size < 1 || $quality < 1 || $quality > 100) {
            throw new InvalidArgumentException('Size must be at least 1, and quality between 1 and 100.');
        }
    }

    public static function isAvailable(): bool
    {
        return extension_loaded('gd');
    }

    /**
     * Heavy images that were not processed yet, with their size in bytes.
     *
     * @return array<string, int>
     */
    public function getCandidates(): array
    {
        $candidates = [];

        foreach ($this->getHeavyFiles() as $path => $size) {
            if (in_array($this->getType($path), self::FORMATS, true)) {
                $candidates[$path] = $size;
            }
        }

        return $candidates;
    }

    /**
     * Process images in alphabetical order.
     *
     * @param bool $apply Replace images, or only compute the possible gains
     * @param string $after Start after this path, to resume a previous run
     * @param float $seconds Stop starting new images after this time, 0 for no limit
     * @return array{reduced: array, skipped: string[], errors: string[], next: ?string}
     *         "next" is the path to resume after, or null when everything is done
     */
    public function run(bool $apply, string $after = '', float $seconds = 0): array
    {
        $start = microtime(true);
        $result = ['reduced' => [], 'skipped' => [], 'errors' => [], 'next' => null];
        $last = $after;

        foreach ($this->getHeavyFiles() as $path => $size) {

            if (strcmp($path, $after) <= 0) {
                continue;
            }

            if ($seconds > 0 && $last !== $after && microtime(true) - $start > $seconds) {
                $result['next'] = $last;
                break;
            }

            $last = $path;
            $type = $this->getType($path);

            if ($type === null) {
                continue;
            }

            $obstacle = $this->findObstacle($path, $type);
            $binary = $obstacle === null ? $this->shrink($path, $type) : null;

            if ($binary === null) {
                $result['skipped'][] = sprintf('%s (%d KB): %s', $path, $size / 1024, $obstacle ?? 'unreadable');
                continue;
            }

            // Not worth a loss of quality
            if (strlen($binary) > $size * 0.9) {
                continue;
            }

            if ($apply && !$this->replace($path, $binary)) {
                $result['errors'][] = $path;
                continue;
            }

            $result['reduced'][] = ['path' => $path, 'before' => $size, 'after' => strlen($binary)];
        }

        return $result;
    }

    /**
     * @return array<string, int>
     */
    private function getHeavyFiles(): array
    {
        $files = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {

            $path = str_replace('\\', '/', $file->getPathname());

            if (
                $file->isFile()
                && !$file->isLink()
                && $file->getSize() >= $this->min * 1024
                && !$this->isReduced($path, $file->getSize())
            ) {
                $files[$path] = $file->getSize();
            }
        }

        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * An image as heavy as its kept original was uploaded again since.
     */
    private function isReduced(string $path, int $size): bool
    {
        return is_file(self::ASHES . $path) && filesize(self::ASHES . $path) !== $size;
    }

    private function getType(string $path): ?int
    {
        return (@getimagesize($path) ?: [])[2] ?? null;
    }

    /**
     * Reason why an image must be left untouched, or null.
     */
    private function findObstacle(string $path, int $type): ?string
    {
        if (!in_array($type, self::FORMATS, true)) {
            return 'format not supported';
        }

        if ($type === IMAGETYPE_JPEG && !function_exists('exif_read_data')) {
            return 'the PHP exif extension is needed to keep JPEG rotation';
        }

        // Animations would lose all their frames but the first
        if ($type !== IMAGETYPE_JPEG && preg_match('/acTL|ANIM/', file_get_contents($path, false, null, 0, 4096))) {
            return 'animated';
        }

        // Running out of memory would kill the whole run
        [$width, $height] = getimagesize($path);
        $needed = ($width * $height * 2 + $this->size ** 2) * 5;
        $limit = self::getMemoryLimit();

        if ($limit > 0 && memory_get_usage() + $needed > $limit) {
            return 'too large for the memory of this server';
        }

        return null;
    }

    private static function getMemoryLimit(): int
    {
        $limit = trim((string) ini_get('memory_limit'));
        $units = ['k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3];

        return (int) $limit * ($units[strtolower(substr($limit, -1))] ?? 1);
    }

    /**
     * Return the reduced image as binary data, or null when it cannot be read.
     */
    private function shrink(string $path, int $type): ?string
    {
        $image = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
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
        $ratio = min(1, $this->size / max($width, $height));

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

        if ($type === IMAGETYPE_JPEG) {
            imageinterlace($image, true);
            $done = imagejpeg($image, null, $this->quality);
        } elseif ($type === IMAGETYPE_PNG) {
            $done = imagepng($image, null, 9);
        } else {
            $done = imagewebp($image, null, $this->quality);
        }

        $binary = ob_get_clean();

        return $done && $binary !== '' ? $binary : null;
    }

    private function replace(string $path, string $binary): bool
    {
        $backup = self::ASHES . $path;
        $temporary = $path . '.tmp';

        if (!is_dir(dirname($backup)) && !@mkdir(dirname($backup), 0775, true)) {
            return false;
        }

        if (@file_put_contents($temporary, $binary) !== strlen($binary)) {
            @unlink($temporary);
            return false;
        }

        // The original must be safe before the image is replaced
        if (!@copy($path, $backup) || filesize($backup) !== filesize($path)) {
            @unlink($temporary);
            @unlink($backup);
            return false;
        }

        @chmod($temporary, fileperms($path) & 0777);

        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            @unlink($backup);
            return false;
        }

        return true;
    }
}
