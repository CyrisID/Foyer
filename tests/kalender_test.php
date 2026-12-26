<?php

declare(strict_types=1);

/**
 * Film- und Serientermine im Kalender: Kinostarts, digitale
 * Veroeffentlichungen und Serienstarts.
 *
 * Der Anlass: der Kalender zeigte nur Sendetermine von Folgen. Bei einem
 * Bestand aus abgeschlossenen Serien war er damit dauerhaft leer, und die
 * Frage, ab wann es einen Film ueberhaupt zu holen gibt, beantwortete er gar
 * nicht.
 *
 * Aufruf: php tests/kalender_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/doubles/NurGetHttp.php';
require __DIR__ . '/doubles/Vorlage.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpClientInterface;
use App\Core\HttpResponse;
use App\Core\Logger;
use App\Metadata\Neuerscheinung;
use App\Task\Handler\UpcomingReleasesTask;
use App\Task\TaskProgress;

$bestanden = 0;
$gescheitert = 0;

function pruefe(string $was, mixed $ist, mixed $soll, string $hinweis = ''): void
{
    global $bestanden, $gescheitert;

    if ($ist === $soll) {
        printf("  %-56s ok%s\n", $was, $hinweis === '' ? '' : "  ($hinweis)");
        $bestanden++;

        return;
    }

    printf("  %-56s FEHLGESCHLAGEN (erwartet %s, war %s)\n", $was,
        var_export($soll, true), var_export($ist, true));
    $gescheitert++;
}

$root     = dirname(__DIR__);
$settings = require $root . '/config/config.php';
date_default_timezone_set('Europe/Berlin');

$database = new Database($settings['db']);
$config   = new Config($database, $root . '/config/config.php');

/**
 * Was TMDB unter /movie/{id} zu den Terminen eines Films sagt.
 *
 * Die Wiederauffuehrungen folgen dem, was TMDB zu alten Filmen fuehrt: einer
 * von 2010 im Fernsehen samt Mediathek, einer mit DVD seit 2001 ebenso, einer
 * von 1993 noch einmal im Kino, einer zum Jubilaeum. null heisst: TMDB
 * antwortet nicht.
 *
 * @return array<string, mixed>|null
 */
function termineVon(int $id): ?array
{
    $tag  = static fn (string $wann): string => date('Y-m-d', strtotime($wann));
    $de   = static fn (array ...$termine): array => ['iso_3166_1' => 'DE', 'release_dates' => array_map(
        static fn (array $t): array => ['type' => $t[0], 'release_date' => $t[1] . 'T00:00:00.000Z', 'note' => $t[2] ?? ''],
        $termine
    )];
    $film = static fn (string $erst, array ...$laender): array
        => ['release_date' => $erst, 'release_dates' => ['results' => $laender]];

    return match ($id) {
        501 => $film($tag('-60 days'), $de([3, $tag('-50 days')], [4, $tag('today')])),
        502 => $film($tag('-700 days'), $de([4, $tag('+6 days')])),
        511 => $film('2010-02-14', $de([1, '2010-02-13', 'Berlinale'], [3, '2010-02-25'],
                                       [4, $tag('+3 days'), 'Sender.tv'], [6, $tag('+3 days'), 'Sender'])),
        512 => $film('1972-03-14', $de([3, '1972-08-24'], [5, '2001-07-22', 'DVD'],
                                       [5, '2008-10-06', 'Blu-ray'], [4, $tag('+5 days'), 'Sender.tv'])),
        601 => $film($tag('+4 days'), $de([3, $tag('+4 days')])),
        611 => $film('1993-01-01', $de([3, '1993-12-02'], [2, $tag('+10 days'), 'Re-release'])),
        612 => $film('1977-05-25', $de([3, '1978-02-09'], [3, $tag('+30 days'), '50th Anniversary'])),
        613 => $film($tag('+2 days'), $de([2, $tag('+2 days'), 'Vorpremiere'], [3, $tag('+12 days')])),
        520 => $film('1999-05-01', $de([5, '2000-01-10'], [4, $tag('+2 days')])),
        521 => $film($tag('+9 days'), $de([3, $tag('+9 days')])),
        522 => null,
        523 => $film($tag('+20 days'), $de([3, $tag('+20 days')])),
        default => $film($tag('today'), $de()),
    };
}

/**
 * Neue Serien, wie /discover/tv mit first_air_date sie liefert: nach
 * Beliebtheit, fuer jedes Fenster dieselben. Was davon in welchen Monat
 * gehoert, entscheidet die Aufgabe am Startdatum.
 *
 * @return list<array<string, mixed>>
 */
function neueSerien(): array
{
    $tag = static fn (string $wann): string => date('Y-m-d', strtotime($wann));

    return [
        // Eine Seifenoper fuehrt TMDB als Spielserie; das Genre verraet sie.
        ['id' => 705, 'name' => 'Sturm der Gefühle', 'first_air_date' => $tag('+3 days'), 'popularity' => 120.0,
         'overview' => 'Täglich neu.', 'genre_ids' => [10766, 18]],
        ['id' => 701, 'name' => 'Zauberschule', 'original_name' => 'Wizard School', 'first_air_date' => $tag('+14 days'),
         'popularity' => 33.7, 'overview' => 'Ein Junge erfährt, dass er zaubern kann.', 'poster_path' => '/z.jpg',
         'genre_ids' => [10765, 18], 'vote_count' => 0],
        // Ohne deutschen Text: eine fremdsprachige Dauerserie, die hier niemand zeigt.
        ['id' => 702, 'name' => 'Fremde Serie', 'first_air_date' => $tag('+5 days'), 'popularity' => 25.0,
         'overview' => '', 'genre_ids' => [18]],
        ['id' => 703, 'name' => 'Kleinkram', 'first_air_date' => $tag('+6 days'), 'popularity' => 1.0,
         'overview' => 'Kaum jemand kennt sie.', 'genre_ids' => [35]],
    ];
}

/**
 * Hoch bewertete Serien, von denen im Fenster eine Folge laeuft.
 *
 * @return list<array<string, mixed>>
 */
