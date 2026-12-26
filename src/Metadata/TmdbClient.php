<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Core\HttpClientInterface;
use App\Domain\MediaType;

/**
 * Metadaten von The Movie Database.
 *
 * Foyer nimmt für Filme und Serien dieselbe Quelle. Der Grund ist praktisch:
 * ein Schlüssel statt zwei, ein Datenmodell statt zwei, und TMDB liefert die
 * TheTVDB-Nummer gleich mit. Die wird gebraucht, weil Newznab-Indexer bei
 * Serien nach tvdbid suchen, nicht nach tmdbid.
 */
final class TmdbClient implements MetadataProvider
{
    private const BASE  = 'https://api.themoviedb.org/3';
    private const IMAGE = 'https://image.tmdb.org/t/p';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $apiKey,
        private readonly string $language = 'de-DE',
    ) {
    }

    public static function schluessel(): string
    {
        return 'tmdb';
    }

    public function test(): string
    {
        return $this->testKey();
    }

    public function bildUrl(?string $pfad, string $groesse = 'w500'): ?string
    {
        return self::imageUrl($pfad, $groesse);
    }

    public function search(string $query, ?int $year = null, ?MediaType $type = null, bool $auchKatalog = false): array
    {
        $hits = [];

        if ($type !== MediaType::Series) {
            $params = ['query' => $query, 'include_adult' => 'false'];

            if ($year !== null) {
                $params['year'] = $year;
            }

            foreach ($this->request('/search/movie', $params)['results'] ?? [] as $row) {
                $hits[] = $this->trefferAus($row, MediaType::Movie);
            }
        }

        if ($type !== MediaType::Movie) {
            $params = ['query' => $query, 'include_adult' => 'false'];

            if ($year !== null) {
                $params['first_air_date_year'] = $year;
            }

            foreach ($this->request('/search/tv', $params)['results'] ?? [] as $row) {
                $hits[] = $this->trefferAus($row, MediaType::Series);
            }
        }

        usort($hits, static fn (SearchHit $a, SearchHit $b): int => $b->popularity <=> $a->popularity);

        return $hits;
    }

    /**
     * Die TMDB-Nummer zu einer fremden Kennung, oder null.
     *
     * Indexer nennen zu einem Release oft die IMDb- oder TVDB-Kennung. Damit
     * steht der Titel fest, ohne ihn ueber den Namen raten zu muessen: aus
     * einem Releasenamen wird «Selbst ist der Koch - The Recipe» oder
     * «Ploetzlich Professor», und beides findet TMDB nicht als Titel.
     *
     * $art ist «imdb» oder «tvdb»; alles andere ergibt null.
     */
    public function nummerZu(string $art, string $wert, MediaType $typ): ?int
    {
        return $this->posterZuKennung($art, $wert, $typ)['tmdb_id'] ?? null;
    }

    /**
     * TMDB-Nummer, Poster, Titel und Jahr zu einer IMDb- oder TVDB-Kennung,
     * in einem Abruf.
     *
     * Die Antwort von /find traegt das alles ohnehin; fuer Entdecken spart
     * das den zweiten Abruf.
     *
     * @return array{tmdb_id:int, poster:?string, titel:?string, jahr:?int}|null
     */
    public function posterZuKennung(string $art, string $wert, MediaType $typ): ?array
    {
        $quelle = match ($art) {
            'imdb'  => 'imdb_id',
            'tvdb'  => 'tvdb_id',
            default => null,
        };

        if ($quelle === null || $wert === '') {
            return null;
        }

        $antwort = $this->request('/find/' . rawurlencode($wert), ['external_source' => $quelle]);
        $liste   = $typ === MediaType::Series ? ($antwort['tv_results'] ?? []) : ($antwort['movie_results'] ?? []);
        $erster  = is_array($liste) ? ($liste[0] ?? null) : null;
        $nummer  = is_array($erster) ? (int) ($erster['id'] ?? 0) : 0;

        if ($nummer <= 0) {
            return null;
        }

        return ['tmdb_id' => $nummer] + $this->kurzAus($erster);
    }

    /**
     * Poster, Titel und Jahr eines Films oder einer Serie.
     *
     * movie() und series() holen Besetzung, Freigaben und Nebentitel mit;
     * Entdecken braucht zu jedem Werk nur das Bild und, seit 0.8.17, den
     * Titel und das Jahr fuer den Kopf seines Blocks.
     *
     * @return array{tmdb_id:int, poster:?string, titel:?string, jahr:?int}
     */
    public function kurzangaben(MediaType $typ, int $id): array
    {
        $daten = $this->request(($typ === MediaType::Series ? '/tv/' : '/movie/') . $id, []);

        return ['tmdb_id' => $id] + $this->kurzAus($daten);
    }

    /**
     * Poster, Titel und Jahr aus einem Eintrag von TMDB, ob Film oder Serie:
     * Filme nennen «title» und «release_date», Serien «name» und
     * «first_air_date».
     *
     * @param array<mixed> $eintrag
     * @return array{poster:?string, titel:?string, jahr:?int}
     */
    private function kurzAus(array $eintrag): array
    {
        $titel = $eintrag['title'] ?? $eintrag['name'] ?? null;
        $datum = $eintrag['release_date'] ?? $eintrag['first_air_date'] ?? null;

        return [
            'poster' => $this->emptyToNull(is_string($eintrag['poster_path'] ?? null) ? $eintrag['poster_path'] : null),
            'titel'  => is_string($titel) && trim($titel) !== '' ? trim($titel) : null,
            'jahr'   => $this->yearFrom(is_string($datum) ? $datum : null),
        ];
    }

    public function movie(string $id): ItemMetadata
    {
        $data = $this->request("/movie/$id", [
            'append_to_response' => 'external_ids,release_dates,alternative_titles,credits',
        ]);

        $year = $this->yearFrom($data['release_date'] ?? null);

        return new ItemMetadata(
            mediaType:         MediaType::Movie,
            providerId:        (string) $data['id'],
            quelle:            self::schluessel(),
            tmdbId:            (int) $data['id'],
            title:             (string) ($data['title'] ?? $data['original_title'] ?? ''),
            year:              $year,
            overview:          $this->emptyToNull($data['overview'] ?? null),
            status:            $this->mapMovieStatus((string) ($data['status'] ?? '')),
            runtime:           (int) ($data['runtime'] ?? 0),
            genres:            $this->genreNames($data['genres'] ?? []),
            images:            $this->images($data),
            ratings:           $this->ratings($data),
            people:            $this->people($data['credits'] ?? []),
            alternativeTitles: $this->alternativeTitles($data['alternative_titles']['titles'] ?? []),
            imdbId:            $this->emptyToNull($data['imdb_id'] ?? null),
            certification:     $this->certification($data['release_dates']['results'] ?? []),
            originalLanguage:  $this->emptyToNull($data['original_language'] ?? null),
            releaseDate:       $this->emptyToNull($data['release_date'] ?? null),
            reihe:             $this->reiheAus($data['belongs_to_collection'] ?? null),
        );
    }

    /**
     * @param mixed $roh
     * @return array{id:int, name:string}|null
     */
    private function reiheAus(mixed $roh): ?array
    {
        if (!is_array($roh) || (int) ($roh['id'] ?? 0) <= 0) {
            return null;
        }

        return ['id' => (int) $roh['id'], 'name' => (string) ($roh['name'] ?? '')];
    }

    /**
     * Die Teile einer Reihe, nach Erscheinungsjahr.
     *
     * Ohne Jahr ans Ende: das sind angekuendigte Teile ohne Termin, und die
     * gehoeren hinter das, was es schon gibt.
     *
     * @return list<array{tmdb_id:int, title:string, year:int|null,
     *                    overview:string|null, poster:string|null, datum:string|null}>
     */
    public function reihe(int $id): array
    {
        $daten = $this->request("/collection/$id", []);
        $teile = [];

        foreach ($daten['parts'] ?? [] as $teil) {
            $teile[] = [
                'tmdb_id'  => (int) ($teil['id'] ?? 0),
                'title'    => (string) ($teil['title'] ?? $teil['original_title'] ?? ''),
                'year'     => $this->yearFrom($teil['release_date'] ?? null),
                'overview' => $this->emptyToNull($teil['overview'] ?? null),
                'poster'   => $this->emptyToNull($teil['poster_path'] ?? null),
                'datum'    => $this->emptyToNull($teil['release_date'] ?? null),
            ];
        }

        usort($teile, static fn (array $a, array $b): int
            => ($a['year'] ?? 9999) <=> ($b['year'] ?? 9999));

        return $teile;
    }

    /** TV-Genres, die keine Rolle sind: Nachrichten, Reality, Talkshows. */
    private const KEINE_ROLLE = [10763, 10764, 10767];

    /**
     * Stand dessen, was person() liefert. Die Darstellerseite legt es eine
     * Woche ab (var/cache/person-<id>.json); eine Ablage mit anderem Stand
     * gilt nicht mehr. 2 = mit «klein», ohne Rollen unter eigenem Namen (0.8.15).
     */
    public const PERSON_STAND = 2;

    /** Bis zu so vielen Folgen ist eine Serienrolle ein Gastauftritt. */
    private const GAST_FOLGEN = 2;

    /**
     * Eine Person samt ihrer Filme und Serien vor der Kamera.
     *
     * Eine Abfrage: TMDB haengt die gesammelten Rollen an die Person an
     * (combined_credits). Nur wenn es keine deutsche Beschreibung gibt, folgt
     * eine zweite fuer die englische; sonst stuende bei vielen gar nichts.
     *
     * Was keine Rolle ist, faellt heraus: Auftritte als sie selbst, Talkshows,
     * Nachrichten und Reality-Formate. In der Filmografie bekannter Schauspieler
     * stuenden sonst zwischen den Filmen zwei Dutzend Abende in derselben
     * Talkshow. Mehrere Rollen in derselben Serie werden eine Zeile, mit beiden
     * Namen und zusammengezaehlten Folgen.
     *
     * Kleine Auftritte bleiben, tragen aber «klein»: im Film ungenannt, als
     * Cameo oder nur mit Archivmaterial, in einer Serie hoechstens zwei
     * Folgen. Wer in einem Film einen Augenblick lang ungenannt auftaucht
     * (Platz 18 der Besetzung, «uncredited») oder in einer einzigen Folge eine
     * Nebenfigur spricht: neben den Hauptrollen sieht das aus wie ein Fehler.
     *
     * @return array{id:int, name:string, geschlecht:int, geboren:?string, gestorben:?string,
     *     ort:?string, bereich:?string, biografie:?string, biografie_sprache:?string, bild:?string,
     *     titel:list<array{art:string, tmdb_id:int, title:string, year:?int, datum:?string,
     *     rolle:?string, folgen:?int, poster:?string, beliebtheit:float, klein:bool}>, stand:int}
     */
    public function person(int $id): array
    {
        $daten = $this->request("/person/$id", ['append_to_response' => 'combined_credits']);

        $biografie = $this->emptyToNull($daten['biography'] ?? null);
        $sprache   = $biografie === null ? null : substr($this->language, 0, 2);

        if ($biografie === null && !str_starts_with($this->language, 'en')) {
            try {
                $biografie = $this->emptyToNull($this->request("/person/$id", ['language' => 'en-US'])['biography'] ?? null);
                $sprache   = $biografie === null ? null : 'en';
            } catch (\Throwable) {
                // Ohne Beschreibung ist die Seite immer noch vollstaendig.
            }
        }

        $selbst = (string) ($daten['name'] ?? '');
        $titel  = [];

        foreach ($daten['combined_credits']['cast'] ?? [] as $rolle) {
            if (!is_array($rolle) || !empty($rolle['adult'])) {
                continue;
            }

            $art = match ($rolle['media_type'] ?? '') {
                'movie' => 'movie',
                'tv'    => 'series',
                default => null,
            };
            $nummer = (int) ($rolle['id'] ?? 0);
            $name   = trim((string) ($rolle['title'] ?? $rolle['name'] ?? ''));
            $roh    = (string) ($rolle['character'] ?? '');
            $figur  = self::figur($roh);

            if ($art === null || $nummer <= 0 || $name === '' || $figur === false) {
                continue;
            }

            if ($art === 'series' && array_intersect(array_map('intval', $rolle['genre_ids'] ?? []), self::KEINE_ROLLE) !== []) {
                continue;
            }

            // Auch das ist ein Auftritt als man selbst, nur ohne «Self»:
            // die Figur heisst wie die Person selbst.
            if ($figur !== null && self::unterEigenemNamen($figur, $selbst)) {
                continue;
            }

            // Klein im Film: ungenannt, Cameo, nur Archivmaterial. Wer
            // trotzdem auf den ersten drei Plaetzen steht, spielt eine
            // Hauptrolle; so fuehrt TMDB etwa die Sprecher von Puppen.
            $nebenbei = preg_match('/\b(uncredited|cameo|archive footage)\b/i', $roh) === 1
                && ($art === 'series' || (int) ($rolle['order'] ?? 99) > 2);

            $schluessel = $art . ':' . $nummer;
            $datum      = $this->emptyToNull($rolle['release_date'] ?? $rolle['first_air_date'] ?? null);

            if (isset($titel[$schluessel])) {
                $bisher = $titel[$schluessel];

                if ($figur !== null && !in_array($figur, explode(' / ', (string) $bisher['rolle']), true)) {
                    $titel[$schluessel]['rolle'] = $bisher['rolle'] === null ? $figur : $bisher['rolle'] . ' / ' . $figur;
                }

                if (isset($rolle['episode_count'])) {
                    $titel[$schluessel]['folgen'] = (int) $bisher['folgen'] + (int) $rolle['episode_count'];
                }

                // Klein bleibt es nur, wenn jede Rolle darin klein ist.
                $titel[$schluessel]['nebenbei'] = $bisher['nebenbei'] && $nebenbei;

                continue;
            }

            $titel[$schluessel] = [
                'art'         => $art,
                'tmdb_id'     => $nummer,
                'title'       => $name,
                'year'        => $this->yearFrom($datum),
                'datum'       => $datum,
                'rolle'       => $figur,
                'folgen'      => $art === 'series' && isset($rolle['episode_count']) ? (int) $rolle['episode_count'] : null,
                'poster'      => $this->emptyToNull($rolle['poster_path'] ?? null),
                'beliebtheit' => (float) ($rolle['popularity'] ?? 0),
                'nebenbei'    => $nebenbei,
            ];
        }

        // Ob eine Serie ein Gastauftritt ist, steht erst fest, wenn die Folgen
        // aller Rollen darin zusammengezaehlt sind.
        $titel = array_map(static function (array $t): array {
            $gast       = $t['art'] === 'series' && (int) $t['folgen'] > 0 && (int) $t['folgen'] <= self::GAST_FOLGEN;
            $t['klein'] = $t['nebenbei'] || $gast;
            unset($t['nebenbei']);

            return $t;
        }, array_values($titel));

        // Neueste zuerst; was noch keinen Termin hat, ist angekuendigt und
        // steht davor.
        usort($titel, static fn (array $a, array $b): int
            => [$b['datum'] === null, $b['datum'] ?? ''] <=> [$a['datum'] === null, $a['datum'] ?? '']);

        return [
            'id'                => $id,
            'name'              => (string) ($daten['name'] ?? ''),
            'geschlecht'        => (int) ($daten['gender'] ?? 0),
            'geboren'           => $this->emptyToNull($daten['birthday'] ?? null),
            'gestorben'         => $this->emptyToNull($daten['deathday'] ?? null),
            'ort'               => $this->emptyToNull($daten['place_of_birth'] ?? null),
            'bereich'           => $this->emptyToNull($daten['known_for_department'] ?? null),
            'biografie'         => $biografie,
            'biografie_sprache' => $sprache,
            'bild'              => $this->emptyToNull($daten['profile_path'] ?? null),
            'titel'             => $titel,
            'stand'             => self::PERSON_STAND,
        ];
    }

    /**
     * Die Rolle, wie sie auf der Seite steht — oder false, wenn es keine ist.
     *
     * TMDB schreibt Rollen englisch nach: «(voice)», «(uncredited)», nicht
     * immer klein. Auftritte als man selbst heissen «Self», «Himself»,
     * «Self - Guest» und so fort.
     */
    public static function figur(string $roh): string|false|null
    {
        $roh = trim($roh);

        if ($roh === '') {
            return null;
        }

        if (preg_match('/^(self|himself|herself|themselves|themself)\b/i', $roh) === 1) {
            return false;
        }

        return trim((string) preg_replace(
            ['/\(voice\)/i', '/\(uncredited\)/i', '/\(archive footage\)/i'],
            ['(Stimme)', '(ungenannt)', '(Archivmaterial)'],
            $roh
        ));
    }

    /** Ob die Rolle, ohne Zusaetze in Klammern, der eigene Name ist. */
    private static function unterEigenemNamen(string $figur, string $person): bool
    {
        $ohneZusatz = trim((string) preg_replace('/\s*\([^)]*\)/u', '', $figur));

        return trim($person) !== '' && mb_strtolower($ohneZusatz) === mb_strtolower(trim($person));
    }

    /**
     * Personen dieses Namens.
     *
     * @return list<array{id:int, name:string, bereich:?string, bild:?string, beliebtheit:float}>
     */
    public function personSuchen(string $name): array
    {
        $treffer = [];

        foreach ($this->request('/search/person', ['query' => $name, 'include_adult' => 'false'])['results'] ?? [] as $zeile) {
            if (!is_array($zeile) || (int) ($zeile['id'] ?? 0) <= 0) {
                continue;
            }

            $treffer[] = [
                'id'          => (int) $zeile['id'],
                'name'        => (string) ($zeile['name'] ?? ''),
                'bereich'     => $this->emptyToNull($zeile['known_for_department'] ?? null),
                'bild'        => $this->emptyToNull($zeile['profile_path'] ?? null),
                'beliebtheit' => (float) ($zeile['popularity'] ?? 0),
            ];
        }

        return $treffer;
    }

    /**
     * Welche Person aus der Suche gemeint ist, oder null, wenn es offen bleibt.
     *
     * Gleicher Name geht vor, dabei wer vor der Kamera steht, und unter
     * mehreren der bekanntere. Gibt es keinen gleichen Namen, gilt ein Treffer
     * nur, wenn er der einzige ist: lieber keine Seite als die falsche.
     *
     * @param list<array{id:int, name:string, bereich:?string, beliebtheit:float}> $treffer
     */
    public static function besterTreffer(array $treffer, string $name): ?int
    {
        $glatt = static fn (string $s): string => (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim($s), 'UTF-8'));
        $gleich = array_values(array_filter($treffer, static fn (array $t): bool => $glatt($t['name']) === $glatt($name)));

        if ($gleich === []) {
            return count($treffer) === 1 ? $treffer[0]['id'] : null;
        }

        usort($gleich, static fn (array $a, array $b): int
            => [($b['bereich'] ?? '') === 'Acting', $b['beliebtheit']] <=> [($a['bereich'] ?? '') === 'Acting', $a['beliebtheit']]);

        return $gleich[0]['id'];
    }

    public function series(string $id): ItemMetadata
    {
        $data = $this->request("/tv/$id", [
            'append_to_response' => 'external_ids,content_ratings,alternative_titles,aggregate_credits',
        ]);

        return new ItemMetadata(
            mediaType:         MediaType::Series,
            providerId:        (string) $data['id'],
            quelle:            self::schluessel(),
            tmdbId:            (int) $data['id'],
            title:             (string) ($data['name'] ?? $data['original_name'] ?? ''),
            year:              $this->yearFrom($data['first_air_date'] ?? null),
            overview:          $this->emptyToNull($data['overview'] ?? null),
            status:            $this->mapSeriesStatus((string) ($data['status'] ?? '')),
            // TMDB liefert eine Liste möglicher Laufzeiten; der erste Wert ist
            // die übliche Folgenlänge und für Größenprüfungen gut genug.
            runtime:           (int) ($data['episode_run_time'][0] ?? 0),
            genres:            $this->genreNames($data['genres'] ?? []),
            images:            $this->images($data),
            ratings:           $this->ratings($data),
            people:            $this->people(
                ($data['aggregate_credits'] ?? $data['credits'] ?? [])
                + ['created_by' => $data['created_by'] ?? []]
            ),
            alternativeTitles: $this->alternativeTitles($data['alternative_titles']['results'] ?? []),
            imdbId:            $this->emptyToNull($data['external_ids']['imdb_id'] ?? null),
            tvdbId:            isset($data['external_ids']['tvdb_id'])
                                    ? (int) $data['external_ids']['tvdb_id']
                                    : null,
            certification:     $this->contentRating($data['content_ratings']['results'] ?? []),
            network:           $this->emptyToNull($data['networks'][0]['name'] ?? null),
            originalLanguage:  $this->emptyToNull($data['original_language'] ?? null),
            releaseDate:       $this->emptyToNull($data['first_air_date'] ?? null),
        );
    }

    /**
     * Alle Staffeln einer Serie mit ihren Folgen.
     *
     * TMDB liefert Staffel 0 für Specials mit, das passt zur eigenen Zählung.
     *
     * @return list<SeasonMetadata>
     */
    public function seasons(string $id): array
    {
        $overview = $this->request("/tv/$id", []);
        $seasons  = [];

        foreach ($overview['seasons'] ?? [] as $season) {
            $number = (int) ($season['season_number'] ?? 0);
            $detail = $this->request("/tv/$id/season/$number", []);

            $episodes = [];

            foreach ($detail['episodes'] ?? [] as $episode) {
                $episodes[] = new EpisodeMetadata(
                    number:   (int) ($episode['episode_number'] ?? 0),
                    title:    $this->emptyToNull($episode['name'] ?? null),
                    overview: $this->emptyToNull($episode['overview'] ?? null),
                    airDate:  $this->emptyToNull($episode['air_date'] ?? null),
                    runtime:  isset($episode['runtime']) ? (int) $episode['runtime'] : null,
                );
            }

            $seasons[] = new SeasonMetadata(
                number:     $number,
                title:      $this->emptyToNull($season['name'] ?? null),
                posterPath: $this->emptyToNull($season['poster_path'] ?? null),
                episodes:   $episodes,
            );
        }

        return $seasons;
    }

    /**
     * Filme, die in einem Zeitfenster erscheinen — Kino oder digital.
     *
     * Zwei Feinheiten, an denen man sich sonst die Zaehne ausbeisst. Erstens:
     * `region` wirkt nur zusammen mit `release_date.gte/lte`; mischt man es
     * mit `primary_release_date`, filtert TMDB nicht nach Region, sondern
     * liefert alles. Zweitens zaehlt die Reihenfolge der Typen — «3|2» gibt
     * das Datum des regulaeren Kinostarts, «2|3» das der eingeschraenkten
     * Vorfuehrung.
     *
     * Gefunden wird jeder Film mit einem Termin der Art im Fenster, auch eine
     * Wiederauffuehrung. Ob ein Termin neu ist, entscheidet erst
     * {@see Neuerscheinung} anhand von {@see termine()}.
     *
     * Sortiert wird nach Beliebtheit. Eine Bewertungsschwelle taugt hier
     * nicht: vor dem Start hat ein Film noch keine Stimmen.
     *
     * @return list<array<string, mixed>>
     */
    public function kommende(
        string $von,
        string $bis,
        string $typen,
        string $region = 'DE',
        int $seite = 1,
    ): array {
        $antwort = $this->request('/discover/movie', [
            'region'            => $region,
            'release_date.gte'  => $von,
            'release_date.lte'  => $bis,
            'with_release_type' => $typen,
            'sort_by'           => 'popularity.desc',
            'include_adult'     => 'false',
            'page'              => $seite,
        ]);

        return array_values(array_filter(
            $antwort['results'] ?? [],
            static fn (mixed $z): bool => is_array($z) && isset($z['id'], $z['release_date'])
                && $z['release_date'] !== ''
        ));
    }

    /**
     * Alle Erscheinungstermine eines Films, Land fuer Land, dazu seine
     * Erstveroeffentlichung (`release_date`). Gedeutet von {@see Neuerscheinung}.
     *
     * @return array<string, mixed>
     */
    public function termine(int $tmdbId): array
    {
        return $this->request('/movie/' . $tmdbId, ['append_to_response' => 'release_dates']);
    }

    /**
     * Was fuer den Kalender als Serie zaehlt: Spielserien und Miniserien.
     *
     * Talkshows, Nachrichten und Reality laufen taeglich und stuenden sonst bei
     * jeder Abfrage vorn. Seifenopern fuehrt TMDB als Spielserie; sie fallen
     * erst ueber ihr Genre heraus.
     */
    private const SERIENARTEN = '4|2';
    private const KEINE_SERIE = '10763,10764,10766,10767';

    /**
     * Serien, deren erste Folge in einem Zeitfenster laeuft — neue Serien.
     *
     * Vor dem Start hat eine Serie noch keine Stimmen; sortiert wird deshalb
     * nach Beliebtheit, wie bei den Filmen.
     *
     * @return list<array<string, mixed>>
     */
    public function neueSerien(string $von, string $bis, int $seite = 1): array
    {
        return $this->serienAus($this->request('/discover/tv', [
            'first_air_date.gte'            => $von,
            'first_air_date.lte'            => $bis,
            'with_type'                     => self::SERIENARTEN,
            'without_genres'                => self::KEINE_SERIE,
            'include_null_first_air_dates'  => 'false',
            'include_adult'                 => 'false',
            'sort_by'                       => 'popularity.desc',
            'page'                          => $seite,
        ]));
    }

    /**
     * Hoch bewertete Serien, von denen in einem Zeitfenster eine Folge laeuft.
     *
     * Ob darunter der Start einer Staffel ist, sagt erst {@see serienTermine()}:
     * `air_date` trifft jede Folge, auch die siebte einer laufenden Staffel.
     *
     * @return list<array<string, mixed>>
     */
    public function laufendeSerien(string $von, string $bis, float $bewertung, int $stimmen, int $seite = 1): array
    {
        return $this->serienAus($this->request('/discover/tv', [
            'air_date.gte'       => $von,
            'air_date.lte'       => $bis,
            'with_type'          => self::SERIENARTEN,
            'without_genres'     => self::KEINE_SERIE,
            'vote_average.gte'   => (string) $bewertung,
            'vote_count.gte'     => $stimmen,
            'include_adult'      => 'false',
            'sort_by'            => 'popularity.desc',
            'page'               => $seite,
        ]));
    }

    /**
     * Eine Serie mit ihren Staffeln und der naechsten Folge. Gedeutet von
     * {@see Serienstart}.
     *
     * @return array<string, mixed>
     */
    public function serienTermine(int $tmdbId): array
    {
        return $this->request('/tv/' . $tmdbId, []);
    }

    /**
     * Die Treffer, noch einmal ohne die ausgeschlossenen Genres.
     *
     * Ob TMDB `without_genres` mit Komma als «keins davon» oder als «nicht
     * alle zugleich» liest, sagt die Beschreibung nicht. Nachgesehen wird
     * deshalb hier, an den Genres, die jeder Treffer mitbringt.
     *
     * @param array<string, mixed> $antwort
     * @return list<array<string, mixed>>
     */
    private function serienAus(array $antwort): array
    {
        $raus = array_map('intval', explode(',', self::KEINE_SERIE));

        return array_values(array_filter(
            is_array($antwort['results'] ?? null) ? $antwort['results'] : [],
            static fn (mixed $z): bool => is_array($z) && isset($z['id'])
                && array_intersect(array_map('intval', (array) ($z['genre_ids'] ?? [])), $raus) === []
        ));
    }

    /** Kurzer Verbindungstest für die Einstellungen. */
    public function testKey(): string
    {
        $data = $this->request('/configuration', []);

        if (!isset($data['images'])) {
            throw new \RuntimeException('TMDB hat den Schlüssel nicht angenommen.');
        }

        return 'Verbindung zu TMDB steht.';
    }

    public static function imageUrl(?string $path, string $size = 'w500'): ?string
    {
        return $path === null || $path === '' ? null : self::IMAGE . "/$size$path";
    }

    /**
     * @param array<string, string|int|null> $params
     * @return array<string, mixed>
     */
    private function request(string $path, array $params): array
    {
        if ($this->apiKey === '') {
            throw new \RuntimeException('Es ist kein TMDB-Schlüssel hinterlegt.');
        }

        $params['api_key']    = $this->apiKey;
        $params['language'] ??= $this->language;

        $response = $this->http->get(self::BASE . $path, $params);

        if ($response->status === 401) {
            throw new \RuntimeException('TMDB hat den Schlüssel abgelehnt.');
        }

        if ($response->status === 404) {
            throw new EintragUnbekannt("TMDB kennt den Eintrag nicht: $path");
        }

        if ($response->status === 429) {
            throw new \RuntimeException('TMDB drosselt gerade. Später erneut versuchen.');
        }

        if (!$response->isSuccess()) {
            throw new \RuntimeException("TMDB antwortete mit HTTP {$response->status}.");
        }

        return $response->json();
    }

    /**
     * Ein Suchtreffer. Filme und Serien unterscheiden sich bei TMDB nur in den
     * Namen dreier Felder: title/name, release_date/first_air_date und
     * original_title/original_name.
     *
     * @param array<string, mixed> $row
     */
    private function trefferAus(array $row, MediaType $typ): SearchHit
    {
        $film = $typ === MediaType::Movie;

        return new SearchHit(
            mediaType:     $typ,
            providerId:    (string) $row['id'],
            quelle:        self::schluessel(),
            tmdbId:        (int) $row['id'],
            title:         (string) ($row[$film ? 'title' : 'name'] ?? ''),
            year:          $this->yearFrom($row[$film ? 'release_date' : 'first_air_date'] ?? null),
            overview:      $this->emptyToNull($row['overview'] ?? null),
            posterPath:    $this->emptyToNull($row['poster_path'] ?? null),
            popularity:    (float) ($row['popularity'] ?? 0),
            originalTitle: $this->emptyToNull($row[$film ? 'original_title' : 'original_name'] ?? null),
        );
    }

    /**
     * @param array<mixed> $genres
     * @return list<string>
     */
    private function genreNames(array $genres): array
    {
        $names = [];

        foreach ($genres as $genre) {
            if (isset($genre['name'])) {
                $names[] = (string) $genre['name'];
            }
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function images(array $data): array
    {
        return array_filter([
            'poster'   => $this->emptyToNull($data['poster_path'] ?? null),
            'backdrop' => $this->emptyToNull($data['backdrop_path'] ?? null),
        ], static fn (mixed $v): bool => $v !== null);
    }

    /**
     * Besetzung und die zwei, drei Namen dahinter, die jemanden interessieren.
     *
     * Bei Filmen liefert TMDB `credits`, bei Serien `aggregate_credits` — dort
     * steht die Rolle nicht direkt, sondern in `roles`, weil ein Darsteller
     * ueber mehrere Staffeln verschiedene Rollen haben kann. Beides wird hier
     * auf dieselbe flache Form gebracht.
     *
     * Zehn Namen reichen: eine Detailseite ist kein Abspann, und die Reihung
     * von TMDB stellt die Hauptrollen ohnehin nach vorn.
     *
     * @param array<string, mixed> $credits
     * @return array{cast?:list<array<string,mixed>>, crew?:list<array<string,mixed>>}
     */
    private function people(array $credits): array
    {
        $besetzung = [];

        foreach (array_slice($credits['cast'] ?? [], 0, 10) as $person) {
            if (!is_array($person) || ($person['name'] ?? '') === '') {
                continue;
            }

            $rolle = (string) ($person['character'] ?? '');

            if ($rolle === '' && isset($person['roles'][0]['character'])) {
                $rolle = (string) $person['roles'][0]['character'];
            }

            $besetzung[] = [
                // Die Nummer fuehrt von der Detailseite zur Darstellerseite.
                // Bis 0.8.13 fehlte sie, und vom Namen allein kam man nicht
                // sicher auf die Person.
                'id'    => (int) ($person['id'] ?? 0) ?: null,
                'name'  => (string) $person['name'],
                'rolle' => $rolle === '' ? null : $rolle,
                'bild'  => $this->emptyToNull($person['profile_path'] ?? null),
            ];
        }

        // Von der Mannschaft nur, wer den Ton angibt. Ein Kalender voller
        // Beleuchter hilft niemandem beim Aussuchen.
        $wichtig = ['Director', 'Creator', 'Screenplay', 'Writer'];
        $mannschaft = [];

        foreach ($credits['crew'] ?? [] as $person) {
            $aufgabe = (string) ($person['job'] ?? '');

            if (!is_array($person) || !in_array($aufgabe, $wichtig, true) || count($mannschaft) >= 4) {
                continue;
            }

            $mannschaft[] = ['name' => (string) ($person['name'] ?? ''), 'aufgabe' => $aufgabe];
        }

        // Bei Serien nennt TMDB die Erfinder oben im Datensatz, nicht in crew.
        foreach ($credits['created_by'] ?? [] as $person) {
            if (is_array($person) && ($person['name'] ?? '') !== '' && count($mannschaft) < 4) {
                $mannschaft[] = ['name' => (string) $person['name'], 'aufgabe' => 'Creator'];
            }
        }

        $ergebnis = [];

        if ($besetzung !== []) {
            $ergebnis['cast'] = $besetzung;
        }

        if ($mannschaft !== []) {
            $ergebnis['crew'] = $mannschaft;
        }

        return $ergebnis;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function ratings(array $data): array
    {
        $value = (float) ($data['vote_average'] ?? 0);

        if ($value <= 0) {
            return [];
        }

        return ['tmdb' => ['value' => round($value, 1), 'votes' => (int) ($data['vote_count'] ?? 0)]];
    }

    /**
     * @param array<mixed> $titles
     * @return list<string>
     */
    private function alternativeTitles(array $titles): array
    {
        $out = [];

        foreach ($titles as $entry) {
            $title = $entry['title'] ?? $entry['name'] ?? null;

            if (is_string($title) && $title !== '') {
                $out[] = $title;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Freigabe für Deutschland, sonst für die USA. Andere Länder bringen für
     * einen deutschsprachigen Bestand keinen Erkenntnisgewinn.
     *
     * @param array<mixed> $results
     */
    private function certification(array $results): ?string
    {
        foreach (['DE', 'US'] as $country) {
            foreach ($results as $entry) {
                if (($entry['iso_3166_1'] ?? '') !== $country) {
                    continue;
                }

                foreach ($entry['release_dates'] ?? [] as $release) {
                    $value = trim((string) ($release['certification'] ?? ''));

                    if ($value !== '') {
                        return "$country-$value";
                    }
                }
            }
        }

        return null;
    }

    /** @param array<mixed> $results */
    private function contentRating(array $results): ?string
    {
        foreach (['DE', 'US'] as $country) {
            foreach ($results as $entry) {
                if (($entry['iso_3166_1'] ?? '') === $country) {
                    $value = trim((string) ($entry['rating'] ?? ''));

                    if ($value !== '') {
                        return "$country-$value";
                    }
                }
            }
        }

        return null;
    }

    private function mapMovieStatus(string $status): string
    {
        return match ($status) {
            'Released'                          => 'released',
            'In Production', 'Post Production'  => 'in_production',
            'Planned'                           => 'announced',
            'Canceled'                          => 'cancelled',
            default                             => 'unknown',
        };
    }

    private function mapSeriesStatus(string $status): string
    {
        return match ($status) {
            'Returning Series' => 'continuing',
            'Ended'            => 'ended',
            'Canceled'         => 'cancelled',
            'In Production'    => 'in_production',
            'Planned'          => 'announced',
            default            => 'unknown',
        };
    }

    private function yearFrom(?string $date): ?int
    {
        if ($date === null || strlen($date) < 4) {
            return null;
        }

        $year = (int) substr($date, 0, 4);

        return $year > 1800 ? $year : null;
    }

    private function emptyToNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }
}
