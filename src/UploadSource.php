<?php

declare(strict_types=1);

namespace UseNadia;

/**
 * A file to upload: a path (read part by part, never whole unless it goes
 * whole) or bytes.
 *
 * @internal
 */
final class UploadSource
{
    public function __construct(
        private readonly ?string $path,
        private readonly ?string $bytes,
        public readonly string $name,
        public readonly int $size,
    ) {
    }

    public function read(int $start, int $length): string
    {
        if ($this->bytes !== null) {
            return substr($this->bytes, $start, $length);
        }
        $handle = fopen((string) $this->path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException("Cannot read the file {$this->path}.");
        }
        try {
            fseek($handle, $start);

            return (string) stream_get_contents($handle, $length);
        } finally {
            fclose($handle);
        }
    }
}