function laufendeSerien(): array
{
    return [
        ['id' => 711, 'name' => 'Die Rückkehr', 'popularity' => 93.4, 'vote_average' => 8.6, 'vote_count' => 6000,
         'overview' => 'Dritte Staffel.', 'poster_path' => '/r.jpg', 'genre_ids' => [18]],
        ['id' => 712, 'name' => 'Läuft schon', 'popularity' => 80.0, 'vote_average' => 8.1, 'vote_count' => 900,
         'overview' => 'Mitten in der Staffel.', 'genre_ids' => [18]],
        ['id' => 713, 'name' => 'Im Bestand', 'popularity' => 70.0, 'vote_average' => 8.0, 'vote_count' => 500,
         'overview' => 'Steht schon in der Bibliothek.', 'genre_ids' => [18]],
        ['id' => 714, 'name' => 'Angekündigt', 'popularity' => 50.0, 'vote_average' => 7.9, 'vote_count' => 300,
         'overview' => 'Die Staffel hat noch kein Datum, ihre erste Folge schon.', 'genre_ids' => [18]],
        ['id' => 718, 'name' => 'Funkloch', 'popularity' => 40.0, 'vote_average' => 7.6, 'vote_count' => 250,
         'overview' => 'TMDB antwortet nicht.', 'genre_ids' => [18]],
    ];
}

/**
 * Was /tv/{id} zu einer Serie sagt. null heisst: TMDB antwortet nicht.
 *
 * @return array<string, mixed>|null
 */
function serieVon(int $id): ?array
{
    $tag     = static fn (string $wann): string => date('Y-m-d', strtotime($wann));
    $staffel = static fn (int $nr, ?string $wann): array => ['season_number' => $nr, 'air_date' => $wann];

    return match ($id) {
        701 => ['id' => 701, 'seasons' => [$staffel(1, $tag('+14 days'))]],
        711 => ['id' => 711, 'seasons' => [$staffel(0, $tag('+2 days')), $staffel(1, '2023-01-15'),
                                           $staffel(2, '2025-04-13'), $staffel(3, $tag('+30 days'))]],
        712 => ['id' => 712, 'seasons' => [$staffel(1, '2024-02-01'), $staffel(2, $tag('-20 days'))]],
        713 => ['id' => 713, 'seasons' => [$staffel(4, $tag('+10 days'))]],
        714 => ['id' => 714, 'seasons' => [$staffel(1, '2022-09-01'), $staffel(2, '2024-09-01'), $staffel(3, null)],
                'next_episode_to_air' => ['season_number' => 3, 'episode_number' => 1, 'air_date' => $tag('+40 days')]],
        // Verschoben: gemerkt war Staffel 2 in fuenf Tagen.
        715 => ['id' => 715, 'seasons' => [$staffel(1, '2021-01-01'), $staffel(2, $tag('+25 days'))]],
        // Abgesagt: Staffel 2 hat kein Datum mehr.
        716 => ['id' => 716, 'seasons' => [$staffel(1, '2021-01-01'), $staffel(2, null)]],
        default => null,
    };
}

/**
 * TMDB-Doppel fuer /discover/movie und /movie/{id}.
 *
 * Es merkt sich die Abfragen: an ihnen entscheidet sich, ob Region, Zeitfenster
 * und Typ richtig gesetzt sind — und genau daran scheitert die Abfrage sonst
 * still, ohne dass eine Fehlermeldung kaeme.
 */
final class FakeDiscover extends \App\Testing\NurGetHttp
{
    /** @var list<array<string, mixed>> Abfragen an /discover/movie */
    public array $abfragen = [];

    /** @var list<int> Filme, deren Termine einzeln nachgefragt wurden */
    public array $nachgefragt = [];

    /** @var array<string, mixed> */
    public array $einzelabfrage = [];

    /** «ausfall»: TMDB antwortet auf keine Einzelabfrage. «programmfehler»: der Code darunter bricht. */
    public string $modus = '';

    /** @var list<array<string, mixed>> Abfragen an /discover/tv */
    public array $abfragenTv = [];

    /** @var list<int> Serien, die einzeln nachgefragt wurden */
    public array $nachgefragtTv = [];

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        if (preg_match('#/tv/(\d+)$#', $url, $teile) === 1) {
            $this->nachgefragtTv[] = (int) $teile[1];
            $serie = serieVon((int) $teile[1]);

            return $serie === null
                ? new HttpResponse(503, '', 'text/plain')
                : new HttpResponse(200, (string) json_encode($serie), 'application/json');
        }

        if (str_ends_with($url, '/discover/tv')) {
            $this->abfragenTv[] = $query;

            if ((int) ($query['page'] ?? 1) > 1) {
                return new HttpResponse(200, '{"results":[]}', 'application/json');
            }

            return new HttpResponse(200, (string) json_encode(['results' => isset($query['first_air_date.gte'])
                ? neueSerien()
                : laufendeSerien()]), 'application/json');
        }

        if (preg_match('#/movie/(\d+)$#', $url, $teile) === 1) {
            $this->nachgefragt[]  = (int) $teile[1];
            $this->einzelabfrage  = $query;

            if ($this->modus === 'programmfehler') {
                throw new \Error('Call to undefined method App\\Metadata\\TmdbClient::termine()');
            }

            if ($this->modus === 'ausfall') {
                return new HttpResponse(503, '', 'text/plain');
            }
            $film = termineVon((int) $teile[1]);

            return $film === null
                ? new HttpResponse(503, '', 'text/plain')
                : new HttpResponse(200, (string) json_encode($film), 'application/json');
        }

        $this->abfragen[] = $query;

        $typ = (string) ($query['with_release_type'] ?? '');
        $seite = (int) ($query['page'] ?? 1);

        if ($seite > 1) {
            return new HttpResponse(200, '{"results":[]}', 'application/json');
        }

