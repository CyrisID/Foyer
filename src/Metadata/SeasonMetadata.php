<?php

declare(strict_types=1);

namespace App\Metadata;


/** Eine Staffel mit ihren Folgen. */
final class SeasonMetadata
{
    /** @param list<EpisodeMetadata> $episodes */
    public function __construct(
        public readonly int $number,
        public readonly ?string $title,
        public readonly ?string $posterPath,
        public readonly array $episodes,
    ) {
    }
}
