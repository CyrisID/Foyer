<?php

declare(strict_types=1);

namespace App\Metadata;

/**
 * Ob ein Filmtermin eine Neuerscheinung ist oder eine Wiederauffuehrung.
 *
 * TMDB fuehrt jeden Termin, auch die spaeten. Ein Sender zeigt einen Film von
 * 2010 und stellt ihn in die Mediathek; bei TMDB steht das als digitale
 * Veroeffentlichung in Deutschland. Ein Film von 1993 kommt noch einmal ins
 * Kino. Die Suche nach Terminen in einem Zeitfenster findet beide, und der
 * Kalender zeigte sie als Heimkino und Kinostart, als waeren es neue Filme.
 *
 * Zwei Pruefungen, weil keine allein reicht:
 *
 *  1. Der Termin muss der erste seiner Art in der Region sein. Was es seit
 *     2001 auf DVD gibt, wird durch die Mediathek nicht neu.
 *  2. Er darf hoechstens zwei Jahre nach der Erstveroeffentlichung liegen.
 *     Aeltere Filme haben bei TMDB oft gar keinen deutschen Heimkinotermin:
 *     dann ist die Mediathek der erste, den TMDB kennt.
 *
 * Zwei Jahre lassen Platz fuer Filme, die spaet nach Deutschland kommen:
 * Festivalfilme, Anime, kleine Verleihe. Echte Termine liegen meist wenige
 * Monate nach der Erstveroeffentlichung, Wiederauffuehrungen viele Jahre danach.
 */
final class Neuerscheinung
{
    /** Die Arten, wie sie upcoming_release fuehrt. */
    public const KINO     = 3;
    public const HEIMKINO = 4;

    /** Spaeter als das nach der Erstveroeffentlichung ist ein Termin kein neuer Film mehr. */
    public const HOECHSTENS_TAGE = 730;

    /**
     * Der Tag fuer den Kalender, oder warum der Film dort nicht hingehoert.
     *
     * Kino ist der erste regulaere Kinostart (TMDB-Typ 3), ersatzweise die
     * erste eingeschraenkte Vorfuehrung (Typ 2) — dieselbe Rangfolge wie bei
     * der Abfrage mit «3|2». Heimkino ist das erste Erscheinen digital (4) oder
     * auf Scheibe (5), was zuerst kam.
     *
     * @param array<string, mixed> $film     Antwort von /movie/{id} mit release_dates
     * @param ?string              $gemeldet Termin aus der Suche; gilt nur, wenn der
     *                                       Film selbst keinen Termin der Art nennt
     * @return array{termin: ?string, grund: ?string}
     *         «termin» gesetzt: neu, im Fenster. «grund» gesetzt: nicht neu.
     *         Beides null: neu, aber erst nach dem Fenster.
     */
    public static function bewerte(
        int $art,
        array $film,
        string $region,
        string $von,
        string $bis,
        ?string $gemeldet = null,
    ): array {
        $region   = strtoupper($region);
        $hier     = [];
        $ueberall = [];

        $laender = $film['release_dates']['results'] ?? [];

        foreach (is_array($laender) ? $laender : [] as $land) {
            if (!is_array($land) || !is_array($land['release_dates'] ?? null)) {
                continue;
            }

            $inRegion = strtoupper((string) ($land['iso_3166_1'] ?? '')) === $region;

            foreach ($land['release_dates'] as $eintrag) {
                if (!is_array($eintrag)) {
                    continue;
                }

                $tag = self::tag($eintrag['release_date'] ?? null);

                if ($tag === null) {
                    continue;
                }

                $typ = (int) ($eintrag['type'] ?? 0);

                // Eine Festivalpremiere (Typ 1) ist noch kein Erscheinen.
                if ($typ >= 2) {
                    $ueberall[] = $tag;
                }

                if ($inRegion) {
                    $hier[$typ][] = $tag;
                }
            }
        }

        $termin = $art === self::KINO
            ? (self::frueheste($hier[3] ?? []) ?? self::frueheste($hier[2] ?? []))
            : self::frueheste(array_merge($hier[4] ?? [], $hier[5] ?? []));

        $termin ??= self::tag($gemeldet);

        if ($termin === null || $termin > $bis) {
            return ['termin' => null, 'grund' => null];
        }

        if ($termin < $von) {
            return ['termin' => null, 'grund' => sprintf(
                'kam in %s schon am %s %s',
                $region,
                self::datum($termin),
                $art === self::KINO ? 'ins Kino' : 'ins Heimkino'
            )];
        }

        $erst = self::tag($film['release_date'] ?? null) ?? self::frueheste($ueberall);

        if ($erst !== null && self::tageZwischen($erst, $termin) > self::HOECHSTENS_TAGE) {
            return ['termin' => null, 'grund' => 'Wiederaufführung, erstmals erschienen ' . substr($erst, 0, 4)];
        }

        return ['termin' => $termin, 'grund' => null];
    }

    /** «2026-10-11T00:00:00.000Z» und «2026-10-11» werden zu «2026-10-11», alles andere zu null. */
    private static function tag(mixed $wert): ?string
    {
        $tag = substr(is_string($wert) ? $wert : '', 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $tag) === 1 ? $tag : null;
    }

    /** @param list<string> $tage */
    private static function frueheste(array $tage): ?string
    {
        return $tage === [] ? null : min($tage);
    }

    private static function tageZwischen(string $von, string $bis): int
    {
        return (int) round((strtotime($bis . ' 12:00') - strtotime($von . ' 12:00')) / 86400);
    }

    private static function datum(string $tag): string
    {
        return date('d.m.Y', (int) strtotime($tag));
    }
}