        // Absteigend nach Beliebtheit, wie TMDB es liefert. Der letzte liegt
        // unter jeder sinnvollen Schwelle.
        $filme = $typ === '4'
            ? [
                ['id' => 501, 'title' => 'Nordlicht', 'release_date' => date('Y-m-d'),
                 'poster_path' => '/n.jpg', 'popularity' => 140.5, 'overview' => 'Text'],
                ['id' => 511, 'title' => 'Inselwahn', 'release_date' => date('Y-m-d', strtotime('+3 days')),
                 'poster_path' => '/i.jpg', 'popularity' => 120.0],
                ['id' => 512, 'title' => 'Familienbande', 'release_date' => date('Y-m-d', strtotime('+5 days')),
                 'poster_path' => '/f.jpg', 'popularity' => 90.0],
                ['id' => 502, 'title' => 'Windstille', 'release_date' => date('Y-m-d', strtotime('+6 days')),
                 'poster_path' => '/w.jpg', 'popularity' => 61.2],
                ['id' => 503, 'title' => 'Kleiner Quark', 'release_date' => date('Y-m-d', strtotime('+3 days')),
                 'poster_path' => null, 'popularity' => 1.8],
              ]
            : [
                ['id' => 601, 'title' => 'Sturmhöhe', 'release_date' => date('Y-m-d', strtotime('+4 days')),
                 'poster_path' => '/s.jpg', 'popularity' => 220.0],
                ['id' => 611, 'title' => 'Seidenweg', 'release_date' => date('Y-m-d', strtotime('+10 days')),
                 'poster_path' => '/k.jpg', 'popularity' => 150.0],
                // Gefunden wegen der Jubilaeumsvorfuehrung, gemeldet mit dem
                // ersten Kinostart — so liefert TMDB das wirklich.
                ['id' => 612, 'title' => 'Klassiker', 'release_date' => '1978-02-09',
                 'poster_path' => '/st.jpg', 'popularity' => 100.0],
                ['id' => 613, 'title' => 'Vorpremiere', 'release_date' => date('Y-m-d', strtotime('+2 days')),
                 'poster_path' => '/v.jpg', 'popularity' => 80.0],
                ['id' => 602, 'title' => 'Noch ein Quark', 'release_date' => date('Y-m-d', strtotime('+2 days')),
                 'poster_path' => null, 'popularity' => 0.9],
              ];

        return new HttpResponse(200, (string) json_encode(['results' => $filme]), 'application/json');
    }
}

final class TestbareTermine extends UpcomingReleasesTask
{
    public FakeDiscover $fake;

    protected function httpClient(): HttpClientInterface
    {
        return $this->fake ??= new FakeDiscover();
    }
}

// --- 1  Die Abfrage an TMDB -------------------------------------------------

echo "\n== 1  Was an TMDB geht\n";

$config->saveSetting('tmdb_api_key', 'test');
$config->saveSetting('kalender_filmtermine', '1');
$config->saveSetting('kalender_region', 'DE');
$config->saveSetting('kalender_beliebtheit', '30');
$config->saveSetting('kalender_je_monat', '60');
$config->saveSetting('kalender_tage', '28');
// Die Serienstarts haben ab Abschnitt 13 ihre eigenen Pruefungen.
$config->saveSetting('kalender_serienstarts', '0');

$database->execute('DELETE FROM upcoming_release');

$aufgabe = new TestbareTermine($database, $config, new Logger($database, 'test', false));
$auftrag = $database->insert('command', ['name' => 'UpcomingReleases', 'status' => 'started']);
$aufgabe->run([], new TaskProgress($database, $auftrag));

$erste = $aufgabe->fake->abfragen[0] ?? [];

pruefe('Die Region wird mitgeschickt', $erste['region'] ?? null, 'DE');
// region wirkt nur zusammen mit release_date; mit primary_release_date filtert
// TMDB gar nicht und liefert alles.
pruefe('Und zwar mit release_date, nicht primary_release_date',
    isset($erste['release_date.gte'], $erste['release_date.lte'])
    && !isset($erste['primary_release_date.gte']), true);
pruefe('Sortiert nach Beliebtheit', $erste['sort_by'] ?? null, 'popularity.desc');

$typen = array_values(array_unique(array_map(
    static fn (array $q): string => (string) ($q['with_release_type'] ?? ''),
    $aufgabe->fake->abfragen
)));

// «3|2» liefert den regulaeren Kinostart, «2|3» die eingeschraenkte
// Vorfuehrung. Die Reihenfolge ist kein Zufall.
pruefe('Beide Terminarten werden geholt', $typen, ['3|2', '4']);

// --- 2  Was gespeichert wird ------------------------------------------------

echo "\n== 2  Der Blockbuster-Filter\n";

$gemerkt = $database->all('SELECT tmdb_id, release_type, title FROM upcoming_release ORDER BY tmdb_id');
$titel   = array_map(static fn (array $z): string => (string) $z['title'], $gemerkt);

pruefe('Bekanntes wird gemerkt',
    in_array('Nordlicht', $titel, true) && in_array('Sturmhöhe', $titel, true), true);
pruefe('Unbekanntes fällt weg',
    !in_array('Kleiner Quark', $titel, true) && !in_array('Noch ein Quark', $titel, true), true,
    implode(', ', $titel));
pruefe('Kino und digital sind unterscheidbar',
    array_values(array_unique(array_map(
        static fn (array $z): int => (int) $z['release_type'], $gemerkt))), [4, 3]);

// --- 3  Ein zweiter Lauf legt nichts doppelt an -----------------------------

echo "\n== 3  Wiederholbarkeit\n";

$vorher = (int) $database->scalar('SELECT COUNT(*) FROM upcoming_release');

$zweite = new TestbareTermine($database, $config, new Logger($database, 'test', false));
$auftrag = $database->insert('command', ['name' => 'UpcomingReleases', 'status' => 'started']);
$zweite->run([], new TaskProgress($database, $auftrag));

pruefe('Zweiter Lauf ändert die Zahl nicht',
    (int) $database->scalar('SELECT COUNT(*) FROM upcoming_release'), $vorher);

// Derselbe Film kann zwei Termine haben — Kino und digital.
$database->execute(
    'INSERT INTO upcoming_release (tmdb_id, release_type, release_date, title, popularity)
     VALUES (601, 4, ?, ?, 220.0)
     ON DUPLICATE KEY UPDATE release_date = VALUES(release_date)',
    [date('Y-m-d', strtotime('+20 days')), 'Sturmhöhe']
);
pruefe('Ein Film darf beide Termine haben',
    (int) $database->scalar('SELECT COUNT(*) FROM upcoming_release WHERE tmdb_id = 601'), 2);

// --- 4  Abgelaufenes verschwindet -------------------------------------------

echo "\n== 4  Was aus dem Fenster fällt\n";

$database->execute(
    'INSERT INTO upcoming_release (tmdb_id, release_type, release_date, title, popularity)
     VALUES (999, 4, ?, ?, 500) ON DUPLICATE KEY UPDATE release_date = VALUES(release_date)',
    [date('Y-m-d', strtotime('-60 days')), 'Uraltes']
);

