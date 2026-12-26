<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Core\Database;
use App\Domain\MediaType;
use App\Parser\ReleaseParser;

/**
 * Das Poster zu einem Werk unter Entdecken, je Werk einmal geholt.
 *
 * Woher, in dieser Reihenfolge: aus dem Bestand, wenn das Werk dort steht
 * (ohne Abruf); ueber die TMDB-Nummer, die der Indexer nennt; ueber die IMDb-
 * oder TVDB-Kennung; zuletzt ueber Titel und Jahr, und dann nur bei einem
 * eindeutigen Treffer. Lieber kein Bild als ein falsches.
 *
 * Was TMDB geantwortet hat, liegt im Zwischenspeicher (var/cache/poster-…),
 * unter jeder Kennung, ueber die das Werk gefunden wurde. Derselbe Film unter
 * einem anderen Releasenamen, von einem anderen Indexer oder bei der naechsten
 * Suche kostet damit keinen Abruf mehr. Ein Bild gilt sechzig Tage, «keins»
 * einen Tag: bis dahin hat vielleicht ein Indexer die Nummer nachgereicht.
 *
 * Seit 0.8.17 kommen Titel und Jahr mit, wie Bestand oder TMDB sie nennen
 * (angaben()): am Schreibtisch steht jedes Werk als Block mit Kopf, und dort
 * soll «Der Wüstenwind» stehen, nicht «Der Wuestenwind» aus dem
 * Releasenamen. Dafuer genuegen dieselben Abrufe, die das Poster ohnehin holt.
 */
final class PosterSuche
{
    public const TAGE_BILD  = 60;
    public const TAGE_KEINS = 1;

    private bool $gestoert = false;
    private bool $gefragt  = false;
    private readonly ReleaseParser $parser;

    /** @var array<string, array{titel: string, jahr: ?int}> */
    private array $angaben = [];

    public function __construct(
        private readonly Database $database,
        private readonly ?TmdbClient $tmdb,
        private readonly string $ablage,
    ) {
        $this->parser = new ReleaseParser();
    }

    /**
     * Was ohne TMDB feststeht: der Bestand und der Zwischenspeicher.
     *
     * @param array<string, array{art:string, titel:string, jahr:?int, tmdb_id:?int, imdb_id:?string,
     *     tvdb_id:?int, item_id:?int}> $werke Schluessel → Werk, wie Werke::aus sie liefert
     * @return array<string, string|false> nur Werke mit Antwort: der Bildpfad, oder false fuer «keins»
     */
    public function bekannt(array $werke): array
    {
        $antwort = $this->ausDemBestand($werke);

        foreach ($werke as $schluessel => $werk) {
            if (isset($antwort[$schluessel])) {
                continue;
            }

            $gemerkt = $this->gemerkt($werk);

            if ($gemerkt !== null) {
                $antwort[$schluessel] = $gemerkt['pfad'];
                $this->angabe($schluessel, $gemerkt['titel'], $gemerkt['jahr']);
            }
        }

        return $antwort;
    }

    /**
     * Wie bekannt(), und was dann noch fehlt, fragt TMDB.
     *
     * Bricht TMDB ab, bleibt der Rest offen (null) und es wird nichts gemerkt:
     * ein Aussetzer ist keine Auskunft ueber das Werk.
     *
     * @param array<string, array{art:string, titel:string, jahr:?int, tmdb_id:?int, imdb_id:?string,
     *     tvdb_id:?int, item_id:?int}> $werke
     * @return array<string, string|false|null>
     */
    public function suchen(array $werke): array
    {
        $antwort = $this->bekannt($werke);

        foreach ($werke as $schluessel => $werk) {
            if (!array_key_exists($schluessel, $antwort)) {
                $antwort[$schluessel] = $this->tmdb === null || $this->gestoert ? null : $this->fragen($schluessel, $werk);
            }
        }

        return $antwort;
    }

    /**
     * Titel und Jahr der Werke aus dem letzten bekannt() oder suchen(), wie
     * der Bestand oder TMDB sie nennen. Nur Werke, fuer die einer davon
     * etwas weiss; fuer die anderen bleibt es beim Namen aus dem Release.
     *
     * @return array<string, array{titel: string, jahr: ?int}>
     */
    public function angaben(): array
    {
        return $this->angaben;
    }

    /** Ob ein Abruf bei TMDB gescheitert ist (dann pausiert die Seite TMDB). */
    public function gestoert(): bool
    {
        return $this->gestoert;
    }

