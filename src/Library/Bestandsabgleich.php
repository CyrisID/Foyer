<?php

declare(strict_types=1);

namespace App\Library;

use App\Core\Database;
use App\Parser\ReleaseParser;

/**
 * Was aus einer Liste von TMDB-Titeln schon im Bestand ist.
 *
 * Fuer die Darstellerseite: zu jedem Film und jeder Serie, ob sie da ist,
 * gerade laedt, gesucht wird, angefragt ist oder fehlt — dieselben Zustaende
 * wie im Reihenband, dazu «angefragt» fuer offene Antraege.
 *
 * Gesucht wird zuerst ueber die TMDB-Nummer, eine Abfrage je Art. Was so nicht
 * gefunden wird, ueber bereinigten Titel und Jahr, aber nur unter Eintraegen
 * ohne Nummer: einer, den Plex zugeordnet hat, kennt sie manchmal nicht und
 * galt sonst als «fehlt», obwohl die Datei danebenliegt. Die Nummer wird dann
 * nachgetragen, wie es auch das Reihenband tut.
 */
final class Bestandsabgleich
{
    public const VORHANDEN  = 'vorhanden';
    public const LAEDT      = 'laedt';
    public const VORGEMERKT = 'vorgemerkt';
    public const ANGEFRAGT  = 'angefragt';
    public const FEHLT      = 'fehlt';

    /** Nur aus nachEintrag(): vorgemerkt, aber gerade nicht gesucht. */
    public const PAUSIERT   = 'pausiert';

    /** Eine Abfrage traegt hoechstens so viele Nummern. */
    private const STUECK = 500;

    public function __construct(private readonly Database $database)
    {
    }

    /**
     * @param list<array{art:string, tmdb_id:int, title:string, year:?int}> $titel
     * @return array<string, array{zustand:string, item_id:?int}> nach «art:tmdb_id»
     */
    public function zustaende(array $titel): array
    {
        $ergebnis = [];

        foreach (['movie', 'series'] as $art) {
            $liste = array_values(array_filter(
                $titel,
                static fn (array $t): bool => $t['art'] === $art && (int) $t['tmdb_id'] > 0
            ));

            if ($liste === []) {
                continue;
            }

            $nummern = array_values(array_unique(array_map(static fn (array $t): int => (int) $t['tmdb_id'], $liste)));
            $bekannt = $this->nachNummer($art, $nummern);
            $bekannt += $this->nachTitel($art, array_values(array_filter(
                $liste,
                static fn (array $t): bool => !isset($bekannt[(int) $t['tmdb_id']]) && $t['year'] !== null
            )));
            $angefragt = $this->angefragt($art, $nummern);

            foreach ($nummern as $nummer) {
                $eintrag = $bekannt[$nummer] ?? null;

                $ergebnis[$art . ':' . $nummer] = [
                    'zustand' => match (true) {
                        $eintrag !== null          => self::zustand($eintrag),
                        isset($angefragt[$nummer]) => self::ANGEFRAGT,
                        default                    => self::FEHLT,
                    },
                    'item_id' => $eintrag === null ? null : (int) $eintrag['id'],
                ];
            }
        }

        return $ergebnis;
    }

    /**
     * Dieselben Zustaende zu Eintraegen, die schon gefunden sind.
     *
     * Fuer Entdecken: dort steht zu jedem Treffer die Nummer seines Eintrags.
     * Dass es den Eintrag gibt, heisst noch nicht, dass die Datei da ist.
     *
     * @param list<int> $ids
     * @return array<int, string> VORHANDEN, LAEDT, VORGEMERKT oder PAUSIERT je Eintrag
     */
    public function nachEintrag(array $ids): array
    {
        $zustaende = [];

        foreach (array_chunk(array_values(array_unique($ids)), self::STUECK) as $teil) {
            $platzhalter = implode(',', array_fill(0, count($teil), '?'));

            foreach ($this->database->all($this->auswahl() . " WHERE i.id IN ($platzhalter)", $teil) as $zeile) {
                $zustand = self::zustand($zeile);

                $zustaende[(int) $zeile['id']] = $zustand === self::VORGEMERKT && (int) $zeile['monitored'] === 0
                    ? self::PAUSIERT
                    : $zustand;
            }
        }

        return $zustaende;
    }

    /** @param array<string, mixed> $eintrag Zeile aus auswahl() */
    private static function zustand(array $eintrag): string
    {
        return match (true) {
            (int) $eintrag['dateien'] > 0 => self::VORHANDEN,
            (int) $eintrag['laeuft'] > 0  => self::LAEDT,
            default                       => self::VORGEMERKT,
        };
    }