$dritte = new TestbareTermine($database, $config, new Logger($database, 'test', false));
$auftrag = $database->insert('command', ['name' => 'UpcomingReleases', 'status' => 'started']);
$dritte->run([], new TaskProgress($database, $auftrag));

pruefe('Alte Termine werden entfernt',
    (int) $database->scalar('SELECT COUNT(*) FROM upcoming_release WHERE tmdb_id = 999'), 0);

// --- 5  Abschaltbar ---------------------------------------------------------

echo "\n== 5  Abschalten\n";

$config->saveSetting('kalender_filmtermine', '0');
$vierte = new TestbareTermine($database, $config, new Logger($database, 'test', false));
$auftrag = $database->insert('command', ['name' => 'UpcomingReleases', 'status' => 'started']);
$vierte->run([], new TaskProgress($database, $auftrag));

pruefe('Abgeschaltet fragt sie TMDB gar nicht', $vierte->fake->abfragen ?? [], []);
pruefe('Und sagt das auch',
    str_contains((string) $database->scalar('SELECT message FROM command WHERE id = ?', [$auftrag]),
        'abgeschaltet'), true);

$config->saveSetting('kalender_filmtermine', '1');

// --- 6  Ohne Schlüssel ------------------------------------------------------

echo "\n== 6  Ohne TMDB-Schlüssel\n";

$config->saveSetting('tmdb_api_key', '');
$fuenfte = new TestbareTermine($database, $config, new Logger($database, 'test', false));
$auftrag = $database->insert('command', ['name' => 'UpcomingReleases', 'status' => 'started']);
$fuenfte->run([], new TaskProgress($database, $auftrag));

pruefe('Ohne Schlüssel wird nichts abgefragt', $fuenfte->fake->abfragen ?? [], []);
pruefe('Und die Aufgabe scheitert nicht daran',
    (string) $database->scalar('SELECT status FROM command WHERE id = ?', [$auftrag]), 'started');

$config->saveSetting('tmdb_api_key', 'test');
$database->execute('DELETE FROM upcoming_release');

echo "\n";
// --- 7  Vormerken -----------------------------------------------------------

echo "\n== 7  Einen Termin vormerken\n";

$database->execute('DELETE FROM media_item WHERE tmdb_id = 990101');
$database->execute('DELETE FROM upcoming_release WHERE tmdb_id = 990101');
$database->execute(
    'INSERT INTO upcoming_release (tmdb_id, release_type, release_date, title, popularity)
     VALUES (990101, 3, ?, ?, 90), (990101, 4, ?, ?, 90)',
    [date('Y-m-d', strtotime('+3 days')), 'Vorgemerkter Film',
     date('Y-m-d', strtotime('+40 days')), 'Vorgemerkter Film']
);

// Der digitale Termin gilt, auch wenn der Kinostart frueher liegt: vor ihm
// fuehrt kein Indexer den Film. Geprueft wird die Auswahlregel selbst, nicht
// der Controller drumherum.
$gewaehlt = $database->one(
    'SELECT title, release_date FROM upcoming_release
      WHERE tmdb_id = ? ORDER BY release_type = 4 DESC, release_date ASC LIMIT 1',
    [990101]
);

pruefe('Der digitale Termin gewinnt vor dem Kinostart',
    (string) ($gewaehlt['release_date'] ?? ''), date('Y-m-d', strtotime('+40 days')));

// Ohne Erscheinungsdatum an der Einheit liefe ein vorgemerkter Film bei jeder
// Suche mit, um nichts zu finden. Mit ihm wartet Foyer bis zum Termin.
$bedingung = \App\Web\Controller\LibraryController::FEHLT;

$probeId = $database->insert('media_item', [
    'media_type' => 'movie', 'title' => 'Vorgemerkter Film', 'sort_title' => 'vorgemerkter film',
    'clean_title' => 'vorgemerkterfilm', 'tmdb_id' => 990101,
    'quality_profile_id' => 1, 'root_folder_id' => 1, 'monitored' => 1,
    'added_at' => date('Y-m-d H:i:s'),
]);
$database->insert('media_unit', [
    'item_id' => $probeId, 'monitored' => 1,
    'air_date' => date('Y-m-d', strtotime('+40 days')),
]);

$faellig = static fn (): int => (int) $database->scalar(
    "SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id
      WHERE i.id = ? AND $bedingung", [$probeId]
);

pruefe('Vor dem Termin wird nicht gesucht', $faellig(), 0);

$database->execute('UPDATE media_unit SET air_date = CURDATE() WHERE item_id = ?', [$probeId]);
pruefe('Ab dem Termin schon', $faellig(), 1);

$database->execute('DELETE FROM media_item WHERE id = ?', [$probeId]);
$database->execute('DELETE FROM upcoming_release WHERE tmdb_id = 990101');

// --- 8  Ein halbes Jahr voraus ----------------------------------------------

echo "\n== 8  Das Zeitfenster\n";

// Seit der Kalender nur belegte Tage zeigt, kostet ein weites Fenster keinen
// Platz mehr — es bringt nur mehr Inhalt. Vier Wochen waren die richtige
// Groesse fuer ein Wochenraster, in dem jeder Tag eine Zelle bekam.
// Geprueft wird die Vorgabe im Code und in der Migration, nicht der Wert in
// der Datenbank: den hat ein frueherer Abschnitt dieses Tests gesetzt, und
// eine Pruefung darauf misst dann sich selbst.
$controller = (string) file_get_contents(
    dirname(__DIR__) . '/src/Web/Controller/LibraryController.php'
);
$holer = (string) file_get_contents(
    dirname(__DIR__) . '/src/Task/Handler/UpcomingReleasesTask.php'
);
$migration = (string) file_get_contents(dirname(__DIR__) . '/db/migrations/014_halbjahr.sql');

pruefe('Der Kalender blickt ein halbes Jahr voraus',
    str_contains($controller, "'kalender_tage', '180'"), true);
pruefe('Das Holen der Termine ebenso',
    str_contains($holer, "'kalender_tage', '180'"), true);
pruefe('Und je Monat werden zehn gemerkt',
    str_contains($holer, "'kalender_je_monat', '10'"), true);
pruefe('Die Migration hebt die alte Vorgabe',
    str_contains($migration, "value = '180' WHERE name = 'kalender_tage'   AND value = '28'"), true);

