<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Domain\MediaType;

/** Vollstaendige Angaben zu einem Film oder einer Serie. */
final class ItemMetadata
{
    /**
     * @param list<string>            $genres
     * @param list<string>            $alternativeTitles
     * @param array<string, mixed>    $images
     * @param array<string, mixed>    $ratings
     */
    public function __construct(
        public readonly MediaType $mediaType,
        /** Die Kennung bei der Quelle, die diese Angaben geliefert hat. */
        public readonly string $providerId,
        /** Welche Quelle das war, etwa tmdb oder omdb. */
        public readonly string $quelle,
        public readonly string $title,
        public readonly ?int $year,
        public readonly ?string $overview,
        public readonly string $status,
        public readonly int $runtime,
        public readonly array $genres = [],
        public readonly array $images = [],
        public readonly array $ratings = [],
        /**
         * Wer mitspielt und wer Regie gefuehrt hat, in der Reihenfolge, in der
         * die Quelle sie nennt — bei TMDB ist das die Reihenfolge im Abspann,
         * also von der Hauptrolle abwaerts.
         *
         * @var array{cast?:list<array<string,mixed>>, crew?:list<array<string,mixed>>}
         */
        public readonly array $people = [],
        public readonly array $alternativeTitles = [],
        public readonly ?string $imdbId = null,
        public readonly ?int $tvdbId = null,
        public readonly ?int $tmdbId = null,
        public readonly ?string $certification = null,
        public readonly ?string $network = null,
        public readonly ?string $originalLanguage = null,
        public readonly ?string $releaseDate = null,
        /**
         * Die Reihe, zu der ein Film gehoert — «Dorn (Reihe)» und aehnliches.
         *
         * TMDB fuehrt das als collection. Wer Teil eins hat, will meistens
         * auch die anderen, und ohne diese Angabe muesste er selbst darauf
         * kommen, dass es sie gibt.
         *
         * @var array{id:int, name:string}|null
         */
        public readonly ?array $reihe = null,
    ) {
    }
}