    /**
     * @param list<int> $nummern
     * @return array<int, array<string, mixed>>
     */
    private function nachNummer(string $art, array $nummern): array
    {
        $bekannt = [];

        foreach (array_chunk($nummern, self::STUECK) as $teil) {
            $platzhalter = implode(',', array_fill(0, count($teil), '?'));

            foreach ($this->database->all(
                $this->auswahl() . " WHERE i.media_type = ? AND i.tmdb_id IN ($platzhalter)",
                [$art, ...$teil]
            ) as $zeile) {
                $bekannt[(int) $zeile['tmdb_id']] = $zeile;
            }
        }

        return $bekannt;
    }

    /**
     * Der zweite Weg, mit einer Abfrage fuer alle offenen Titel.
     *
     * Ein Eintrag passt zu hoechstens einem Titel: zwei verschiedene Filme
     * gleichen Namens aus demselben Jahr bekaemen sonst beide seine Datei.
     *
     * @param list<array{art:string, tmdb_id:int, title:string, year:?int}> $offen
     * @return array<int, array<string, mixed>>
     */
    private function nachTitel(string $art, array $offen): array
    {
        if ($offen === []) {
            return [];
        }

        $parser = new ReleaseParser();
        $nachSchluessel = [];

        foreach ($offen as $titel) {
            $nachSchluessel[$parser->normaliseForMatching($titel['title'])][] = $titel;
        }

        $bekannt  = [];
        $vergeben = [];

        foreach (array_chunk(array_keys($nachSchluessel), self::STUECK) as $teil) {
            $platzhalter = implode(',', array_fill(0, count($teil), '?'));

            foreach ($this->database->all(
                $this->auswahl() . " WHERE i.media_type = ? AND (i.tmdb_id IS NULL OR i.tmdb_id = 0)
                                       AND i.clean_title IN ($platzhalter)",
                [$art, ...array_map('strval', $teil)]
            ) as $zeile) {
                foreach ($nachSchluessel[(string) $zeile['clean_title']] ?? [] as $titel) {
                    $nummer = (int) $titel['tmdb_id'];

                    if (isset($bekannt[$nummer]) || isset($vergeben[(int) $zeile['id']])
                        || (int) $zeile['year'] !== (int) $titel['year']
                    ) {
                        continue;
                    }

                    $bekannt[$nummer]               = $zeile;
                    $vergeben[(int) $zeile['id']] = true;

                    // Beim naechsten Mal ueber den kurzen Weg. Scheitert das
                    // Nachtragen, bleibt die Anzeige trotzdem richtig.
                    try {
                        $this->database->execute(
                            'UPDATE media_item SET tmdb_id = ? WHERE id = ? AND (tmdb_id IS NULL OR tmdb_id = 0)',
                            [$nummer, (int) $zeile['id']]
                        );
                    } catch (\Throwable) {
                    }

                    break;
                }
            }
        }

        return $bekannt;
    }

    /**
     * Offene Antraege auf diese Titel, die noch keinen Eintrag haben.
     *
     * @param list<int> $nummern
     * @return array<int, true>
     */
    private function angefragt(string $art, array $nummern): array
    {
        $angefragt = [];

        foreach (array_chunk($nummern, self::STUECK) as $teil) {
            $platzhalter = implode(',', array_fill(0, count($teil), '?'));

            foreach ($this->database->all(
                "SELECT DISTINCT tmdb_id FROM request
                  WHERE media_type = ? AND tmdb_id IN ($platzhalter) AND status IN ('pending', 'approved')",
                [$art, ...$teil]
            ) as $zeile) {
                $angefragt[(int) $zeile['tmdb_id']] = true;
            }
        }

        return $angefragt;
    }

    private function auswahl(): string
    {
        // Laeuft gerade ein Download dazu? Nur laufende zaehlen; ein
        // importierter Auftrag bleibt in der Tabelle stehen.
        return "SELECT i.id, i.tmdb_id, i.clean_title, i.year, i.monitored,
                       (SELECT COUNT(*) FROM media_file f WHERE f.item_id = i.id) AS dateien,
                       (SELECT COUNT(*) FROM queue_item q
                         WHERE q.item_id = i.id AND q.status NOT IN ('imported', 'failed')) AS laeuft
                  FROM media_item i";
    }
}
