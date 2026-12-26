<?php

declare(strict_types=1);

namespace App\Library;

use App\Core\Database;
use App\Domain\Kennung;
use App\Domain\MediaType;
use App\Parser\ParsedRelease;
use App\Parser\ReleaseParser;

/**
 * Ordnet ein Release aus dem Indexer einem Eintrag der Bibliothek zu.
 *
 * Der Weg ist derselbe wie beim Ordner-Scan, nur andersherum: dort kam der
 * Titel aus dem Ordner und musste zu TMDB passen, hier kommt er aus dem
 * Release-Namen und muss zu einem vorhandenen Eintrag passen. Deshalb zaehlen
 * auch die Alternativtitel: der Ordner heisst vielleicht "Die Hafenwache",
 * das Release aber "The.Harborview.Promise.1994.1080p".
 */
final class ReleaseMatcher
{
    /** Die Nummer eines Teils, wie sie sonst noch geschrieben wird: «II» und «zwei» sind «2». */
    private const ZAHLEN = [
        'one' => '1', 'two' => '2', 'three' => '3', 'four' => '4',
        'eins' => '1', 'zwei' => '2', 'drei' => '3', 'vier' => '4',
        'ii' => '2', 'iii' => '3', 'iv' => '4', 'vi' => '6', 'vii' => '7', 'viii' => '8', 'ix' => '9',
    ];

    public function __construct(
        private readonly Database $database,
        private readonly ReleaseParser $parser = new ReleaseParser(),
    ) {
    }

    /**
     * @param int|null    $preferItemId bei einer gezielten Suche der Eintrag, um den es geht
     * @param int|null    $tmdbId       was der Indexer zum Release nennt, siehe gleicherFilm()
     * @param string|null $imdbId
     * @return array{item: array<string, mixed>, units: list<array<string, mixed>>, parsed: ParsedRelease}|null
     */
    public function match(
        string $releaseTitle,
        ?int $preferItemId = null,
        ?int $tmdbId = null,
        ?string $imdbId = null,
    ): ?array {
        $tmdbId = Kennung::nummer($tmdbId);
        $imdbId = Kennung::imdb($imdbId);
        $parsed = $this->parser->parse($releaseTitle);

        if ($parsed === null) {
            return null;
        }

        $item = $preferItemId !== null
            ? $this->database->one('SELECT * FROM media_item WHERE id = ?', [$preferItemId])
            : $this->findItem($parsed) ?? $this->nachKennung($parsed, $tmdbId, $imdbId);

        if ($item === null) {
            return null;
        }

        if ((string) $item['media_type'] !== $parsed->mediaType->value) {
            return null;
        }

        // Bei einer gezielten Suche steht der Eintrag zwar fest, der Titel im
        // Release muss trotzdem passen. Ohne diese Prüfung würde eine Suche
        // nach "Serie A S01E05" ein zufällig gefundenes "Serie B S01E05"
        // annehmen, weil die Folgennummer stimmt. Indexer liefern bei einer
        // Suche nach ID durchaus Fremdtreffer mit.
        if ($preferItemId !== null
            && !$this->titleBelongsTo((int) $item['id'], $parsed->cleanTitle)
            && !$this->gleicherFilm($item, $parsed, $tmdbId, $imdbId)
        ) {
            return null;
        }

        $units = $parsed->mediaType === MediaType::Movie
            ? $this->movieUnits((int) $item['id'])
            : $this->episodeUnits((int) $item['id'], $parsed);

        if ($units === []) {
            return null;
        }

        return ['item' => $item, 'units' => $units, 'parsed' => $parsed];
    }

    /**
     * Gehoert der Titel aus dem Release zu diesem Eintrag? Alternativtitel
     * zaehlen mit, damit Releases unter dem Originaltitel erkannt werden.
     */
    private function titleBelongsTo(int $itemId, string $cleanTitle): bool
    {
        $hit = $this->database->scalar(
            'SELECT 1 FROM media_item WHERE id = ? AND clean_title = ?
              UNION
             SELECT 1 FROM media_alias WHERE item_id = ? AND clean_title = ?
              LIMIT 1',
            [$itemId, $cleanTitle, $itemId, $cleanTitle]
        );

        return $hit !== null;
    }

