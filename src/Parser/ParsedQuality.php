<?php

declare(strict_types=1);

namespace App\Parser;

final class ParsedQuality
{
    public function __construct(
        public readonly int $qualityId,
        public readonly int $revision,
        public readonly string $source,
        public readonly int $resolution,
    ) {
    }
}
