<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Querverweise auf fremde Kataloge, in einer Form.
 *
 * Indexer schreiben die IMDb-Kennung mal als «tt0133093», mal als «0133093»
 * oder «133093». TMDB und OMDb erwarten die erste Form, und in der Datenbank
 * steht sie ebenfalls so. Alles, was hier hereinkommt, wird darauf gebracht.
 */
final class Kennung
{
    /** «tt» und mindestens sieben Ziffern, oder null, wenn es keine Kennung ist. */
    public static function imdb(mixed $wert): ?string
    {
        if ($wert === null) {
            return null;
        }

        if (preg_match('/^(?:tt)?0*(\d{1,10})$/i', trim((string) $wert), $teile) !== 1 || (int) $teile[1] === 0) {
            return null;
        }

        return 'tt' . str_pad($teile[1], 7, '0', STR_PAD_LEFT);
    }

    /** Was die Spalten fuer TMDB- und TVDB-Nummern fassen (INT UNSIGNED). */
    private const HOECHSTE_NUMMER = 4294967295;

    /**
     * Eine positive Nummer (TMDB, TVDB), sonst null. 0 steht bei Indexern fuer
     * «unbekannt».
     *
     * Was nicht in die Spalte passt, ist keine Nummer: sonst scheiterte ein
     * Antrag mit einer erfundenen Riesenzahl erst am INSERT, als Fehlerseite.
     */
    public static function nummer(mixed $wert): ?int
    {
        if (!is_numeric($wert)) {
            return null;
        }

        // Ueber die Gleitkommazahl verglichen: «99999999999999999999» liefe
        // als Ganzzahl auf den Hoechstwert von PHP auf und saehe gueltig aus.
        $zahl = (float) $wert;

        return $zahl >= 1 && $zahl <= self::HOECHSTE_NUMMER ? (int) $zahl : null;
    }
}
