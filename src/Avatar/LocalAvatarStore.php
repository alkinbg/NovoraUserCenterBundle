<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Avatar;

/** One normalized file per source-scoped account, in a trusted private directory. */
final readonly class LocalAvatarStore
{
    public function __construct(
        private string $directory,
        private string $source,
        private AvatarImageProcessor $processor,
    ) {
        if (!preg_match('~^(?:/|[a-zA-Z]:[\\\\/])~', $directory)
            || !preg_match('/\A[a-z0-9][a-z0-9_.-]{0,63}\z/', $source)) {
            throw new \InvalidArgumentException('An absolute private avatar directory and stable source are required.');
        }
        if (!extension_loaded('gd')) {
            throw new \LogicException('The local avatar store requires ext-gd.');
        }
    }

    public function exists(string $id): bool
    {
        $path = $this->path($id);

        return is_file($path) && !is_link($path);
    }

    public function read(string $id): ?string
    {
        if (!$this->exists($id)) {
            return null;
        }
        $bytes = @file_get_contents($this->path($id), false, null, 0, AvatarImageProcessor::MAX_OUTPUT_BYTES + 1);
        if (false === $bytes || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n") || strlen($bytes) > AvatarImageProcessor::MAX_OUTPUT_BYTES) {
            throw new \RuntimeException('Stored avatar could not be read.');
        }

        return $bytes;
    }

    public function replace(string $id, string $bytes): void
    {
        $path = $this->path($id);
        $png = $this->processor->normalize($bytes);
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Avatar directory could not be created.');
        }
        if (is_link($this->directory) || is_link($path)) {
            throw new \RuntimeException('Unexpected avatar storage link.');
        }
        $temporary = rtrim($this->directory, '/\\').'/.'.bin2hex(random_bytes(16)).'.tmp';
        $stream = @fopen($temporary, 'xb');
        if (false === $stream) {
            throw new \RuntimeException('Avatar temporary file could not be created.');
        }

        try {
            try {
                if (!chmod($temporary, 0600) || fwrite($stream, $png) !== strlen($png)) {
                    throw new \RuntimeException('Avatar image could not be stored.');
                }
            } finally {
                fclose($stream);
            }
            if (!@rename($temporary, $path)) {
                throw new \RuntimeException('Avatar image could not be replaced.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /** Also usable by host-owned account-deletion workflows. */
    public function remove(string $id): void
    {
        $path = $this->path($id);
        if (is_link($path)) {
            throw new \RuntimeException('Unexpected avatar storage link.');
        }
        if (is_file($path) && !@unlink($path) && is_file($path)) {
            throw new \RuntimeException('Avatar image could not be removed.');
        }
    }

    private function path(string $id): string
    {
        if (is_link($this->directory)) {
            throw new \RuntimeException('Unexpected avatar storage link.');
        }
        if ('' === $id || strlen($id) > 256 || !preg_match('//u', $id) || str_contains($id, "\0")) {
            throw new \InvalidArgumentException('Invalid stable avatar identity.');
        }

        return rtrim($this->directory, '/\\').'/'.hash('sha256', $this->source."\0".$id).'.png';
    }
}
