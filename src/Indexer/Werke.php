<?php

declare(strict_types=1);

namespace App\Indexer;

use App\Parser\ReleaseParser;

/**
 * Welche Treffer unter Entdecken dasselbe Werk sind.
 *
 * Jeder Treffer bekommt ein Poster. Dreissig Releases von «Dorn: Part Two»
 * sind aber ein Film und brauchen ein Bild, nicht dreissig Abrufe. Ein Werk
 * ist Art, bereinigter Titel und Jahr: «Dorn» von 2021 und von 1984 sind
 * zwei, «Dorn.Part.Two.2024» in 2160p und in 1080p eines.
 *
 * Was ein Treffer an Kennungen mitbringt, gilt fuer das ganze Werk: oft nennt
 * nur einer von drei Indexern die TMDB-Nummer, und ohne sie muesste fuer die
 * anderen zwei der Titel gesucht werden. Ebenso der Eintrag im Bestand.
 */
final class Werke
{
    /**
     * @param list<array<string, mixed>> $treffer
     * @return array{je_treffer: list<string>, werke: array<string, array{art:string, titel:string, jahr:?int,
     *     tmdb_id:?int, imdb_id:?string, tvdb_id:?int, item_id:?int}>}
     */
    public static function aus(array $treffer): array
    {
        $parser = new ReleaseParser();
        $je     = [];
        $werke  = [];

        foreach ($treffer as $t) {
            $art   = ($t['media_type'] ?? '') === 'series' ? 'series' : 'movie';
            $titel = trim((string) ($t['erkannt'] ?? ''));
            $jahr  = self::nummer($t['jahr'] ?? null);
            $rein  = $titel === '' ? '' : $parser->normaliseForMatching($titel);

            // Ohne erkannten Titel traegt nur noch die Kennung das Werk, und
            // ohne beides ist jeder Treffer sein eigenes.
            $merkmal = $rein !== ''
                ? $rein . ':' . ($jahr ?? '')
                : '#' . (string) ($t['tmdb_id'] ?? $t['imdb_id'] ?? $t['tvdb_id'] ?? $t['titel'] ?? '');

            // Kurz und ohne Sonderzeichen: der Schluessel steht im HTML als
            // data-werk und wird dort per Selektor gesucht.
            $schluessel = 'w' . substr(sha1($art . ':' . $merkmal), 0, 12);

            $werk = $werke[$schluessel] ?? [
                'art' => $art, 'titel' => $titel, 'jahr' => $jahr,
                'tmdb_id' => null, 'imdb_id' => null, 'tvdb_id' => null, 'item_id' => null,
            ];

            $werk['tmdb_id'] ??= self::nummer($t['tmdb_id'] ?? null);
            $werk['tvdb_id'] ??= self::nummer($t['tvdb_id'] ?? null);
            $werk['imdb_id'] ??= self::imdb($t['imdb_id'] ?? null);

            // «im_bestand» ist die Nummer des Eintrags, nicht nur ein Ja.
            $werk['item_id'] ??= is_int($t['im_bestand'] ?? null) && $t['im_bestand'] > 0 ? $t['im_bestand'] : null;

            $werke[$schluessel] = $werk;
            $je[]               = $schluessel;
        }

        return ['je_treffer' => $je, 'werke' => $werke];
    }

    private static function nummer(mixed $wert): ?int
    {
        return is_numeric($wert) && (int) $wert > 0 ? (int) $wert : null;
    }

    private static function imdb(mixed $wert): ?string
    {
        return is_string($wert) && preg_match('/^tt\d{5,10}$/', $wert) === 1 ? $wert : null;
    }
}