// Eine Migration darf eine Entscheidung nicht ueberschreiben, nur weil sie
// eine neue Vorgabe mitbringt.
$config->saveSetting('kalender_tage', '45');
$database->execute("UPDATE config SET value = '180' WHERE name = 'kalender_tage' AND value = '28'");

pruefe('Ein selbst gesetzter Wert bleibt',
    (string) (new \App\Core\Config($database, dirname(__DIR__) . '/config/config.php'))
        ->setting('kalender_tage'), '45');

$config->saveSetting('kalender_tage', '180');

// TMDB liefert zwanzig Ergebnisse je Seite. Gefragt wird je Monat, und
// darunter sind Wiederauffuehrungen, die keinen Platz bekommen.
$aufgabe = (string) file_get_contents(dirname(__DIR__) . '/src/Task/Handler/UpcomingReleasesTask.php');
pruefe('Genug Seiten je Monat', str_contains($aufgabe, '$seite <= self::SEITEN_JE_MONAT'), true);

// Die Monatsueberschriften nennen das Jahr nur, wenn es nicht das laufende
// ist — sonst stuende es sechsmal da und sagte jedes Mal dasselbe.
$vorlage = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/calendar.twig');
pruefe('Nach Monaten gegliedert', str_contains($vorlage, 'kal__monat'), true);
pruefe('Das laufende Jahr bleibt ungenannt',
    str_contains($vorlage, "jahr === heute.slice(0, 4) ? '' :"), true);

// --- 9  Neu oder Wiederauffuehrung ------------------------------------------

echo "\n== 9  Neu oder Wiederaufführung\n";

// Ein alter Film ist keine Neuheit, nur weil ein Sender ihn zeigt und in die
// Mediathek stellt.
$database->execute('DELETE FROM upcoming_release');

// Was eine fruehere Fassung gemerkt hat: die Wiederauffuehrung selbst und
// Termine, die TMDB heute nicht mehr unter den beliebten nennt.
foreach ([[511, 4, '+3 days', 'Inselwahn'], [520, 4, '+2 days', 'Altlast'], [521, 3, '+9 days', 'Nachzügler'],
          [522, 4, '+7 days', 'Funkstille'], [523, 3, '+15 days', 'Verschoben'], [601, 4, '+20 days', 'Sturmhöhe']]
         as [$id, $art, $wann, $name]) {
    $database->execute(
        'INSERT INTO upcoming_release (tmdb_id, release_type, release_date, title, popularity) VALUES (?, ?, ?, ?, 50)',
        [$id, $art, date('Y-m-d', strtotime($wann)), $name]
    );
}

$config->saveSetting('kalender_tage', '180');
$database->execute("DELETE FROM app_log WHERE channel = 'test' AND message LIKE 'Nicht neu%'");

$lauf    = new TestbareTermine($database, $config, new Logger($database, 'test', false));
$auftrag = $database->insert('command', ['name' => 'UpcomingReleases', 'status' => 'started']);
$lauf->run([], new TaskProgress($database, $auftrag));

$termin = static function (int $id, int $art) use ($database): ?string {
    $wert = $database->scalar(
        'SELECT release_date FROM upcoming_release WHERE tmdb_id = ? AND release_type = ?', [$id, $art]);

    return $wert === null || $wert === false ? null : (string) $wert;
};
$tag = static fn (string $wann): string => date('Y-m-d', strtotime($wann));

pruefe('Ein neuer Film bleibt im Kalender', $termin(501, 4), $tag('today'));
pruefe('Alter Film mit erstem deutschen Heimkinotermin fehlt', $termin(511, 4), null, 'Film von 2010');
pruefe('Alter Film mit früherem Heimkinotermin fehlt', $termin(512, 4), null, 'DVD seit 2001');
pruefe('Wiederaufführung im Kino fehlt', $termin(611, 3), null, 'Film von 1993');
pruefe('Spät nach Deutschland gekommen bleibt', $termin(502, 4), $tag('+6 days'), '706 Tage danach');
pruefe('Der reguläre Kinostart gilt vor der Vorpremiere', $termin(613, 3), $tag('+12 days'));
pruefe('Bei einem Kinostart von 1978 wird gar nicht erst gefragt',
    in_array(612, $lauf->fake->nachgefragt, true), false);
pruefe('Gefragt wird mit allen Terminen des Films',
    $lauf->fake->einzelabfrage['append_to_response'] ?? null, 'release_dates');
pruefe('Gemerkte Wiederaufführung wird entfernt', $termin(520, 4), null);
pruefe('Gemerkter neuer Termin bleibt', $termin(521, 3), $tag('+9 days'), 'TMDB nennt ihn nicht mehr');
pruefe('Ohne Antwort von TMDB bleibt der Termin stehen', $termin(522, 4), $tag('+7 days'));
pruefe('Und das steht in einer Zeile, nicht je Film',
    (int) $database->scalar(
        "SELECT COUNT(*) FROM app_log WHERE channel = 'test' AND level = 'warn' AND message LIKE 'TMDB lieferte für 1 Film keine Termine (TMDB antwortete mit HTTP 503)%'"),
    1);
pruefe('Ein verschobener Termin wird nachgetragen', $termin(523, 3), $tag('+20 days'));
pruefe('Kein Film wird zweimal gefragt',
    $lauf->fake->nachgefragt === [] ? 0 : max(array_count_values($lauf->fake->nachgefragt)), 1,
    'Sturmhöhe hat Kino und Heimkino');
pruefe('Unter der Beliebtheitsschwelle wird nicht weitergeblättert',
    count(array_filter($lauf->fake->abfragen, static fn (array $q): bool => (int) ($q['page'] ?? 1) > 1)), 0);

$bilanz = (string) $database->scalar('SELECT message FROM command WHERE id = ?', [$auftrag]);
pruefe('Die Bilanz zählt, was nicht neu ist', str_contains($bilanz, '4 nicht neu'), true, $bilanz);

$zeile = (string) $database->scalar(
    "SELECT message FROM app_log WHERE channel = 'test' AND message LIKE 'Nicht neu%' ORDER BY id DESC LIMIT 1");
pruefe('Das Protokoll nennt Film und Grund',
    str_contains($zeile, 'Inselwahn (Heimkino ' . date('d.m.Y', strtotime('+3 days'))
        . '): Wiederaufführung, erstmals erschienen 2010'), true);
