<?php

declare(strict_types=1);

namespace App\Metadata;

/**
 * Welche Staffeln einer Serie in einem Zeitfenster anfangen.
 *
 * Von einer Serie, die nicht im Bestand ist, will der Kalender den Start
 * wissen: die erste Folge einer neuen Serie oder einer neuen Staffel. Jede
 * weitere Folge stuende sonst Woche fuer Woche darin, von Serien, die hier
 * niemand verfolgt.
 *
 * Die Staffeln aus /tv/{id} tragen jeweils das Datum ihrer ersten Folge.
 * Staffel 0 sind Specials und kein Start. Fehlt einer angekuendigten Staffel
 * das Datum noch, steht ihre erste Folge oft schon unter
 * `next_episode_to_air`.
 */
final class Serienstart
{
    /**
     * @param array<string, mixed> $serie Antwort von /tv/{id}
     * @return list<array{staffel: int, termin: string}> nach Termin
     */
    public static function staffeln(array $serie, string $von, string $bis): array
    {
        $starts = [];

        foreach (is_array($serie['seasons'] ?? null) ? $serie['seasons'] : [] as $staffel) {
            if (is_array($staffel)) {
                self::nimm($starts, (int) ($staffel['season_number'] ?? 0), $staffel['air_date'] ?? null, $von, $bis);
            }
        }

        $naechste = $serie['next_episode_to_air'] ?? null;

        if (is_array($naechste) && (int) ($naechste['episode_number'] ?? 0) === 1) {
            self::nimm($starts, (int) ($naechste['season_number'] ?? 0), $naechste['air_date'] ?? null, $von, $bis);
        }

        asort($starts);

        $liste = [];

        foreach ($starts as $nummer => $termin) {
            $liste[] = ['staffel' => $nummer, 'termin' => $termin];
        }

        return $liste;
    }

    /** @param array<int, string> $starts */
    private static function nimm(array &$starts, int $nummer, mixed $wert, string $von, string $bis): void
    {
        $tag = substr(is_string($wert) ? $wert : '', 0, 10);

        if ($nummer < 1 || isset($starts[$nummer]) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $tag) !== 1
            || $tag < $von || $tag > $bis
        ) {
            return;
        }

        $starts[$nummer] = $tag;
    }
}
