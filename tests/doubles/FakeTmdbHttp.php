<?php

declare(strict_types=1);

namespace App\Testing;

use App\Core\HttpClientInterface;
use App\Core\HttpResponse;

/**
 * Ersatz für den echten HTTP-Zugriff auf TMDB.
 *
 * Die Antworten sind der echten Struktur nachgebildet, nicht vollständig: es
 * geht darum, die Zuordnung und die Übernahme ins Datenmodell prüfen zu können,
 * ohne einen Schlüssel und eine Internetverbindung zu brauchen. Absichtlich
 * enthalten sind auch die unangenehmen Fälle: ein Titel mit abweichendem Jahr,
 * ein Titel, der nur als Originaltitel passt, und ein Titel, den TMDB gar nicht
 * kennt.
 */
final class FakeTmdbHttp implements HttpClientInterface
{
    /** @var list<string> */
    public array $calls = [];

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        $path = parse_url($url, PHP_URL_PATH) ?? '';
        $path = str_replace('/3', '', $path);

        $this->calls[] = $path;

        $payload = match (true) {
            $path === '/configuration'          => ['images' => ['secure_base_url' => 'https://image.tmdb.org/t/p/']],
            $path === '/search/movie'           => $this->searchMovie((string) ($query['query'] ?? '')),
            $path === '/search/tv'              => $this->searchTv((string) ($query['query'] ?? '')),
            str_starts_with($path, '/movie/')   => $this->movie((int) basename($path)),
            (bool) preg_match('#^/tv/(\d+)/season/(\d+)$#', $path, $m) => $this->season((int) $m[1], (int) $m[2]),
            (bool) preg_match('#^/tv/(\d+)$#', $path, $m)             => $this->tv((int) $m[1]),
            (bool) preg_match('#^/collection/(\d+)$#', $path, $m)     => $this->reihe((int) $m[1]),
            (bool) preg_match('#^/find/(.+)$#', $path, $m)             => $this->finde(rawurldecode($m[1]), (string) ($query['external_source'] ?? '')),
            (bool) preg_match('#^/person/(\d+)$#', $path, $m)         => $this->person((int) $m[1], (string) ($query['language'] ?? '')),
            $path === '/search/person'          => $this->searchPerson((string) ($query['query'] ?? '')),
            default                             => null,
        };

        if ($payload === null) {
            return new HttpResponse(404, '{"status_message":"nicht gefunden"}', 'application/json');
        }

