<?php

declare(strict_types=1);

namespace App\Metadata;


final class EpisodeMetadata
{
    public function __construct(
        public readonly int $number,
        public readonly ?string $title,
        public readonly ?string $overview,
        public readonly ?string $airDate,
        public readonly ?int $runtime,
    ) {
    }
}