    /** Ob TMDB gefragt wurde. */
    public function gefragt(): bool
    {
        return $this->gefragt;
    }

    /**
     * Steht das Werk im Bestand, ist sein Bild schon da: ueber die Nummer des
     * Eintrags, sonst ueber TMDB- oder IMDb-Nummer. Eine Abfrage fuer alle.
     *
     * Titel und Jahr nimmt das Werk auch dann aus dem Bestand, wenn der
     * Eintrag kein Poster hat; das Bild sucht dann der Zwischenspeicher oder
     * TMDB.
     *
     * @param array<string, array{art:string, tmdb_id:?int, imdb_id:?string, item_id:?int}> $werke
     * @return array<string, string>
     */
    private function ausDemBestand(array $werke): array
    {
        $ids  = array_values(array_unique(array_filter(array_column($werke, 'item_id'))));
        $tmdb = array_values(array_unique(array_filter(array_column($werke, 'tmdb_id'))));
        $imdb = array_values(array_unique(array_filter(array_column($werke, 'imdb_id'))));

        $teile  = [];
        $werte  = [];
        $fuer   = static function (string $feld, array $liste) use (&$teile, &$werte): void {
            if ($liste !== []) {
                $teile[] = $feld . ' IN (' . implode(', ', array_fill(0, count($liste), '?')) . ')';
                array_push($werte, ...$liste);
            }
        };

        $fuer('id', $ids);
        $fuer('tmdb_id', $tmdb);
        $fuer('imdb_id', $imdb);

        if ($teile === []) {
            return [];
        }

        $nachId = $nachTmdb = $nachImdb = [];

        foreach ($this->database->all(
            'SELECT id, media_type, tmdb_id, imdb_id, title, year, images FROM media_item WHERE ' . implode(' OR ', $teile),
            $werte
        ) as $zeile) {
            $eintrag = [
                'poster' => self::posterAus($zeile['images'] ?? null),
                'titel'  => trim((string) ($zeile['title'] ?? '')),
                'jahr'   => (int) ($zeile['year'] ?? 0) > 0 ? (int) $zeile['year'] : null,
            ];

            $nachId[(int) $zeile['id']] = $eintrag;

            if ((int) $zeile['tmdb_id'] > 0) {
                $nachTmdb[$zeile['media_type'] . ':' . (int) $zeile['tmdb_id']] = $eintrag;
            }

            if (is_string($zeile['imdb_id']) && $zeile['imdb_id'] !== '') {
                $nachImdb[$zeile['imdb_id']] = $eintrag;
            }
        }

        $antwort = [];

        foreach ($werke as $schluessel => $werk) {
            $treffer = [
                $werk['item_id'] !== null ? ($nachId[$werk['item_id']] ?? null) : null,
                $werk['tmdb_id'] !== null ? ($nachTmdb[$werk['art'] . ':' . $werk['tmdb_id']] ?? null) : null,
                $werk['imdb_id'] !== null ? ($nachImdb[$werk['imdb_id']] ?? null) : null,
            ];

            foreach ($treffer as $eintrag) {
                if ($eintrag === null) {
                    continue;
                }

                $this->angabe($schluessel, $eintrag['titel'], $eintrag['jahr']);

                if ($eintrag['poster'] !== null) {
                    $antwort[$schluessel] = $eintrag['poster'];
                    break;
                }
            }
        }

        return $antwort;
    }

    /**
     * Was der Zwischenspeicher zum Werk weiss.
     *
     * Ein Bild unter irgendeiner Kennung zaehlt. «Keins» nur unter der
     * genauesten: wurde das Werk einmal nur ueber den Titel gesucht und nicht
     * gefunden, nennt ein Indexer heute vielleicht die Nummer, und dann soll
     * gefragt werden.
     *
     * @param array{art:string, titel:string, jahr:?int, tmdb_id:?int, imdb_id:?string, tvdb_id:?int} $werk
     * @return array{pfad: string|false, titel: ?string, jahr: ?int}|null
     */
    private function gemerkt(array $werk): ?array
    {
        $keins = null;

        foreach ($this->kennungen($werk) as $i => $kennung) {
            $eintrag = $this->lesen($kennung);

            if ($eintrag === null) {
                continue;
            }

            if ($eintrag['pfad'] !== false) {
                return $eintrag;
            }

            if ($i === 0) {
                $keins = $eintrag;
            }
        }

        return $keins;
    }

