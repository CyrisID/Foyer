<?php

declare(strict_types=1);

namespace App\Web;

/**
 * Die Adresse eines Bildes, an einer Stelle fuer Twig-Filter und Controller.
 *
 * Woher es stammt, steht dem Pfad selbst an: TMDB liefert einen Pfad mit
 * fuehrendem Schraegstrich, OMDb eine vollstaendige Adresse, Plex einen Pfad
 * mit vorangestelltem s: oder d: fuer die Herkunft. Das genuegt zur
 * Unterscheidung und erspart es, die Quelle ueberall mitzuschleppen.
 *
 * Der Plex-Weg bekommt die Breite mit. Der Filter tat das seit 0.53, die
 * Detailseite und der Kalender nicht: Darstellerbilder und Kalenderposter
 * kamen von Plex in Originalgroesse, typisch 1000x1500 und mehrere hundert
 * Kilobyte fuer eine Kachel von hundert Pixeln.
 */
final class Bildadresse
{
    /** @param string $groesse TMDB-Groesse wie «w342» oder «original» */
    public static function fuer(mixed $pfad, string $groesse, string $urlBase): ?string
    {
        if (!is_string($pfad) || $pfad === '') {
            return null;
        }

        if (str_starts_with($pfad, 'http://') || str_starts_with($pfad, 'https://')) {
            return $pfad;
        }

        if (preg_match('#^[sd]:#', $pfad) === 1) {
            return $urlBase . '/plex-bild?pfad=' . rawurlencode($pfad)
                 . '&breite=' . (int) filter_var($groesse, FILTER_SANITIZE_NUMBER_INT);
        }

        return 'https://image.tmdb.org/t/p/' . $groesse . $pfad;
    }

    /**
     * Wie gross das Poster unter Entdecken geholt wird.
     *
     * Am Schreibtisch steht es seit 0.8.17 einmal je Werk und 150 Punkte
     * breit, auf hochaufloesenden Schirmen das Doppelte: w342. Am Telefon
     * bleibt es bei 54 Punkten und w154; mehr waere dort nur Datenvolumen.
     */
    public static function entdecken(): string
    {
        return Anfrage::istHandy() ? 'w154' : 'w342';
    }
}