pruefe('Und den früheren Termin',
    str_contains($zeile, 'Familienbande (Heimkino ' . date('d.m.Y', strtotime('+5 days'))
        . '): kam in DE schon am 22.07.2001 ins Heimkino'), true);

$migration = (string) file_get_contents(dirname(__DIR__) . '/db/migrations/034_filmtermine_pruefen.sql');
pruefe('Nach dem Update wird gleich geprüft',
    str_contains($migration, "SET last_run = NULL WHERE name = 'UpcomingReleases'"), true);

$database->execute('DELETE FROM upcoming_release');

// --- 10  Wenn etwas schiefgeht ---------------------------------------------

echo "\n== 10  Wenn etwas schiefgeht\n";

// Nach dem Update auf 0.8.7 lief die Aufgabe in einem Worker mit alten
// Klassen: «Call to undefined method TmdbClient::termine()». Abgefangen und
// als Warnung je Film verbucht, galt der Lauf als erledigt, und im Protokoll
// standen sechsundzwanzig gleiche Zeilen.
$database->execute('DELETE FROM upcoming_release');
$database->execute("DELETE FROM app_log WHERE channel = 'test'");
$database->execute(
    'INSERT INTO upcoming_release (tmdb_id, release_type, release_date, title, popularity) VALUES (511, 4, ?, ?, 50)',
    [$tag('+3 days'), 'Inselwahn']
);

$kaputt = new TestbareTermine($database, $config, new Logger($database, 'test', false));
$kaputt->fake = new FakeDiscover();
$kaputt->fake->modus = 'programmfehler';
$auftrag = $database->insert('command', ['name' => 'UpcomingReleases', 'status' => 'started']);
$abgebrochen = null;

try {
    $kaputt->run([], new TaskProgress($database, $auftrag));
} catch (\Error $fehler) {
    $abgebrochen = $fehler->getMessage();
}

pruefe('Ein Programmfehler bricht den Lauf ab', $abgebrochen !== null, true, (string) $abgebrochen);
pruefe('Statt in Warnungen je Film unterzugehen',
    (int) $database->scalar("SELECT COUNT(*) FROM app_log WHERE channel = 'test' AND level = 'warn'"), 0);
pruefe('Gemerktes bleibt dabei stehen', $termin(511, 4), $tag('+3 days'));

$database->execute("DELETE FROM app_log WHERE channel = 'test'");
$ausfall = new TestbareTermine($database, $config, new Logger($database, 'test', false));
$ausfall->fake = new FakeDiscover();
$ausfall->fake->modus = 'ausfall';
$auftrag = $database->insert('command', ['name' => 'UpcomingReleases', 'status' => 'started']);
$ausfall->run([], new TaskProgress($database, $auftrag));

pruefe('Fällt TMDB aus, wird nach fünf Versuchen nicht weiter gefragt', count($ausfall->fake->nachgefragt), 5);
pruefe('Eine Warnung für alle',
    (int) $database->scalar("SELECT COUNT(*) FROM app_log WHERE channel = 'test' AND level = 'warn'"), 1);
pruefe('Sie nennt, wie viele nicht mehr gefragt wurden',
    str_contains((string) $database->scalar(
        "SELECT message FROM app_log WHERE channel = 'test' AND level = 'warn' LIMIT 1"),
        'nach 5 Fehlschlägen am Stück wurden'), true);
pruefe('Und der Kalender bleibt, wie er war', $termin(511, 4), $tag('+3 days'));

$database->execute('DELETE FROM upcoming_release');

// --- 11  Die Regel im Einzelnen ---------------------------------------------

echo "\n== 11  Die Regel im Einzelnen\n";

$von   = $tag('-7 days');
$bis   = $tag('+180 days');
$heute = $tag('today');
$film  = static fn (string $erst, array ...$laender): array
    => ['release_date' => $erst, 'release_dates' => ['results' => $laender]];
$land  = static fn (string $code, array ...$termine): array => ['iso_3166_1' => $code, 'release_dates' => array_map(
    static fn (array $t): array => ['type' => $t[0], 'release_date' => $t[1] . 'T00:00:00.000Z'], $termine)];
$urteil = static fn (int $art, array $f, ?string $gemeldet = null, string $region = 'DE'): array
    => Neuerscheinung::bewerte($art, $f, $region, $von, $bis, $gemeldet);

pruefe('Zwei Jahre nach der Erstveröffentlichung ist noch neu',
    $urteil(4, $film($tag('-730 days'), $land('DE', [4, $heute])))['termin'], $heute);
pruefe('Ein Tag mehr nicht',
    $urteil(4, $film($tag('-731 days'), $land('DE', [4, $heute])))['grund'],
    'Wiederaufführung, erstmals erschienen ' . substr($tag('-731 days'), 0, 4));
pruefe('Ohne Erstveröffentlichung zählt der früheste Termin irgendwo',
    $urteil(4, $film('', $land('US', [3, '2015-06-01']), $land('DE', [4, $heute])))['grund'],
    'Wiederaufführung, erstmals erschienen 2015');
pruefe('Eine Festivalpremiere zählt dabei nicht',
    $urteil(4, $film('', $land('US', [1, $tag('-1000 days')], [3, $tag('-100 days')]), $land('DE', [4, $heute])))['termin'],
    $heute);
pruefe('Heimkino ist digital oder Scheibe, was zuerst kommt',
    $urteil(4, $film($tag('-90 days'), $land('DE', [4, $tag('+8 days')], [5, $tag('+2 days')])))['termin'],
    $tag('+2 days'));
pruefe('Termine anderer Länder zählen nicht',
    $urteil(4, $film($tag('-90 days'), $land('US', [4, $tag('-60 days')]), $land('DE', [4, $tag('+5 days')])))['termin'],
    $tag('+5 days'));
pruefe('Ein Kinostart vor dem Fenster ist nicht neu',
    $urteil(3, $film($tag('-40 days'), $land('DE', [3, $tag('-30 days')], [3, $tag('+10 days')])))['grund'],
    'kam in DE schon am ' . date('d.m.Y', strtotime('-30 days')) . ' ins Kino');
pruefe('Heimkino zählt beim Kino nicht mit',
    $urteil(3, $film($tag('-40 days'), $land('DE', [4, $tag('-30 days')], [3, $tag('+10 days')])))['termin'],
    $tag('+10 days'));
