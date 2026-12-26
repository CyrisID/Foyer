<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Domain\MediaType;

/**
 * Ein Suchtreffer, wie ihn die Trefferliste beim Hinzufuegen zeigt.
 *
 * providerId ist eine Zeichenkette, weil nicht jede Quelle nummeriert: TMDB
 * vergibt Zahlen, OMDb benutzt die IMDb-Kennung wie "tt0111161".
 */
final class SearchHit
{
    public function __construct(
        public readonly MediaType $mediaType,
        public readonly string $providerId,
        public readonly string $quelle,
        public readonly string $title,
        public readonly ?int $year,
        public readonly ?string $overview,
        public readonly ?string $posterPath,
        public readonly float $popularity = 0.0,
        public readonly ?string $originalTitle = null,
        /** Nur gesetzt, wenn die Quelle sie kennt. Der Indexer sucht damit gezielter. */
        public readonly ?int $tmdbId = null,
        public readonly ?string $imdbId = null,
    ) {
    }
}