    /**
     * @param array{art:string, titel:string, jahr:?int, tmdb_id:?int, imdb_id:?string, tvdb_id:?int} $werk
     */
    private function fragen(string $schluessel, array $werk): string|false|null
    {
        $typ           = $werk['art'] === 'series' ? MediaType::Series : MediaType::Movie;
        $this->gefragt = true;

        try {
            $fund = $this->ueberKennung($werk, $typ) ?? $this->ueberTitel($werk, $typ);
        } catch (\Throwable) {
            $this->gestoert = true;

            return null;
        }

        $this->merken($werk, $fund);

        if ($fund === null) {
            return false;
        }

        $this->angabe($schluessel, $fund['titel'], $fund['jahr']);

        return $fund['poster'] ?? false;
    }

    /**
     * @param array{art:string, tmdb_id:?int, imdb_id:?string, tvdb_id:?int} $werk
     * @return array{tmdb_id:?int, poster:?string, titel:?string, jahr:?int}|null
     */
    private function ueberKennung(array $werk, MediaType $typ): ?array
    {
        assert($this->tmdb !== null);

        if ($werk['tmdb_id'] !== null) {
            try {
                return $this->tmdb->kurzangaben($typ, $werk['tmdb_id']);
            } catch (EintragUnbekannt) {
                // Eine falsche Nummer vom Indexer: weiter mit der naechsten Kennung.
            }
        }

        $kennungen = ['imdb' => $werk['imdb_id'], 'tvdb' => $typ === MediaType::Series ? $werk['tvdb_id'] : null];

        foreach ($kennungen as $art => $wert) {
            if ($wert === null) {
                continue;
            }

            try {
                $fund = $this->tmdb->posterZuKennung($art, (string) $wert, $typ);
            } catch (EintragUnbekannt) {
                $fund = null;
            }

            if ($fund !== null) {
                return $fund;
            }
        }

        return null;
    }

    /**
     * Ueber Titel und Jahr, nur bei einem eindeutigen Treffer.
     *
     * Eindeutig heisst: genau ein Ergebnis mit demselben Titel (deutsch oder
     * original) und demselben Jahr. Liegt das Jahr daneben, weil der Film in
     * einem Land ein Jahr spaeter anlief, genuegt genau eines mit einem Jahr
     * Abstand.
     *
     * @param array{titel:string, jahr:?int} $werk
     * @return array{tmdb_id:?int, poster:?string, titel:?string, jahr:?int}|null
     */
    private function ueberTitel(array $werk, MediaType $typ): ?array
    {
        assert($this->tmdb !== null);

        if ($werk['titel'] === '') {
            return null;
        }

        $gesucht = $this->parser->normaliseForMatching($werk['titel']);
        $gleich  = array_values(array_filter(
            $this->tmdb->search($werk['titel'], $werk['jahr'], $typ),
            fn (SearchHit $h): bool => $this->parser->normaliseForMatching($h->title) === $gesucht
                || ($h->originalTitle !== null && $this->parser->normaliseForMatching($h->originalTitle) === $gesucht)
        ));

        if ($werk['jahr'] !== null) {
            $genau = array_values(array_filter($gleich, static fn (SearchHit $h): bool => $h->year === $werk['jahr']));
            $nahe  = array_values(array_filter($gleich, static fn (SearchHit $h): bool
                => $h->year !== null && abs($h->year - $werk['jahr']) === 1));
            $gleich = $genau !== [] ? $genau : $nahe;
        }

        if (count($gleich) !== 1) {
            return null;
        }

        return [
            'tmdb_id' => $gleich[0]->tmdbId,
            'poster'  => $gleich[0]->posterPath,
            'titel'   => trim($gleich[0]->title) !== '' ? trim($gleich[0]->title) : null,
            'jahr'    => $gleich[0]->year,
        ];
    }