        return new HttpResponse(200, (string) json_encode($payload), 'application/json');
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        return new HttpResponse(405, '{}', 'application/json');
    }

    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        return new HttpResponse(405, '{}', 'application/json');
    }

    /** @return array<string, mixed> */
    private function searchMovie(string $query): array
    {
        $catalogue = [
            'dorn part two' => [[
                'id' => 693134, 'title' => 'Dorn: Part Two', 'original_title' => 'Dorn: Part Two',
                'release_date' => '2024-02-27', 'overview' => 'Ein Müller verteidigt sein Dorf.',
                'poster_path' => '/dorn2.jpg', 'popularity' => 812.5,
            ]],
            // Nicht im Testbestand: fuer den Rueckfall auf eine zweite Quelle.
            'a perfect detour' => [[
                'id' => 22582, 'title' => 'A Perfect Detour', 'original_title' => 'A Perfect Detour',
                'release_date' => '2009-08-07', 'overview' => 'Ein Paar auf einer Insel gerät in Verdacht.',
                'poster_path' => '/detour.jpg', 'popularity' => 21.4,
            ]],
            // Zwei Filme gleichen Titels aus demselben Jahr: fuer das Poster
            // unter Entdecken ist das kein eindeutiger Treffer.
            'zwilling' => [
                ['id' => 940001, 'title' => 'Zwilling', 'original_title' => 'Zwilling', 'release_date' => '2001-03-01',
                 'overview' => '', 'poster_path' => '/zwilling-a.jpg', 'popularity' => 5.0],
                ['id' => 940002, 'title' => 'Zwilling', 'original_title' => 'Zwilling', 'release_date' => '2001-09-01',
                 'overview' => '', 'poster_path' => '/zwilling-b.jpg', 'popularity' => 4.0],
            ],
            'ottenhofer' => [[
                'id' => 872585, 'title' => 'Ottenhofer', 'original_title' => 'Ottenhofer',
                'release_date' => '2023-07-19', 'overview' => 'Die Geschichte des Physikers.',
                'poster_path' => '/otto.jpg', 'popularity' => 430.1,
            ]],
            'the mantel' => [[
                'id' => 603, 'title' => 'Mantel', 'original_title' => 'The Mantel',
                'release_date' => '1999-03-30', 'overview' => 'Ein Programmierer entdeckt die Wahrheit.',
                'poster_path' => '/mantel.jpg', 'popularity' => 290.4,
            ]],
            'innenhof' => [[
                'id' => 27205, 'title' => 'Innenhof', 'original_title' => 'Innenhof',
                // Absichtlich ein Jahr daneben: der Ordner sagt 2010.
                'release_date' => '2010-07-15', 'overview' => 'Ein Dieb stiehlt Ideen aus Träumen.',
                'poster_path' => '/innenhof.jpg', 'popularity' => 380.0,
            ]],
            // Titel, wie sie aus deutschen Releasenamen kommen. Die Antworten
            // folgen dem echten TMDB: die Suche ignoriert Akzente, findet also
            // «Plotzlich», aber nicht die Umschrift «Ploetzlich».
            'selbst ist der koch - the recipe' => [[
                'id' => 18240, 'title' => 'Selbst ist der Koch', 'original_title' => 'The Recipe',
                'release_date' => '2009-06-01', 'overview' => 'Beschreibung zu Selbst ist der Koch.',
                'poster_path' => '/poster.jpg', 'popularity' => 60.2,
            ]],
            'selbst ist der koch' => [[
                'id' => 18240, 'title' => 'Selbst ist der Koch', 'original_title' => 'The Recipe',
                'release_date' => '2009-06-01', 'overview' => 'Beschreibung zu Selbst ist der Koch.',
                'poster_path' => '/poster.jpg', 'popularity' => 60.2,
            ]],
            'the recipe' => [[
                'id' => 18240, 'title' => 'Selbst ist der Koch', 'original_title' => 'The Recipe',
                'release_date' => '2009-06-01', 'overview' => 'Beschreibung zu Selbst ist der Koch.',
                'poster_path' => '/poster.jpg', 'popularity' => 60.2,
            ]],
            'der wolkenfischer - cloudburst' => [[
                'id' => 2270, 'title' => 'Der Wolkenfischer', 'original_title' => 'Cloudburst',
                'release_date' => '2007-08-09', 'overview' => 'Beschreibung zu Der Wolkenfischer.',
                'poster_path' => '/poster.jpg', 'popularity' => 40.5,
            ]],
            'der wolkenfischer' => [[
                'id' => 2270, 'title' => 'Der Wolkenfischer', 'original_title' => 'Cloudburst',
                'release_date' => '2007-08-09', 'overview' => 'Beschreibung zu Der Wolkenfischer.',
                'poster_path' => '/poster.jpg', 'popularity' => 40.5,
            ]],
            'cloudburst' => [[
                'id' => 2270, 'title' => 'Der Wolkenfischer', 'original_title' => 'Cloudburst',
                'release_date' => '2007-08-09', 'overview' => 'Beschreibung zu Der Wolkenfischer.',
                'poster_path' => '/poster.jpg', 'popularity' => 40.5,
            ], [
                'id' => 11337, 'title' => 'Cloudburst Memories', 'original_title' => 'Cloudburst Memories',
                'release_date' => '1980-09-26', 'overview' => 'Beschreibung zu Cloudburst Memories.',
                'poster_path' => '/poster.jpg', 'popularity' => 9.1,
            ]],
            'plotzlich professor 2' => [[
                'id' => 11130, 'title' => 'Plötzlich Professor 2', 'original_title' => 'The Professor Diaries 2: Formal Engagement',
                'release_date' => '2004-08-06', 'overview' => 'Beschreibung zu Plötzlich Professor 2.',
                'poster_path' => '/poster.jpg', 'popularity' => 35.0,
            ]],
            'professorentausch wieder vertauscht' => [[
                'id' => 643882, 'title' => 'Professorentausch 2 - Wieder vertauscht', 'original_title' => 'The Professor Switch: Switched Again',
                'release_date' => '2020-11-19', 'overview' => 'Beschreibung zu Professorentausch 2 - Wieder vertauscht.',
                'poster_path' => '/poster.jpg', 'popularity' => 22.4,
            ]],
            'evening elsewhere all at rest' => [[
                'id' => 545611, 'title' => 'Evening Elsewhere All at Rest',
                'original_title' => 'Evening Elsewhere All at Rest',
                'release_date' => '2022-03-24', 'overview' => 'Eine Waschsalonbesitzerin rettet das Multiversum.',
                'poster_path' => '/eeaao.jpg', 'popularity' => 200.0,
            ]],
        ];

        return ['results' => $catalogue[mb_strtolower($query)] ?? []];
    }

    /** @return array<string, mixed> */
    private function searchTv(string $query): array
    {
        $catalogue = [
            'the exilant' => [[
                'id' => 63639, 'name' => 'The Exilant', 'original_name' => 'The Exilant',
                'first_air_date' => '2015-12-14', 'overview' => 'Ein Kriminalfall im besiedelten Sonnensystem.',
                'poster_path' => '/exilant.jpg', 'popularity' => 190.2,
            ]],
            'chronisten' => [[
                'id' => 87108, 'name' => 'Chronisten', 'original_name' => 'Chronisten',
                'first_air_date' => '2019-05-06', 'overview' => 'Die Reaktorkatastrophe von 1986.',
                'poster_path' => '/chronisten.jpg', 'popularity' => 120.0,
            ]],
            'damm' => [[
                'id' => 70523, 'name' => 'Damm', 'original_name' => 'Damm',
                'first_air_date' => '2017-12-01', 'overview' => 'Vier Familien in Winden.',
                'poster_path' => '/dark.jpg', 'popularity' => 150.0,
            ]],
        ];

        return ['results' => $catalogue[mb_strtolower($query)] ?? []];
    }

    /** @return array<string, mixed>|null */
    /**
     * Die Teile einer Reihe.
     *
     * Absichtlich in der falschen Reihenfolge und mit einem angekuendigten
     * Teil ohne Termin: sortiert wird in Foyer, und ein Teil ohne Jahr gehoert
     * ans Ende.
     *
     * @return array<string, mixed>|null
     */
    private function reihe(int $id): ?array
    {
        if ($id !== 726871) {
            return null;
        }

        return [
            'id' => 726871, 'name' => 'Dorn Filmreihe',
            'parts' => [
                ['id' => 693134, 'title' => 'Dorn: Part Two', 'release_date' => '2024-02-27',
                 'overview' => 'Teil zwei.', 'poster_path' => '/dorn2.jpg'],
                ['id' => 438631, 'title' => 'Dorn', 'release_date' => '2021-09-15',
                 'overview' => 'Teil eins.', 'poster_path' => '/dorn1.jpg'],
                ['id' => 710113, 'title' => 'Dorn: Part Three', 'release_date' => '',
                 'overview' => 'Angekündigt.', 'poster_path' => null],
            ],
        ];
    }

    /**
     * /find wie bei TMDB: zu einer IMDb-Kennung die passenden Eintraege.
     *
     * @return array<string, mixed>
     */
    private function finde(string $kennung, string $art): array
    {
        $filme  = [];
        $serien = [];

        if ($art === 'imdb_id') {
            foreach ([693134, 872585, 603, 27205, 545611, 18240, 2270, 11130, 643882] as $id) {
                if (($this->movie($id)['imdb_id'] ?? null) === $kennung) {
                    $filme[] = ['id' => $id, 'title' => $this->movie($id)['title'],
                        'release_date' => $this->movie($id)['release_date'],
                        'poster_path' => $this->movie($id)['poster_path']];
                }
            }
        }

        // Seit 0.8.16 fragt Entdecken auch ueber die TVDB-Kennung nach dem
        // Poster einer Serie.
        if ($art === 'tvdb_id') {
            foreach ([63639, 87108, 70523] as $id) {
                if ((string) ($this->tv($id)['external_ids']['tvdb_id'] ?? '') === $kennung) {
                    $serien[] = ['id' => $id, 'name' => $this->tv($id)['name'],
                        'first_air_date' => $this->tv($id)['first_air_date'],
                        'poster_path' => $this->tv($id)['poster_path']];
                }
            }
        }

        return ['movie_results' => $filme, 'tv_results' => $serien, 'person_results' => []];
    }

    private function movie(int $id): ?array
    {
        $movies = [
            693134 => ['Dorn: Part Two', '2024-02-27', 166, 'tt15239678', ['Science Fiction', 'Abenteuer'], 8.2],
            872585 => ['Ottenhofer', '2023-07-19', 181, 'tt15398776', ['Drama', 'Historie'], 8.1],
            603    => ['Mantel', '1999-03-30', 136, 'tt0133093', ['Action', 'Science Fiction'], 8.2],
            27205  => ['Innenhof', '2010-07-15', 148, 'tt1375666', ['Action', 'Science Fiction'], 8.4],
            545611 => ['Evening Elsewhere All at Rest', '2022-03-24', 139, 'tt6710474', ['Action', 'Abenteuer'], 7.8],
            // Mit Originaltitel als siebtem Feld: dort weicht er vom deutschen ab.
            18240  => ['Selbst ist der Koch', '2009-06-01', 108, 'tt1041829', ['Komödie', 'Liebesfilm'], 7.1, 'The Recipe'],
            2270   => ['Der Wolkenfischer', '2007-08-09', 127, 'tt0486655', ['Abenteuer', 'Fantasy'], 7.1, 'Cloudburst'],
            11130  => ['Plötzlich Professor 2', '2004-08-06', 113, 'tt0368933', ['Komödie', 'Familie'], 6.3,
                       'The Professor Diaries 2: Formal Engagement'],
            643882 => ['Professorentausch 2 - Wieder vertauscht', '2020-11-19', 96, 'tt10612922', ['Komödie'], 6.6,
                       'The Professor Switch: Switched Again'],
        ];

        if (!isset($movies[$id])) {
            return null;
        }

        [$title, $date, $runtime, $imdb, $genres, $rating] = $movies[$id];
        $original = $movies[$id][6] ?? $title;

        return [
            'id' => $id, 'title' => $title, 'original_title' => $original,
            'release_date' => $date, 'runtime' => $runtime, 'status' => 'Released',
            'overview' => "Beschreibung zu $title.",
            'imdb_id' => $imdb,
            // «Dorn: Part Two» gehoert zu einer Reihe. Genau daran haengt die
            // Anzeige der weiteren Teile auf der Detailseite.
            'belongs_to_collection' => $id === 693134
                ? ['id' => 726871, 'name' => 'Dorn Filmreihe', 'poster_path' => '/reihe.jpg']
                : null,
            'poster_path' => '/poster.jpg', 'backdrop_path' => '/backdrop.jpg',
            'vote_average' => $rating, 'vote_count' => 12000,
            'original_language' => 'en',
            'genres' => array_map(static fn (string $g): array => ['name' => $g], $genres),
            'release_dates' => ['results' => [
                ['iso_3166_1' => 'DE', 'release_dates' => [['certification' => '12']]],
            ]],
            'alternative_titles' => ['titles' => [
                ['title' => $title . ' (Originalfassung)'],
            ]],
            // Wie TMDB es liefert: cast in Abspannreihenfolge, crew gemischt.
            // Mit der Nummer der Person, die zur Darstellerseite fuehrt; die
            // «Nebenrolle» bleibt ohne, wie die Besetzung von vor 0.8.14.
            'credits' => [
                'cast' => [
                    ['id' => 9001, 'name' => 'Erste Hauptrolle',  'character' => 'Held',      'profile_path' => '/a.jpg', 'order' => 0],
                    ['id' => 9002, 'name' => 'Zweite Hauptrolle', 'character' => 'Heldin',    'profile_path' => '/b.jpg', 'order' => 1],
                    ['name' => 'Nebenrolle',        'character' => 'Nachbar',   'profile_path' => null,     'order' => 2],
                    ['id' => 9011, 'name' => 'Elfter im Bunde',   'character' => 'Statist 1', 'profile_path' => null,     'order' => 10],
                    ['name' => 'Zwoelfter',         'character' => 'Statist 2', 'profile_path' => null,     'order' => 11],
                    ['name' => 'Dreizehnter',       'character' => 'Statist 3', 'profile_path' => null,     'order' => 12],
                    ['name' => 'Vierzehnter',       'character' => 'Statist 4', 'profile_path' => null,     'order' => 13],
                    ['name' => 'Fuenfzehnter',      'character' => 'Statist 5', 'profile_path' => null,     'order' => 14],
                    ['name' => 'Sechzehnter',       'character' => 'Statist 6', 'profile_path' => null,     'order' => 15],
                    ['name' => 'Siebzehnter',       'character' => 'Statist 7', 'profile_path' => null,     'order' => 16],
                    ['name' => 'Achtzehnter',       'character' => 'Statist 8', 'profile_path' => null,     'order' => 17],
                ],
                'crew' => [
                    ['name' => 'Der Beleuchter', 'job' => 'Gaffer'],
                    ['name' => 'Die Regie',      'job' => 'Director'],
                    ['name' => 'Das Drehbuch',   'job' => 'Screenplay'],
                ],
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    private function tv(int $id): ?array
    {
        $series = [
            63639 => ['The Exilant', '2015-12-14', 'Ended',            [1 => 10, 2 => 13, 5 => 10], 12345],
            87108 => ['Chronisten',   '2019-05-06', 'Ended',            [1 => 5],                    360893],
            70523 => ['Damm',        '2017-12-01', 'Ended',            [0 => 2, 1 => 10, 2 => 8],   70523],
        ];

        if (!isset($series[$id])) {
            return null;
        }

        [$name, $date, $status, $seasons, $tvdb] = $series[$id];

        $seasonList = [];

        foreach ($seasons as $number => $episodes) {
            $seasonList[] = [
                'season_number' => $number,
                'name'          => $number === 0 ? 'Specials' : "Staffel $number",
                'episode_count' => $episodes,
                'poster_path'   => "/season$number.jpg",
            ];
        }

        return [
            'id' => $id, 'name' => $name, 'original_name' => $name,
            'first_air_date' => $date, 'status' => $status,
            'episode_run_time' => [52],
            'overview' => "Beschreibung zu $name.",
            'poster_path' => '/poster.jpg', 'backdrop_path' => '/backdrop.jpg',
            'vote_average' => 8.5, 'vote_count' => 5000,
            'original_language' => $id === 70523 ? 'de' : 'en',
            'networks' => [['name' => $id === 70523 ? 'Sender A' : 'Sender B']],
            'genres' => [['name' => 'Drama']],
            'seasons' => $seasonList,
            'external_ids' => ['imdb_id' => 'tt1234567', 'tvdb_id' => $tvdb],
            'content_ratings' => ['results' => [['iso_3166_1' => 'DE', 'rating' => '16']]],
            'alternative_titles' => ['results' => [['title' => "$name (Originaltitel)"]]],
            // Bei Serien nennt TMDB die Rolle unter «roles»: ueber die
            // Staffeln koennen es mehrere sein.
            'aggregate_credits' => $id === 63639 ? ['cast' => [
                ['id' => 9001, 'name' => 'Erste Hauptrolle', 'profile_path' => '/a.jpg',
                 'roles' => [['character' => 'Kommissar Berg', 'episode_count' => 20]]],
                ['id' => 9004, 'name' => 'Serienheldin', 'profile_path' => null,
                 'roles' => [['character' => 'Naomi Nagata', 'episode_count' => 62]]],
            ]] : ['cast' => []],
        ];
    }

    /**
     * Eine Person mit ihren Rollen, wie /person/{id}?append_to_response=combined_credits.
     *
     * Die erste ist so gebaut, dass jeder Weg der Darstellerseite einmal
     * vorkommt: Titel im Bestand ueber die Nummer, «Mantel» nur ueber Titel und
     * Jahr (der Eintrag hat keine Nummer), fehlende Filme, ein angefragter, einer
     * ohne Termin, eine Serie mit zwei Rollen, eine fehlende Serie. Dazu, was
     * herausfallen muss: ein Auftritt als sie selbst, eine Talkshow, eine
     * Nachrichtensendung und ein Film fuer Erwachsene. Deutsch hat sie keine
     * Beschreibung, englisch schon.
     *
     * @return array<string, mixed>|null
     */
    private function person(int $id, string $sprache): ?array
    {
        $film  = static fn (int $nummer, string $titel, string $datum, string $rolle, ?string $poster = null, array $mehr = []): array
            => ['media_type' => 'movie', 'id' => $nummer, 'title' => $titel, 'release_date' => $datum,
                'character' => $rolle, 'poster_path' => $poster, 'popularity' => 10.0, ...$mehr];
        $serie = static fn (int $nummer, string $titel, string $datum, string $rolle, int $folgen, array $genres, ?string $poster = null): array
            => ['media_type' => 'tv', 'id' => $nummer, 'name' => $titel, 'first_air_date' => $datum,
                'character' => $rolle, 'episode_count' => $folgen, 'genre_ids' => $genres,
                'poster_path' => $poster, 'popularity' => 10.0];

        return match ($id) {
            9001 => [
                'id' => 9001, 'name' => 'Erste Hauptrolle', 'gender' => 2,
                'birthday' => '1971-03-31', 'deathday' => null, 'place_of_birth' => 'Musterstadt, Schottland',
                'known_for_department' => 'Acting', 'profile_path' => '/a.jpg',
                'biography' => str_starts_with($sprache, 'en')
                    ? 'Born in Musterstadt, Scotland. Known for playing heroes.'
                    : '',
                'combined_credits' => ['cast' => [
                    $film(693134, 'Dorn: Part Two', '2024-02-27', 'Held', '/dorn2.jpg'),
                    $film(27205, 'Innenhof', '2010-07-15', 'Held (voice)', '/innenhof.jpg'),
                    $film(603, 'Mantel', '1999-03-30', 'Held', '/mantel.jpg'),
                    $film(18240, 'Selbst ist der Koch', '2009-06-01', 'Koch', '/koch.jpg'),
                    $film(2270, 'Der Wolkenfischer', '2007-08-09', 'Fischer', '/stern.jpg'),
                    $film(710113, 'Dorn: Part Three', '', 'Held'),
                    $film(777001, 'Hinter den Kulissen', '2020-01-01', 'Self'),
                    $film(999001, 'Nicht jugendfrei', '2001-01-01', 'Jemand', null, ['adult' => true]),
                    $serie(63639, 'The Exilant', '2015-12-14', 'Kommissar Berg', 20, [18, 10765], '/exilant.jpg'),
                    $serie(63639, 'The Exilant', '2015-12-14', 'Berg (Erscheinung)', 3, [18, 10765], '/exilant.jpg'),
                    $serie(1399, 'Garden of Thorns', '2011-04-17', 'Ritter Falk', 4, [10765, 18], '/dornen.jpg'),
                    $serie(1220, 'The Late Evening Show', '2007-02-22', 'Guest', 5, [10767, 35]),
                    $serie(4130, 'Abendjournal', '1952-12-26', 'Interviewpartner', 1, [10763]),
                ]],
            ],
            9002 => [
                'id' => 9002, 'name' => 'Zweite Hauptrolle', 'gender' => 1,
                'birthday' => '1940-05-02', 'deathday' => '2011-08-20', 'place_of_birth' => 'Hamburg',
                'known_for_department' => 'Acting', 'profile_path' => null,
                'biography' => 'Eine deutsche Schauspielerin.',
                'combined_credits' => ['cast' => [
                    $film(872585, 'Ottenhofer', '2023-07-19', 'Heldin', '/otto.jpg'),
                ]],
            ],
            // Neben den Hauptrollen ein ungenannter Augenblick in einem Film,
            // eine Folge einer Zeichentrickserie, ein Auftritt unter eigenem
            // Namen. Dazu die Grenzen: ungenannt
            // ganz vorn (die Puppen), zwei und drei Folgen, ein Film mit einer
            // genannten und einer ungenannten Rolle.
            9003 => [
                'id' => 9003, 'name' => 'Dritte Hauptrolle', 'gender' => 2,
                'birthday' => '1963-06-09', 'deathday' => null, 'place_of_birth' => 'Beispielhausen',
                'known_for_department' => 'Acting', 'profile_path' => '/c.jpg',
                'biography' => 'Ein Schauspieler mit vielen kleinen Auftritten.',
                'combined_credits' => ['cast' => [
                    $film(930001, 'Fluch der Lagune', '2003-07-09', 'Kapitän Rotbart', '/fluch.jpg', ['order' => 0]),
                    $film(930002, 'Hafenstrasse 21', '2012-03-12', 'Officer Ben Krause (uncredited)', '/hafen.jpg', ['order' => 18]),
                    $film(930003, 'Die Puppen', '1979-06-22', 'Frau Igel (Uncredited)', null, ['order' => 1]),
                    $film(930004, 'Hans und Grete', '2011-11-11', 'Dritte Hauptrolle', null, ['order' => 19]),
                    $film(930005, 'Letzte Runde', '1991-09-13', 'Mann im Fernsehen (cameo)', null, ['order' => 10]),
                    $film(930006, 'Rückblick', '2005-01-01', 'Rotbart (archive footage)', null, ['order' => 3]),
                    $film(930007, 'Doppelrolle', '2008-01-01', 'Bruder', null, ['order' => 2]),
                    $film(930007, 'Doppelrolle', '2008-01-01', 'Zwilling (uncredited)', null, ['order' => 25]),
                    $serie(930101, 'Hafenstrasse 21', '1987-04-12', 'Officer Ben Krause', 80, [80, 18], '/hafen-serie.jpg'),
                    $serie(930102, 'Seestern Paul', '1999-05-01', 'Wellenreiter (voice)', 1, [16, 35]),
                    $serie(930103, 'Krimiserie', '2015-01-01', 'Gaststar', 2, [80]),
                    $serie(930104, 'Kurze Serie', '2018-01-01', 'Hauptfigur', 3, [18]),
                    $serie(930105, 'Zeichentrick', '2004-01-01', 'Figur A (voice)', 1, [16]),
                    $serie(930105, 'Zeichentrick', '2004-01-01', 'Figur B (voice)', 1, [16]),
                ]],
            ],
            // Nur kleine Auftritte: dann stehen sie gleich da.
            9005 => [
                'id' => 9005, 'name' => 'Fuenfte Nebenrolle', 'gender' => 1,
                'birthday' => null, 'deathday' => null, 'place_of_birth' => null,
                'known_for_department' => 'Acting', 'profile_path' => null,
                'biography' => 'Kommt nur kurz vor.',
                'combined_credits' => ['cast' => [
                    $film(930201, 'Großer Film', '2019-05-01', 'Passantin (uncredited)', null, ['order' => 40]),
                    $serie(930202, 'Lange Serie', '2010-01-01', 'Kundin', 1, [35]),
                ]],
            ],
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function searchPerson(string $name): array
    {
        $katalog = [
            // Zwei gleichen Namens: wer vor der Kamera steht, geht vor, auch
            // wenn der andere bekannter ist.
            'erste hauptrolle' => [
                ['id' => 9999, 'name' => 'Erste Hauptrolle', 'known_for_department' => 'Directing', 'popularity' => 80.0],
                ['id' => 9001, 'name' => 'Erste Hauptrolle', 'known_for_department' => 'Acting', 'popularity' => 50.0, 'profile_path' => '/a.jpg'],
            ],
            // Kein gleicher Name, mehrere Treffer: offen.
            'hauptrolle' => [
                ['id' => 9001, 'name' => 'Erste Hauptrolle', 'known_for_department' => 'Acting', 'popularity' => 50.0],
                ['id' => 9002, 'name' => 'Zweite Hauptrolle', 'known_for_department' => 'Acting', 'popularity' => 40.0],
            ],
            // Kein gleicher Name, aber nur einer: der gilt.
            'zweite haupt' => [
                ['id' => 9002, 'name' => 'Zweite Hauptrolle', 'known_for_department' => 'Acting', 'popularity' => 40.0],
            ],
        ];

        return ['results' => $katalog[mb_strtolower(trim($name))] ?? []];
    }

    /** @return array<string, mixed>|null */
    private function season(int $seriesId, int $seasonNumber): ?array
    {
        $overview = $this->tv($seriesId);

        if ($overview === null) {
            return null;
        }

        $count = 0;

        foreach ($overview['seasons'] as $season) {
            if ($season['season_number'] === $seasonNumber) {
                $count = (int) $season['episode_count'];
                break;
            }
        }

        $episodes = [];

        for ($i = 1; $i <= $count; $i++) {
            $episodes[] = [
                'episode_number' => $i,
                'name'           => sprintf('Folge %d', $i),
                'overview'       => sprintf('Beschreibung zu Staffel %d, Folge %d.', $seasonNumber, $i),
                'air_date'       => sprintf('20%02d-%02d-%02d', 15 + $seasonNumber, ($i % 12) + 1, ($i % 28) + 1),
                'runtime'        => 52,
            ];
        }

        return ['season_number' => $seasonNumber, 'episodes' => $episodes];
    }
}
