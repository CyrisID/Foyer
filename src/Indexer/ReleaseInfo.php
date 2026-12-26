<?php

declare(strict_types=1);

namespace App\Indexer;

final class ReleaseInfo
{
    public function __construct(
        public readonly string $title,
        public readonly string $downloadUrl,
        public readonly string $guid,
        public readonly int $size,
        public readonly ?\DateTimeImmutable $publishedAt,
        public readonly int $indexerId,
        public readonly string $indexerName,
        public readonly ?int $tmdbId = null,
        public readonly ?int $tvdbId = null,
        public readonly ?string $imdbId = null,
        /**
         * Was der Indexer selbst zur Tonsprache sagt, als Kuerzel. Leer heisst
         * nur, dass er nichts gesagt hat — Newznab garantiert das Merkmal
         * nicht. Es hat Vorrang vor dem Namen, denn der Indexer sieht in den
         * Beitrag, der Parser nur auf die Zeichenkette.
         *
         * @var list<string>
         */
        public readonly array $sprachen = [],

        /**
         * Die Bildbreite, wie der Indexer sie angibt — 0, wenn er schweigt.
         *
         * Aus dem Merkmal «resolution», das als «3840x2160 1.78:1» kommt.
         * Die Breite, nicht die Hoehe: ein Kinofilm im Breitbild misst
         * 1920x800, und nach der Hoehe waere das 720p. Damit liesse er sich
         * von einem 1080p-Release ueberschreiben.
         */
        public readonly int $breite = 0,
    ) {
    }

    public function ageInDays(): float
    {
        if ($this->publishedAt === null) {
            return 0.0;
        }

        return (time() - $this->publishedAt->getTimestamp()) / 86400;
    }
}
