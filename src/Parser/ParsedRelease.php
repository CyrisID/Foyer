<?php

declare(strict_types=1);

namespace App\Parser;

use App\Domain\MediaType;

final class ParsedRelease
{
    /** @param list<int> $episodeNumbers */
    public function __construct(
        public readonly string $originalTitle,
        public readonly MediaType $mediaType,
        public readonly string $title,
        public readonly string $cleanTitle,
        public readonly ?int $year = null,
        public readonly ?int $seasonNumber = null,
        public readonly array $episodeNumbers = [],
        public readonly ?int $absoluteNumber = null,
        public readonly ?string $airDate = null,
        public readonly ?string $releaseGroup = null,
        public readonly bool $fullSeason = false,
        public readonly ?ParsedQuality $quality = null,
    ) {
    }
}
