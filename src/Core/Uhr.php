<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Zeitpunkte aus der Datenbank, in PHP gelesen.
 *
 * Die Tabellen fuehren Ortszeit ohne Zone. Das geht an 364 Tagen im Jahr gut
 * und an einem nicht: am Ende der Sommerzeit gibt es die Stunde zwischen zwei
 * und drei Uhr zweimal, und «02:30» ist dann zweideutig. strtotime() nimmt
 * die spaetere der beiden Deutungen. In der ersten der beiden Stunden lag
 * damit alles, was gerade erst geschrieben wurde, fuer PHP eine Stunde in der
 * Zukunft: die Selbstpruefung des Dienstes meldete, die Uhren von PHP und
 * Datenbank wichen um 3600 Sekunden ab, die Anmeldebremse rechnete eine
 * Stunde zu viel, und der RSS-Abruf hielt sich fuer gerade erst gelaufen.
 *
 * Fuer einen Zeitpunkt, der schon war, laesst sich das entscheiden: liegt die
 * spaetere Deutung in der Zukunft, kann nur die fruehere gemeint sein.
 */
final class Uhr
{
    /**
     * Ein Zeitpunkt der Datenbank (Y-m-d H:i:s) als Unixzeit.
     *
     * @param int|null $jetzt die laufende Unixzeit; nur fuer Tests gesetzt
     */
    public static function ausDatenbank(string $ortszeit, ?int $jetzt = null): int
    {
        $jetzt ??= time();
        $zeit    = strtotime($ortszeit);

        if ($zeit === false) {
            return 0;
        }

        // Zweideutig ist die Angabe, wenn eine Stunde frueher dieselbe
        // Wanduhrzeit galt.
        $zweideutig = date('Y-m-d H:i:s', $zeit - 3600) === date('Y-m-d H:i:s', $zeit);

        return $zweideutig && $zeit > $jetzt ? $zeit - 3600 : $zeit;
    }

    /**
     * Wie viele Sekunden seit einem Zeitpunkt der Datenbank vergangen sind,
     * nie weniger als null.
     *
     * Null statt einer negativen Zahl: in der zweiten der beiden doppelten
     * Stunden liegt, was in der ersten geschrieben wurde, dem Wortlaut nach
     * bis zu eine Stunde voraus.
     */
    public static function vergangenSeit(string $ortszeit, ?int $jetzt = null): int
    {
        $jetzt ??= time();

        return max(0, $jetzt - self::ausDatenbank($ortszeit, $jetzt));
    }
}
