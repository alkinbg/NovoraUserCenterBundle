<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Avatar;

/** Decode only bounded JPEG/PNG images and discard all original metadata and bytes. */
final class AvatarImageProcessor
{
    public const int MAX_BYTES = 2 * 1024 * 1024;
    public const int MAX_DIMENSION = 2048;
    public const int SIZE = 256;
    public const int MAX_OUTPUT_BYTES = 512 * 1024;

    public function normalize(string $bytes): string
    {
        if ('' === $bytes || strlen($bytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Invalid avatar size.');
        }
        $info = @getimagesizefromstring($bytes);
        if (false === $info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
            || $info[0] < 1 || $info[1] < 1 || $info[0] > self::MAX_DIMENSION || $info[1] > self::MAX_DIMENSION) {
            throw new \InvalidArgumentException('Unsupported avatar image.');
        }
        $image = @imagecreatefromstring($bytes);
        if (false === $image) {
            throw new \InvalidArgumentException('Avatar image could not be decoded.');
        }
        $target = imagecreatetruecolor(self::SIZE, self::SIZE);
        if (false === $target) {
            throw new \RuntimeException('Avatar image allocation failed.');
        }
        imagealphablending($target, false);
        imagesavealpha($target, true);
        $edge = min($info[0], $info[1]);
        if (!imagecopyresampled($target, $image, 0, 0, intdiv($info[0] - $edge, 2), intdiv($info[1] - $edge, 2), self::SIZE, self::SIZE, $edge, $edge)) {
            throw new \RuntimeException('Avatar image resizing failed.');
        }
        $stream = fopen('php://temp', 'w+b');
        if (false === $stream) {
            throw new \RuntimeException('Avatar image stream unavailable.');
        }

        try {
            if (!imagepng($target, $stream) || !rewind($stream)) {
                throw new \RuntimeException('Avatar image encoding failed.');
            }
            $png = stream_get_contents($stream, self::MAX_OUTPUT_BYTES + 1);
            if (false === $png || '' === $png || strlen($png) > self::MAX_OUTPUT_BYTES) {
                throw new \RuntimeException('Avatar image encoding exceeded its bound.');
            }

            return $png;
        } finally {
            fclose($stream);
        }
    }
}