pruefe('Ohne eigenen Termin gilt der gemeldete',
    $urteil(4, $film($tag('-30 days'), $land('DE', [3, $tag('-30 days')])), $tag('+4 days'))['termin'],
    $tag('+4 days'));
pruefe('Die Region in jeder Schreibweise',
    $urteil(3, $film($heute, $land('DE', [3, $tag('+3 days')])), null, 'de')['termin'], $tag('+3 days'));
pruefe('Nach dem Fenster weder Termin noch Grund',
    $urteil(3, $film($heute, $land('DE', [3, $tag('+400 days')]))), ['termin' => null, 'grund' => null]);

// --- 12  Je Monat die beliebtesten ----------------------------------------

echo "\n== 12  Je Monat die beliebtesten\n";

/**
 * Ein TMDB, das die Fenster ernst nimmt: /discover/movie liefert nur Filme
 * mit deutschem Kinostart im gefragten Zeitraum, nach Beliebtheit.
 *
 * Bis 0.8.28 galt eine feste Schwelle von 30. Monate vor dem Start liegen
 * auch die grossen Filme darunter, und der Kalender zeigte vor allem kleine
 * Filme kurz vor ihrem Start.
 */
final class MonatsFake extends \App\Testing\NurGetHttp
{
    /** @var array<int, array{0: string, 1: float, 2: string}> Titel, Beliebtheit, Kinostart */
    public array $filme = [];

    /** @var list<array<string, mixed>> */
    public array $abfragen = [];

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        if (preg_match('#/movie/(\d+)$#', $url, $teile) === 1) {
            [, , $tag] = $this->filme[(int) $teile[1]];

            return new HttpResponse(200, (string) json_encode(['release_date' => $tag, 'release_dates' => ['results' => [
                ['iso_3166_1' => 'DE', 'release_dates' => [['type' => 3, 'release_date' => $tag . 'T00:00:00.000Z']]],
            ]]]), 'application/json');
        }

        $this->abfragen[] = $query;
        $treffer = [];

        foreach ($this->filme as $id => [$titel, $beliebtheit, $tag]) {
            if (($query['with_release_type'] ?? '') === '3|2'
                && $tag >= $query['release_date.gte'] && $tag <= $query['release_date.lte']
            ) {
                $treffer[] = ['id' => $id, 'title' => $titel, 'release_date' => $tag, 'popularity' => $beliebtheit];
            }
        }

        usort($treffer, static fn (array $a, array $b): int => $b['popularity'] <=> $a['popularity']);

        return new HttpResponse(200, (string) json_encode([
            'results' => array_slice($treffer, ((int) ($query['page'] ?? 1) - 1) * 20, 20),
        ]), 'application/json');
    }
}

final class MonatsTermine extends UpcomingReleasesTask
{
    public MonatsFake $fake;

    protected function httpClient(): HttpClientInterface
    {
        return $this->fake;
    }
}

$naechster = date('Y-m-d', strtotime('first day of next month'));
$spaeter   = date('Y-m-15', strtotime('first day of +4 months'));
$im        = static fn (string $tag, int $tage): string => date('Y-m-d', strtotime("$tag +$tage days"));

$monatsFake = new MonatsFake();
$monatsFake->filme = [
    801 => ['Großer Wurf', 40.0, $im($naechster, 2)],
    802 => ['Zweiter', 30.0, $im($naechster, 9)],
    803 => ['Dritter', 20.0, $im($naechster, 9)],
    804 => ['Vierter', 10.0, $im($naechster, 16)],
    805 => ['Fünfter', 8.0, $im($naechster, 23)],
    806 => ['Sternenjäger', 12.0, $spaeter],
    807 => ['Winzling', 3.0, $im($spaeter, 3)],
];

$database->execute('DELETE FROM upcoming_release');
$config->saveSetting('kalender_filmtermine', '1');
$config->saveSetting('kalender_serienstarts', '0');
$config->saveSetting('kalender_beliebtheit', '5');
$config->saveSetting('kalender_je_monat', '3');
$config->saveSetting('kalender_tage', '180');

$monatlich = new MonatsTermine($database, $config, new Logger($database, 'test', false));
$monatlich->fake = $monatsFake;
$auftrag = $database->insert('command', ['name' => 'UpcomingReleases', 'status' => 'started']);
$monatlich->run([], new TaskProgress($database, $auftrag));

$gemerkt = array_map('intval', array_column(
    $database->all('SELECT tmdb_id FROM upcoming_release ORDER BY tmdb_id'), 'tmdb_id'));

pruefe('Je Monat die drei beliebtesten', array_values(array_intersect($gemerkt, [801, 802, 803, 804, 805])),
    [801, 802, 803]);
pruefe('Ein großer Film Monate vorher ist dabei, auch unter 30', in_array(806, $gemerkt, true), true);
pruefe('Unter der Mindestbeliebtheit nie', in_array(807, $gemerkt, true), false);
pruefe('Jeder Monat wird einzeln gefragt',
    count(array_unique(array_column($monatsFake->abfragen, 'release_date.gte'))) >= 6, true);

$monate = new \ReflectionMethod(UpcomingReleasesTask::class, 'monate');
$teile  = $monate->invoke(null, '2026-12-04', '2027-06-09', 10);

pruefe('Das Fenster in Kalendermonaten', count($teile), 7);
pruefe('Der erste Monat fast ganz', $teile[0], ['2026-12-04', '2026-12-31', 10]);
pruefe('Der letzte anteilig', $teile[6], ['2027-06-01', '2027-06-09', 3]);

$database->execute('DELETE FROM upcoming_release');
$config->saveSetting('kalender_je_monat', '10');

$migration = (string) file_get_contents(dirname(__DIR__) . '/db/migrations/043_serienstarts.sql');
pruefe('Die alte Schwelle sinkt auf 5',
    str_contains($migration, "SET value = '5' WHERE name = 'kalender_beliebtheit' AND value = '30'"), true);
pruefe('Ein selbst gesetzter Wert bleibt dabei',
    str_contains($migration, "WHERE name = 'kalender_beliebtheit' AND value = '30'"), true);

// --- 13  Serienstarts ------------------------------------------------------

echo "\n== 13  Serienstarts\n";

