<?php

declare(strict_types=1);

namespace App\Testing;

use App\Domain\MediaType;
use App\Parser\ParsedRelease;

/**
 * Ein gelesenes Release als kurze Zeile, fuer die Ausgabe der Tests.
 *
 * Stand bis 0.8.29 als describe() in ParsedRelease, gelesen wurde es dort aber
 * nur von Tests.
 */
final class ReleaseText
{
    public static function von(?ParsedRelease $r, string $sonst = ''): string
    {
        if ($r === null) {
            return $sonst;
        }

        if ($r->mediaType === MediaType::Movie) {
            return $r->year !== null ? "{$r->title} ({$r->year})" : $r->title;
        }

        if ($r->airDate !== null) {
            return "{$r->title} - {$r->airDate}";
        }

        if ($r->fullSeason) {
            return sprintf('%s - Staffel %02d', $r->title, $r->seasonNumber ?? 0);
        }

        return sprintf('%s - S%02dE%s', $r->title, $r->seasonNumber ?? 0, implode('E', array_map(
            static fn (int $n): string => sprintf('%02d', $n),
            $r->episodeNumbers
        )));
    }
}