    /**
     * @param array{art:string, titel:string, jahr:?int, tmdb_id:?int, imdb_id:?string, tvdb_id:?int} $werk
     * @param array{tmdb_id:?int, poster:?string, titel:?string, jahr:?int}|null $fund
     */
    private function merken(array $werk, ?array $fund): void
    {
        $kennungen = $this->kennungen($werk);
        $tmdbId    = $fund['tmdb_id'] ?? null;

        if ($tmdbId !== null) {
            $kennungen[] = 'tmdb:' . $werk['art'] . ':' . $tmdbId;
        }

        // «titel» steht immer drin, auch leer: daran erkennt lesen() einen
        // Eintrag von 0.8.16, der den Titel noch nicht kannte.
        $inhalt = (string) json_encode([
            'pfad'    => $fund['poster'] ?? null,
            'tmdb_id' => $tmdbId,
            'titel'   => $fund['titel'] ?? null,
            'jahr'    => $fund['jahr'] ?? null,
        ]);

        foreach (array_unique($kennungen) as $kennung) {
            @file_put_contents($this->datei($kennung), $inhalt, LOCK_EX);
        }
    }

    /** Merkt Titel und Jahr zu einem Werk; was zuerst kam, gilt (der Bestand fragt zuerst). */
    private function angabe(string $schluessel, ?string $titel, ?int $jahr): void
    {
        if ($titel !== null && $titel !== '' && !isset($this->angaben[$schluessel])) {
            $this->angaben[$schluessel] = ['titel' => $titel, 'jahr' => $jahr];
        }
    }

    /**
     * Die Kennungen eines Werks, die genaueste zuerst.
     *
     * @param array{art:string, titel:string, jahr:?int, tmdb_id:?int, imdb_id:?string, tvdb_id:?int} $werk
     * @return list<string>
     */
    private function kennungen(array $werk): array
    {
        $liste = [];

        if ($werk['tmdb_id'] !== null) {
            $liste[] = 'tmdb:' . $werk['art'] . ':' . $werk['tmdb_id'];
        }

        if ($werk['imdb_id'] !== null) {
            $liste[] = 'imdb:' . $werk['imdb_id'];
        }

        if ($werk['tvdb_id'] !== null && $werk['art'] === 'series') {
            $liste[] = 'tvdb:' . $werk['tvdb_id'];
        }

        if ($werk['titel'] !== '') {
            $liste[] = 'titel:' . $werk['art'] . ':' . $this->parser->normaliseForMatching($werk['titel'])
                . ':' . ($werk['jahr'] ?? '');
        }

        return $liste;
    }

    /**
     * Ein Eintrag des Zwischenspeichers: das Bild oder false fuer «keins», mit
     * Titel und Jahr, wenn TMDB sie genannt hat. null heisst: nicht gemerkt
     * oder abgelaufen.
     *
     * Ein Bild aus 0.8.16 kennt den Titel noch nicht (der Schluessel «titel»
     * fehlt ganz). Es gilt als nicht gemerkt und wird einmal neu geholt, sonst
     * stuende sechzig Tage lang der Name aus dem Release ueber dem Poster.
     *
     * @return array{pfad: string|false, titel: ?string, jahr: ?int}|null
     */
    private function lesen(string $kennung): ?array
    {
        $datei = $this->datei($kennung);

        if (!is_file($datei)) {
            return null;
        }

        $daten = json_decode((string) @file_get_contents($datei), true);

        if (!is_array($daten)) {
            return null;
        }

        // Das Alter frisch von der Platte: PHP merkt sich Dateiangaben je
        // Pfad, und unter PHP 8.3 blieb ein inzwischen geaendertes Datum
        // innerhalb desselben Laufs unbemerkt.
        clearstatcache(true, $datei);

        $alter = time() - (int) @filemtime($datei);
        $pfad  = $daten['pfad'] ?? null;
        $titel = is_string($daten['titel'] ?? null) && trim($daten['titel']) !== '' ? trim($daten['titel']) : null;
        $jahr  = is_int($daten['jahr'] ?? null) && $daten['jahr'] > 0 ? $daten['jahr'] : null;

        if (is_string($pfad) && $pfad !== '') {
            return $alter < self::TAGE_BILD * 86400 && array_key_exists('titel', $daten)
                ? ['pfad' => $pfad, 'titel' => $titel, 'jahr' => $jahr]
                : null;
        }

        return $alter < self::TAGE_KEINS * 86400 ? ['pfad' => false, 'titel' => $titel, 'jahr' => $jahr] : null;
    }

    private function datei(string $kennung): string
    {
        return rtrim($this->ablage, '/\\') . '/poster-' . sha1($kennung) . '.json';
    }

    private static function posterAus(mixed $bilder): ?string
    {
        $daten  = is_string($bilder) ? json_decode($bilder, true) : null;
        $poster = is_array($daten) ? ($daten['poster'] ?? null) : null;

        return is_string($poster) && $poster !== '' ? $poster : null;
    }
}
