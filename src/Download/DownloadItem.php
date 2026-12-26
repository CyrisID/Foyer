<?php

declare(strict_types=1);

namespace App\Download;

final class DownloadItem
{
    public function __construct(
        public readonly string $downloadId,
        public readonly string $title,
        public readonly int $size,
        public readonly int $sizeLeft,
        public readonly string $status,
        public readonly ?string $outputPath = null,
        public readonly ?string $message = null,
    ) {
    }
}