    /**
     * Derselbe Film unter leicht anderem Namen?
     *
     * TMDB nennt den Film «Stormy Night - Eine eisige Überraschung», die
     * Releases heissen «Stormy.Night.2-Eine.eisige.Ueberraschung.2026…», und
     * bis 0.8.47 verwarf die Suche sie alle: ueber den Namen gehoerten sie zu
     * keinem Eintrag. Unter Entdecken war der Film laengst erkannt, an der
     * Nummer, die der Indexer nennt.
     *
     * Die Nummer allein genuegt hier nicht. Indexer ordnen auch falsch zu, und
     * diese Suche laedt herunter, ohne dass jemand hinsieht. Deshalb muss
     * zusammenkommen:
     *
     *   - dieselbe TMDB- oder IMDb-Nummer,
     *   - dasselbe Jahr,
     *   - derselbe Anfang und nur Woerter, die in den Titeln des Films
     *     vorkommen. Eine Nummer («2») darf dazukommen, solange der Film
     *     selbst keine traegt: Teil 2 ist sonst nicht Teil 1.
     *
     * Nur bei Filmen: im Namen einer Folge steht selten ein Jahr.
     *
     * @param array<string, mixed> $item
     */
    private function gleicherFilm(array $item, ParsedRelease $parsed, ?int $tmdbId, ?string $imdbId): bool
    {
        if ($parsed->mediaType !== MediaType::Movie
            || $parsed->year === null || $parsed->year !== (int) ($item['year'] ?? 0)
            || !(($tmdbId !== null && $tmdbId === Kennung::nummer($item['tmdb_id'] ?? null))
                || ($imdbId !== null && $imdbId === Kennung::imdb($item['imdb_id'] ?? null)))
        ) {
            return false;
        }

        $titel = array_column($this->database->all(
            'SELECT title FROM media_alias WHERE item_id = ?',
            [(int) $item['id']]
        ), 'title');

        $woerter = fn (string $name): array => array_map(
            static fn (string $wort): string => self::ZAHLEN[$wort] ?? $wort,
            $this->parser->woerter($name)
        );

        $bekannt = [];
        $anfang  = [];

        foreach ([$item['title'], ...$titel] as $name) {
            $teile    = $woerter((string) $name);
            $bekannt  = [...$bekannt, ...$teile];
            $anfang[] = $teile[0] ?? '';
        }

        $gelesen = $woerter($parsed->title);
        $fremd   = array_diff($gelesen, $bekannt);
        $nummer  = '/^\d{1,2}$/';

        if (preg_grep($nummer, $bekannt) === []) {
            $fremd = preg_grep($nummer, $fremd, PREG_GREP_INVERT);
        }

        return $gelesen !== [] && $fremd === [] && in_array($gelesen[0], $anfang, true);
    }

    /**
     * Der Eintrag zur Nummer des Indexers, wenn der Name zu keinem fuehrt.
     *
     * Fuer den RSS-Abruf: dort steht nicht fest, um welchen Eintrag es geht.
     *
     * @return array<string, mixed>|null
     */
    private function nachKennung(ParsedRelease $parsed, ?int $tmdbId, ?string $imdbId): ?array
    {
        // Dieselben Bedingungen wie in gleicherFilm(), hier vorweg: ein Abruf
        // bringt Hunderte Releases, und die meisten sind Folgen.
        if ($parsed->mediaType !== MediaType::Movie || $parsed->year === null
            || ($tmdbId === null && $imdbId === null)
        ) {
            return null;
        }

        foreach ($this->database->all(
            'SELECT * FROM media_item WHERE media_type = ? AND (tmdb_id = ? OR imdb_id = ?)',
            [$parsed->mediaType->value, $tmdbId, $imdbId]
        ) as $item) {
            if ($this->gleicherFilm($item, $parsed, $tmdbId, $imdbId)) {
                return $item;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function findItem(ParsedRelease $parsed): ?array
    {
        // Dieselbe Abfrage wie beim Einlesen eines Ordners; die Regel danach
        // ist hier strenger, und das mit Absicht (siehe unten).
        $candidates = $this->database->all(
            MediaRepository::KANDIDATEN,
            [
                $parsed->mediaType->value, $parsed->cleanTitle,
                $parsed->mediaType->value, $parsed->cleanTitle,
            ]
        );

        if ($candidates === []) {
            return null;
        }

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        // Mehrere gleichnamige Eintraege gibt es vor allem bei Neuverfilmungen
        // und Neuauflagen. Dann entscheidet das Jahr, und ohne Jahr im Release
        // wird bewusst nichts zugeordnet.
        if ($parsed->year === null) {
            return null;
        }

        foreach ($candidates as $candidate) {
            if ((int) $candidate['year'] === $parsed->year) {
                return $candidate;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function movieUnits(int $itemId): array
    {
        return $this->database->all(
            'SELECT * FROM media_unit WHERE item_id = ? AND group_id IS NULL LIMIT 1',
            [$itemId]
        );
    }

    /** @return list<array<string, mixed>> */
    private function episodeUnits(int $itemId, ParsedRelease $parsed): array
    {
        if ($parsed->airDate !== null) {
            return $this->database->all(
                'SELECT * FROM media_unit WHERE item_id = ? AND air_date = ?',
                [$itemId, $parsed->airDate]
            );
        }

        // Durchnummeriert («Folge 105»): keine Metadatenquelle liefert diese
        // Nummer, absolute_number blieb immer leer und die Abfrage danach
        // ohne Treffer.
        if ($parsed->absoluteNumber !== null && $parsed->episodeNumbers === []) {
            return [];
        }

        if ($parsed->seasonNumber === null) {
            return [];
        }

        // Staffelpaket: alle Folgen der Staffel auf einmal.
        if ($parsed->fullSeason) {
            return $this->database->all(
                'SELECT u.* FROM media_unit u
                   JOIN media_group g ON g.id = u.group_id
                  WHERE u.item_id = ? AND g.number = ?
               ORDER BY u.number ASC',
                [$itemId, $parsed->seasonNumber]
            );
        }

        if ($parsed->episodeNumbers === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($parsed->episodeNumbers), '?'));

        return $this->database->all(
            "SELECT u.* FROM media_unit u
               JOIN media_group g ON g.id = u.group_id
              WHERE u.item_id = ? AND g.number = ? AND u.number IN ($placeholders)
           ORDER BY u.number ASC",
            [$itemId, $parsed->seasonNumber, ...$parsed->episodeNumbers]
        );
    }
}