// Bis 0.8.28 kannte der Kalender nur Serien aus dem Bestand; neue fehlten.
$database->execute('DELETE FROM upcoming_series');
$database->execute("DELETE FROM media_item WHERE media_type = 'series' AND tmdb_id = 713");
$database->execute("DELETE FROM app_log WHERE channel = 'test'");

$bestandsSerie = $database->insert('media_item', [
    'media_type' => 'series', 'title' => 'Im Bestand', 'sort_title' => 'im bestand',
    'clean_title' => 'imbestand', 'tmdb_id' => 713,
    'quality_profile_id' => 1, 'root_folder_id' => 1, 'monitored' => 1,
    'added_at' => date('Y-m-d H:i:s'),
]);

foreach ([[715, 2, '+5 days', 'Verschoben'], [716, 2, '+8 days', 'Abgesagt'], [717, 1, '-30 days', 'Uralt']]
         as [$id, $nr, $wann, $name]) {
    $database->execute(
        'INSERT INTO upcoming_series (tmdb_id, season, air_date, title, popularity) VALUES (?, ?, ?, ?, 50)',
        [$id, $nr, date('Y-m-d', strtotime($wann)), $name]
    );
}

$config->saveSetting('kalender_filmtermine', '0');
$config->saveSetting('kalender_serienstarts', '1');
$config->saveSetting('kalender_bewertung', '7.5');

$serienLauf = new TestbareTermine($database, $config, new Logger($database, 'test', false));
$auftrag    = $database->insert('command', ['name' => 'UpcomingReleases', 'status' => 'started']);
$serienLauf->run([], new TaskProgress($database, $auftrag));

$tv    = $serienLauf->fake->abfragenTv;
$neue  = array_values(array_filter($tv, static fn (array $q): bool => isset($q['first_air_date.gte'])));
$lauf  = array_values(array_filter($tv, static fn (array $q): bool => isset($q['air_date.gte'])));
$start = static function (int $id, int $nr) use ($database): ?string {
    $wert = $database->scalar('SELECT air_date FROM upcoming_series WHERE tmdb_id = ? AND season = ?', [$id, $nr]);

    return $wert === null || $wert === false ? null : (string) $wert;
};

pruefe('Neue Serien nach ihrem ersten Sendetag', $neue !== [], true);
pruefe('Nur Spielserien und Miniserien', $neue[0]['with_type'] ?? null, '4|2');
pruefe('Ohne Seifenopern und Talkshows',
    str_contains((string) ($neue[0]['without_genres'] ?? ''), '10766')
    && str_contains((string) ($neue[0]['without_genres'] ?? ''), '10767'), true);
pruefe('Laufende nur hoch bewertet', [$lauf[0]['vote_average.gte'] ?? null, $lauf[0]['vote_count.gte'] ?? null],
    ['7.5', 200]);
pruefe('Kein Film wird gefragt, wenn Filmtermine aus sind', $serienLauf->fake->abfragen, []);

pruefe('Eine neue Serie steht mit ihrem Start drin', $start(701, 1), $tag('+14 days'), 'nicht im Bestand');
pruefe('Mit deutschem Titel',
    (string) $database->scalar('SELECT title FROM upcoming_series WHERE tmdb_id = 701'), 'Zauberschule');
pruefe('Eine Seifenoper nicht, auch wenn TMDB sie mitschickt', $start(705, 1), null);
pruefe('Ohne deutschen Text keine neue Serie', $start(702, 1), null);
pruefe('Unter der Mindestbeliebtheit keine', $start(703, 1), null);
pruefe('Eine neue Staffel einer laufenden Serie', $start(711, 3), $tag('+30 days'));
pruefe('Specials sind kein Start', $start(711, 0), null);
pruefe('Mitten in der Staffel ist kein Start',
    (int) $database->scalar('SELECT COUNT(*) FROM upcoming_series WHERE tmdb_id = 712'), 0);
pruefe('Was im Bestand ist, steht dort schon',
    (int) $database->scalar('SELECT COUNT(*) FROM upcoming_series WHERE tmdb_id = 713'), 0);
pruefe('Und wird gar nicht erst gefragt', in_array(713, $serienLauf->fake->nachgefragtTv, true), false);
pruefe('Ohne Staffeldatum zählt die erste Folge', $start(714, 3), $tag('+40 days'));
pruefe('Keine Serie wird zweimal gefragt',
    max(array_count_values($serienLauf->fake->nachgefragtTv)), 1);
pruefe('Ein verschobener Start zieht mit', $start(715, 2), $tag('+25 days'));
pruefe('Ein abgesagter verschwindet', $start(716, 2), null);
pruefe('Ein vergangener auch', $start(717, 1), null);
pruefe('Antwortet TMDB nicht, steht das in einer Zeile',
    (int) $database->scalar(
        "SELECT COUNT(*) FROM app_log WHERE channel = 'test' AND level = 'warn'
           AND message LIKE 'TMDB lieferte für 1 Serie keine Termine%'"), 1);

$bilanz = (string) $database->scalar('SELECT message FROM command WHERE id = ?', [$auftrag]);
pruefe('Die Bilanz zählt die Starts', str_contains($bilanz, 'Serien: 3 Starts gemerkt'), true, $bilanz);

// Die Regel im Einzelnen.
$fenster = static fn (array $serie): array => \App\Metadata\Serienstart::staffeln($serie, $tag('-7 days'), $tag('+180 days'));

pruefe('Mehrere Starts im Fenster, nach Datum',
    $fenster(['seasons' => [['season_number' => 3, 'air_date' => $tag('+90 days')],
                            ['season_number' => 2, 'air_date' => $tag('+3 days')]]]),
    [['staffel' => 2, 'termin' => $tag('+3 days')], ['staffel' => 3, 'termin' => $tag('+90 days')]]);
pruefe('Die nächste Folge zählt nur als erste einer Staffel',
    $fenster(['seasons' => [], 'next_episode_to_air' => ['season_number' => 2, 'episode_number' => 5,
                                                         'air_date' => $tag('+3 days')]]), []);
pruefe('Ein Datum nach dem Fenster zählt nicht',
    $fenster(['seasons' => [['season_number' => 2, 'air_date' => $tag('+400 days')]]]), []);

$database->execute('DELETE FROM upcoming_series');
$database->execute('DELETE FROM media_item WHERE id = ?', [$bestandsSerie]);
$config->saveSetting('kalender_filmtermine', '1');

printf("%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);

exit($gescheitert === 0 ? 0 : 1);
