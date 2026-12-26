<?php

declare(strict_types=1);

namespace App\Library;

final class ScannedFile
{
    public function __construct(
        public readonly string $path,
        public readonly string $relativePath,
        public readonly string $filename,
        public readonly int $size,
    ) {
    }

    public function nameWithoutExtension(): string
    {
        return pathinfo($this->filename, PATHINFO_FILENAME);
    }
}
