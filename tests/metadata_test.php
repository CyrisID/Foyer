<?php

declare(strict_types=1);

/**
 * Prueft die Metadatenanbindung ohne echten TMDB-Schluessel.
 *
 * Vorbedingung: eine eingerichtete Datenbank mit eingelesenem Bestand.
 * Aufruf:  php tests\metadata_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/doubles/NurGetHttp.php';

// Testdoppel liegen ausserhalb von src/ und werden bei einer Installation mit
// --no-dev nicht mitgeladen. Deshalb hier ausdruecklich einbinden.
require __DIR__ . '/doubles/FakePlexMetadata.php';
require __DIR__ . '/doubles/FakeTmdbHttp.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpClientInterface;
use App\Core\Logger;
use App\Testing\FakePlexMetadata;
use App\Testing\FakeTmdbHttp;
use App\Task\Handler\RefreshMetadataTask;
use App\Task\TaskProgress;

$root = dirname(__DIR__);

if (!is_file($root . '/config/config.php')) {
    exit("Keine Konfiguration gefunden. Erst einrichten.\n");
}

$settings = require $root . '/config/config.php';
date_default_timezone_set($settings['app']['timezone'] ?? 'Europe/Berlin');

$database = new Database($settings['db']);
$config   = new Config($database, $root . '/config/config.php');
$logger   = new Logger($database, 'RefreshMetadata', echoToStdout: true);

/** Setzt das Testdoppel anstelle des echten HTTP-Zugriffs ein. */
final class TestableRefreshMetadataTask extends RefreshMetadataTask
{
    public FakeTmdbHttp $fake;

    protected function httpClient(): HttpClientInterface
    {
        return $this->fake ??= new FakeTmdbHttp();
    }
}

$config->saveSetting('tmdb_api_key', 'test-schluessel');

$dateienVorher = (int) $database->scalar('SELECT COUNT(*) FROM media_file');
$commandId = $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started']);
$task      = new TestableRefreshMetadataTask($database, $config, $logger);

echo str_repeat('=', 78) . "\nERSTER DURCHLAUF\n" . str_repeat('=', 78) . "\n";
$task->run([], new TaskProgress($database, $commandId));

echo "\nBILANZ: " . $database->scalar('SELECT message FROM command WHERE id = ?', [$commandId]) . "\n";
echo 'Anfragen an TMDB: ' . count($task->fake->calls) . "\n";

echo "\n" . str_repeat('-', 78) . "\nEINTRAEGE\n" . str_repeat('-', 78) . "\n";
printf("%-34s %-7s %-6s %-9s %-12s %-6s %s\n", 'TITEL', 'TYP', 'JAHR', 'TMDB', 'STATUS', 'TVDB', 'GENRES');

foreach ($database->all(
    'SELECT title, media_type, year, tmdb_id, tvdb_id, status, genres, certification, network,
            last_info_sync IS NOT NULL AS synced
       FROM media_item ORDER BY media_type, sort_title'
) as $row) {
    $genres = $row['genres'] === null ? '' : implode(', ', json_decode((string) $row['genres'], true));
    printf(
        "%-34s %-7s %-6s %-9s %-12s %-6s %s\n",
        substr((string) $row['title'], 0, 33),
        $row['media_type'],
        $row['year'] ?? '-',
        $row['tmdb_id'] ?? 'ohne',
        $row['status'],
        $row['tvdb_id'] ?? '-',
        substr($genres, 0, 26)
    );
}

echo "\n" . str_repeat('-', 78) . "\nSTAFFELN UND FOLGEN\n" . str_repeat('-', 78) . "\n";

foreach ($database->all(
    "SELECT i.title, g.number, g.title AS gt,
            (SELECT COUNT(*) FROM media_unit u WHERE u.group_id = g.id) AS episodes,
            (SELECT COUNT(*) FROM media_unit u JOIN unit_file uf ON uf.unit_id = u.id
              WHERE u.group_id = g.id) AS have
       FROM media_group g JOIN media_item i ON i.id = g.item_id
   ORDER BY i.title, g.number"
) as $row) {
    printf(
        "  %-24s %-12s %2d Folgen, davon %d vorhanden\n",
        substr((string) $row['title'], 0, 23),
        (string) $row['gt'],
        $row['episodes'],
        $row['have']
    );
}

echo "\n" . str_repeat('-', 78) . "\nPRUEFUNGEN\n" . str_repeat('-', 78) . "\n";

$check = static function (string $label, bool $ok, string $detail = ''): void {
printf("  %-58s %s%s\n", $label, $ok ? 'ok' : 'FEHLGESCHLAGEN', $detail === '' ? '' : "  ($detail)");
};

// 1. Dateien duerfen ihre Verknuepfung nicht verloren haben.
$orphanFiles = (int) $database->scalar(
    'SELECT COUNT(*) FROM media_file f LEFT JOIN unit_file uf ON uf.file_id = f.id WHERE uf.unit_id IS NULL'
);
$check('Keine Datei ohne Folgenverknuepfung', $orphanFiles === 0, "$orphanFiles verwaist");

// 2. Der Bestand muss vollstaendig geblieben sein.
$files = (int) $database->scalar('SELECT COUNT(*) FROM media_file');
$check('Dateibestand unveraendert', $files === $dateienVorher, "$files Dateien, vorher $dateienVorher");

// 3. Serien muessen jetzt mehr Folgen kennen als Dateien vorhanden sind.
$exilant = $database->one(
    "SELECT (SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id WHERE i.title = 'The Exilant') AS units,
            (SELECT COUNT(*) FROM media_file f JOIN media_item i ON i.id = f.item_id WHERE i.title = 'The Exilant') AS files"
);
$check(
    'The Exilant kennt alle Folgen, nicht nur die vorhandenen',
    // Was der Test eigentlich meint: der Abgleich holt die ganze Folgenliste,
    // nicht nur die Folgen mit Datei. «33 und 4» beschrieb eine bestimmte
    // Bibliothek, nicht das Verhalten.
    (int) $exilant['units'] > (int) $exilant['files'] && (int) $exilant['files'] > 0,
    "{$exilant['units']} Folgen, {$exilant['files']} Dateien"
);

// 4. Der vorhandene Bestand muss weiterhin an der richtigen Folge haengen.
$linked = $database->one(
    "SELECT g.number AS season, u.number AS episode, f.relative_path
       FROM media_file f
       JOIN unit_file uf ON uf.file_id = f.id
       JOIN media_unit u ON u.id = uf.unit_id
       JOIN media_group g ON g.id = u.group_id
       JOIN media_item i ON i.id = f.item_id
      WHERE i.title = 'The Exilant' AND f.relative_path LIKE '%S05E01%'"
);
$check(
    'Vorhandene Datei haengt weiter an S05E01',
    $linked !== null && (int) $linked['season'] === 5 && (int) $linked['episode'] === 1,
    $linked === null ? 'nicht gefunden' : "S{$linked['season']}E{$linked['episode']}"
);

// 5. Folgentitel muessen angekommen sein.
$titled = (int) $database->scalar('SELECT COUNT(*) FROM media_unit WHERE title IS NOT NULL');
$check('Folgen haben Titel bekommen', $titled > 0, "$titled Folgen mit Titel");

// 6. Alternativtitel fuer den spaeteren Release-Abgleich.
$aliases = (int) $database->scalar('SELECT COUNT(*) FROM media_alias');
$check('Alternativtitel gespeichert', $aliases > 0, "$aliases Eintraege");

// 7. Ohne sicheren Treffer darf nichts zugeordnet werden.
$nebelkind = $database->one("SELECT tmdb_id, last_info_sync FROM media_item WHERE title = 'Nebelkind'");
$check(
    'Unbekannter Titel bleibt bewusst ohne Zuordnung',
    $nebelkind !== null && $nebelkind['tmdb_id'] === null,
    'Nebelkind'
);

// 8. Zweiter Durchlauf darf nichts doppeln.
echo "\n" . str_repeat('=', 78) . "\nZWEITER DURCHLAUF\n" . str_repeat('=', 78) . "\n";

$before = [
    'items'  => (int) $database->scalar('SELECT COUNT(*) FROM media_item'),
    'groups' => (int) $database->scalar('SELECT COUNT(*) FROM media_group'),
    'units'  => (int) $database->scalar('SELECT COUNT(*) FROM media_unit'),
    'files'  => (int) $database->scalar('SELECT COUNT(*) FROM media_file'),
    'links'  => (int) $database->scalar('SELECT COUNT(*) FROM unit_file'),
    'alias'  => (int) $database->scalar('SELECT COUNT(*) FROM media_alias'),
];

// Alle Eintraege wieder als veraltet markieren, sonst passiert nichts.
$database->execute('UPDATE media_item SET last_info_sync = DATE_SUB(NOW(), INTERVAL 5 DAY)');

$secondId = $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started']);
$second   = new TestableRefreshMetadataTask($database, $config, new Logger($database, 'RefreshMetadata', false));
$second->run([], new TaskProgress($database, $secondId));

$after = [
    'items'  => (int) $database->scalar('SELECT COUNT(*) FROM media_item'),
    'groups' => (int) $database->scalar('SELECT COUNT(*) FROM media_group'),
    'units'  => (int) $database->scalar('SELECT COUNT(*) FROM media_unit'),
    'files'  => (int) $database->scalar('SELECT COUNT(*) FROM media_file'),
    'links'  => (int) $database->scalar('SELECT COUNT(*) FROM unit_file'),
    'alias'  => (int) $database->scalar('SELECT COUNT(*) FROM media_alias'),
];

echo 'vorher:  ' . json_encode($before) . "\n";
echo 'nachher: ' . json_encode($after) . "\n";
$check('Zweiter Durchlauf aendert nichts', $before === $after);

// --- 8  Rueckfall auf die zweite Quelle -------------------------------------

echo "\n== 8  Was die erste Quelle nicht kennt\n";

// Der Fall aus der Praxis: Plex kennt nur, was in der eigenen Bibliothek
// steht. Ein gerade entdeckter Titel steht dort nicht — TMDB kennt ihn.
$config->saveSetting('metadata_provider_movie', 'plex');
$config->saveSetting('metadata_fallback_movie', 'tmdb');
$config->saveSetting('plex_enabled', '1');
$config->saveSetting('plex_host', 'plex.test');
$config->saveSetting('plex_token', 'geheim');
$config->saveSetting('tmdb_api_key', 'test');

$profilId = (int) $database->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');
$parser   = new \App\Parser\ReleaseParser();

$database->execute("DELETE FROM media_item WHERE title = 'A Perfect Detour' AND year = 2009 AND path IS NULL");

$neuId = $database->insert('media_item', [
    'media_type' => 'movie', 'title' => 'A Perfect Detour',
    'sort_title' => 'a perfect detour',
    'clean_title' => $parser->normaliseForMatching('A Perfect Detour'),
    'year' => 2009, 'quality_profile_id' => $profilId, 'monitored' => 1,
]);
$database->insert('media_unit', ['item_id' => $neuId, 'monitored' => 1]);

/** Plex schweigt, TMDB antwortet. */
final class LeeresPlexVollesTmdb extends \App\Testing\NurGetHttp
{
    private FakeTmdbHttp $tmdb;

    public function __construct()
    {
        $this->tmdb = new FakeTmdbHttp();
    }

    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        // Alles, was an Plex geht, kommt leer zurueck.
        if (str_contains($url, 'plex')) {
            return new \App\Core\HttpResponse(200, '{"MediaContainer":{"size":0}}', 'application/json');
        }

        return $this->tmdb->get($url, $query, $headers);
    }
}

final class RueckfallAufgabe extends RefreshMetadataTask
{
    protected function httpClient(): \App\Core\HttpClientInterface
    {
        return new LeeresPlexVollesTmdb();
    }
}

$auftrag = $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started']);
(new RueckfallAufgabe($database, $config, new Logger($database, 'test', false)))
    ->run(['item_id' => $neuId], new TaskProgress($database, $auftrag));

$zugeordnet = $database->one('SELECT metadata_source, metadata_id, tmdb_id FROM media_item WHERE id = ?', [$neuId]);

$check('Die zweite Quelle hat zugeordnet',
    (string) ($zugeordnet['metadata_source'] ?? '') === 'tmdb',
    (string) ($zugeordnet['metadata_source'] ?? 'gar nicht'));
$check('Mit der richtigen Nummer', (int) ($zugeordnet['tmdb_id'] ?? 0) === 22582,
    (string) ($zugeordnet['tmdb_id'] ?? '—'));

// Ohne Rueckfall bliebe derselbe Eintrag ohne Metadaten.
$config->saveSetting('metadata_fallback_movie', '');
$database->execute('UPDATE media_item SET metadata_source = NULL, metadata_id = NULL, tmdb_id = NULL WHERE id = ?', [$neuId]);

$auftrag = $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started']);
(new RueckfallAufgabe($database, $config, new Logger($database, 'test', false)))
    ->run(['item_id' => $neuId], new TaskProgress($database, $auftrag));

$check('Ohne Rückfall bleibt er ohne Zuordnung',
    $database->scalar('SELECT metadata_source FROM media_item WHERE id = ?', [$neuId]) === null,
    'so war es vorher immer');

$database->execute('DELETE FROM media_item WHERE id = ?', [$neuId]);
$config->saveSetting('metadata_provider_movie', 'tmdb');

echo "\n== 9  Besetzung und Bewertung\n";

// Beides kommt im selben TMDB-Abruf mit, in dem ohnehin external_ids und
// release_dates mitgeholt werden — ein zusaetzlicher Aufruf ist nicht noetig.
$mitLeuten = $database->one(
    'SELECT title, people, ratings FROM media_item WHERE people IS NOT NULL ORDER BY id LIMIT 1'
);

$check('Die Besetzung wird gespeichert', $mitLeuten !== null,
    $mitLeuten === null ? 'keine' : (string) $mitLeuten['title']);

if ($mitLeuten !== null) {
    $leute = json_decode((string) $mitLeuten['people'], true);

    // Zehn reichen: eine Detailseite ist kein Abspann. Das Doppel liefert elf.
    $check('Höchstens zehn Darsteller', count($leute['cast'] ?? []) === 10,
        (string) count($leute['cast'] ?? []));
    $check('Mit Name und Rolle',
        ($leute['cast'][0]['name'] ?? '') !== '' && ($leute['cast'][0]['rolle'] ?? '') !== '');
    $check('In der Reihenfolge des Abspanns',
        ($leute['cast'][0]['name'] ?? '') === 'Erste Hauptrolle');

    // Von der Mannschaft nur, wer den Ton angibt.
    $aufgaben = array_column($leute['crew'] ?? [], 'aufgabe');
    $check('Regie und Drehbuch werden übernommen',
        in_array('Director', $aufgaben, true) && in_array('Screenplay', $aufgaben, true));
    $check('Der Beleuchter nicht', !in_array('Gaffer', $aufgaben, true),
        implode(', ', $aufgaben));

    $wertung = json_decode((string) $mitLeuten['ratings'], true);
    $check('Die Bewertung steht bereit',
        ($wertung['tmdb']['value'] ?? 0) > 0 && ($wertung['tmdb']['votes'] ?? 0) > 0,
        sprintf('%s bei %s Stimmen',
            $wertung['tmdb']['value'] ?? '—', $wertung['tmdb']['votes'] ?? '—'));
}

echo "\n== 10 Wen der Abgleich anfasst\n";

// Bis 0.41 entschied das allein das Alter: was in den letzten 24 Stunden
// abgeglichen wurde, blieb liegen. Damit liess sich kein neues Feld ausrollen
// — «Metadaten auffrischen» meldete «0 aufgefrischt» und niemand erfuhr,
// warum die frisch eingebaute Besetzung fehlte.
$offenMeta = static fn (): int => (int) $database->scalar(
    'SELECT COUNT(*) FROM media_item
      WHERE last_info_sync IS NULL
         OR last_info_sync < DATE_SUB(NOW(), INTERVAL 24 HOUR)
         OR metadata_version < ?',
    [\App\Task\Handler\RefreshMetadataTask::STAND]
);

$gesamtItems = (int) $database->scalar('SELECT COUNT(*) FROM media_item');

$database->execute('UPDATE media_item SET last_info_sync = NOW(), metadata_version = ?',
    [\App\Task\Handler\RefreshMetadataTask::STAND]);
$check('Frisch abgeglichen und aktueller Stand: nichts zu tun', $offenMeta() === 0);

// Der Kern: der Stand sticht das Alter.
$database->execute('UPDATE media_item SET last_info_sync = NOW(), metadata_version = ?',
    [\App\Task\Handler\RefreshMetadataTask::STAND - 1]);
$check('Alter Stand wird trotz frischem Abgleich geholt', $offenMeta() === $gesamtItems,
    sprintf('%d von %d', $offenMeta(), $gesamtItems));

// Und das Alter sticht weiterhin, wenn der Stand passt.
$database->execute('UPDATE media_item SET last_info_sync = DATE_SUB(NOW(), INTERVAL 30 HOUR), metadata_version = ?',
    [\App\Task\Handler\RefreshMetadataTask::STAND]);
$check('Alte Abgleiche werden weiterhin geholt', $offenMeta() === $gesamtItems);

$database->execute('UPDATE media_item SET last_info_sync = NOW(), metadata_version = ?',
    [\App\Task\Handler\RefreshMetadataTask::STAND]);

echo "\n== 11 Aufgefrischt wird bei der eigenen Quelle\n";

// Der Fehler, den das hier festhaelt: refreshItem nahm die *eingestellte*
// Erstquelle statt der, mit der der Eintrag zugeordnet wurde. Solange beide
// uebereinstimmten, fiel das nicht auf. Wer die Erstquelle wechselt oder einen
// Rueckfall einrichtet, schickt danach eine Plex-Kennung an TMDB — «kennt den
// Eintrag nicht», und der Eintrag bleibt fuer immer unaufgefrischt.
final class BeideQuellen extends \App\Testing\NurGetHttp
{
    private FakePlexMetadata $plex;
    private FakeTmdbHttp $tmdb;

    public function __construct()
    {
        $this->plex = new FakePlexMetadata();
        $this->tmdb = new FakeTmdbHttp();
    }

    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        return str_contains($url, 'plex')
            ? $this->plex->get($url, $query, $headers)
            : $this->tmdb->get($url, $query, $headers);
    }
}

final class AbgleichMitBeiden extends RefreshMetadataTask
{
    protected function httpClient(): \App\Core\HttpClientInterface
    {
        return new BeideQuellen();
    }
}

$plexId = (int) $database->scalar("SELECT id FROM media_item WHERE media_type = 'movie' ORDER BY id LIMIT 1");

$database->execute(
    'UPDATE media_item SET metadata_source = ?, metadata_id = ?, people = NULL, metadata_version = 0 WHERE id = ?',
    ['plex', 's:101', $plexId]
);

$config->saveSetting('plex_enabled', '1');
$config->saveSetting('plex_host', 'plex.test');
$config->saveSetting('plex_token', 'geheim');
$config->saveSetting('tmdb_api_key', 'test');
// Erstquelle ist TMDB, der Eintrag stammt aber von Plex.
$config->saveSetting('metadata_provider_movie', 'tmdb');
$config->saveSetting('metadata_fallback_movie', 'plex');

$auftrag = $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started']);
(new AbgleichMitBeiden($database, $config, new Logger($database, 'test', false)))
    ->run(['item_id' => $plexId], new TaskProgress($database, $auftrag));

$danach = $database->one('SELECT metadata_source, people, metadata_version FROM media_item WHERE id = ?', [$plexId]);

$check('Die Quelle des Eintrags bleibt erhalten',
    (string) ($danach['metadata_source'] ?? '') === 'plex',
    (string) ($danach['metadata_source'] ?? 'keine'));
$check('Und sie liefert die Besetzung',
    count((json_decode((string) ($danach['people'] ?? ''), true)['cast'] ?? [])) > 0);
$check('Der Stand wird mitgeschrieben',
    (int) ($danach['metadata_version'] ?? 0) === RefreshMetadataTask::STAND);

$config->saveSetting('metadata_provider_movie', 'tmdb');
$config->saveSetting('metadata_fallback_movie', '');

echo "\n== 12 Die IMDb-Bewertung kommt von OMDb dazu\n";

// Weder TMDB noch Plex liefern sie: TMDB hat seine eigene, Plex nennt Kritik
// und Publikum. OMDb kennt sie, und die Anbindung gibt es ohnehin — sie wurde
// bisher nur benutzt, wenn OMDb *die* Quelle eines Eintrags war.
final class TmdbUndOmdb extends \App\Testing\NurGetHttp
{
    /** @var list<string> */
    public array $gesehen = [];

    private FakeTmdbHttp $tmdb;

    public function __construct()
    {
        $this->tmdb = new FakeTmdbHttp();
    }

    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        $this->gesehen[] = $url;

        if (str_contains($url, 'omdbapi')) {
            return new \App\Core\HttpResponse(200, (string) json_encode([
                'Response' => 'True', 'Type' => 'movie', 'Title' => 'Dorn: Part Two',
                'Year' => '2024', 'imdbID' => 'tt15239678',
                'imdbRating' => '8.5', 'imdbVotes' => '612,345',
            ]), 'application/json');
        }

        return $this->tmdb->get($url, $query, $headers);
    }
}

final class AbgleichMitOmdb extends RefreshMetadataTask
{
    public TmdbUndOmdb $http;

    protected function httpClient(): \App\Core\HttpClientInterface
    {
        return $this->http ??= new TmdbUndOmdb();
    }
}

$config->saveSetting('tmdb_api_key', 'test');
$config->saveSetting('metadata_provider_movie', 'tmdb');
$config->saveSetting('metadata_fallback_movie', '');

$imdbId = (int) $database->scalar('SELECT id FROM media_item WHERE tmdb_id = 693134 LIMIT 1');

// Abschnitt 11 hat den Eintrag auf Plex umgestellt. Hier soll er wieder ueber
// TMDB laufen — sonst fragt der Abgleich eine Quelle, die dieses Doppel gar
// nicht bedient, und das sieht nach einem Fehler aus, der keiner ist.
$database->execute(
    "UPDATE media_item SET metadata_source = 'tmdb', metadata_id = '693134',
            imdb_id = 'tt15239678' WHERE id = ?",
    [$imdbId]
);

// Ohne Schlüssel darf gar nichts passieren.
$config->saveSetting('omdb_api_key', '');
$database->execute('UPDATE media_item SET ratings = NULL, metadata_version = 0 WHERE id = ?', [$imdbId]);

$ohne = new AbgleichMitOmdb($database, $config, new Logger($database, 'test', false));
$auftrag = $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started']);
$ohne->run(['item_id' => $imdbId], new TaskProgress($database, $auftrag));

$check('Ohne OMDb-Schlüssel wird OMDb nicht befragt',
    array_filter($ohne->http->gesehen, static fn (string $u): bool => str_contains($u, 'omdbapi')) === []);
$check('Und die übrigen Bewertungen bleiben',
    isset(json_decode((string) $database->scalar('SELECT ratings FROM media_item WHERE id = ?', [$imdbId]), true)['tmdb']));

// Mit Schlüssel kommt sie dazu — neben der von TMDB, nicht statt ihrer.
$config->saveSetting('omdb_api_key', 'omdbtest');
$database->execute('UPDATE media_item SET ratings = NULL, metadata_version = 0 WHERE id = ?', [$imdbId]);

$mit = new AbgleichMitOmdb($database, $config, new Logger($database, 'test', false));
$auftrag = $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started']);
$mit->run(['item_id' => $imdbId], new TaskProgress($database, $auftrag));

$wertungen = json_decode((string) $database->scalar('SELECT ratings FROM media_item WHERE id = ?', [$imdbId]), true);

$check('Mit Schlüssel wird OMDb befragt',
    array_filter($mit->http->gesehen, static fn (string $u): bool => str_contains($u, 'omdbapi')) !== []);
$check('Die IMDb-Bewertung wird gespeichert',
    ($wertungen['imdb']['value'] ?? 0) === 8.5, (string) ($wertungen['imdb']['value'] ?? '—'));
$check('Mit ihrer Stimmenzahl',
    ($wertungen['imdb']['votes'] ?? 0) === 612345);
// Beigabe, kein Ersatz.
$check('Die Bewertung der Quelle bleibt daneben stehen',
    ($wertungen['tmdb']['value'] ?? 0) > 0);

$config->saveSetting('omdb_api_key', '');

// --- Serie aus Plex: fehlende Folgen muessen auftauchen ----------------------
// Plex kennt nur vorhandene Folgen. Steht eine Serie auf Plex, zeigte die
// Staffelauswahl die Staffeln von TMDB, aber «Aufnehmen» fand keine
// fehlenden Folgen zum Ueberwachen, und es geschah nichts. Mit TMDB als erster
// Quelle fuer Serien wechselt so ein Eintrag jetzt dorthin.
echo "\n== Serie aus Plex, Staffeln nachholen\n";
$config->saveSetting('metadata_provider_series', 'tmdb');
$serie = $database->one("SELECT id FROM media_item WHERE media_type = 'series' AND tmdb_id = 87108");
$sid   = (int) $serie['id'];
$database->execute("UPDATE media_item SET metadata_source = 'plex', metadata_id = 's:77' WHERE id = ?", [$sid]);
$database->execute(
    'DELETE u FROM media_unit u WHERE u.item_id = ? AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)',
    [$sid]
);
$mitDatei = (int) $database->scalar('SELECT COUNT(*) FROM media_unit WHERE item_id = ?', [$sid]);
$fehlend  = array_map(
    static fn (int $n): string => '1:' . $n,
    array_values(array_diff(range(1, 5), array_map('intval', array_column($database->all(
        'SELECT u.number FROM media_unit u WHERE u.item_id = ?', [$sid]
    ), 'number'))))
);
$auftrag = new TestableRefreshMetadataTask($database, $config, new Logger($database, 'RefreshMetadata', false));
$auftrag->run(['item_id' => $sid, 'ueberwache' => $fehlend],
    new TaskProgress($database, $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started'])));
$nachher = $database->one('SELECT metadata_source, metadata_id FROM media_item WHERE id = ?', [$sid]);
$check('Die Serie kommt jetzt von TMDB', $nachher['metadata_source'] === 'tmdb' && $nachher['metadata_id'] === '87108',
    json_encode($nachher));
$check('Alle Folgen sind da, nicht nur die vorhandenen',
    (int) $database->scalar('SELECT COUNT(*) FROM media_unit WHERE item_id = ?', [$sid]) === 5, "vorher $mitDatei");
$check('Die ausgewählten fehlenden Folgen werden überwacht',
    (int) $database->scalar(
        'SELECT COUNT(*) FROM media_unit u WHERE u.item_id = ? AND u.monitored = 1
            AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)', [$sid]) === count($fehlend));
$check('Die Dateien der vorhandenen Folgen bleiben verknüpft',
    (int) $database->scalar('SELECT COUNT(*) FROM unit_file uf JOIN media_unit u ON u.id = uf.unit_id WHERE u.item_id = ?', [$sid])
    >= $mitDatei);
$check('Nicht Gewähltes kommt nicht von selbst auf die Suchliste',
    (int) $database->scalar(
        'SELECT COUNT(*) FROM media_unit u WHERE u.item_id = ? AND u.monitored = 1
            AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)', [$sid]) === count($fehlend));

// Ohne Auswahl, wie beim planmaessigen Lauf: umziehen ja, aber nichts wollen.
$database->execute("UPDATE media_item SET metadata_source = 'plex', metadata_id = 's:77' WHERE id = ?", [$sid]);
$database->execute(
    'DELETE u FROM media_unit u WHERE u.item_id = ? AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)',
    [$sid]
);
$auftrag->run(['item_id' => $sid],
    new TaskProgress($database, $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started'])));
$check('Planmäßiger Lauf: Umzug ohne Suchflut, fehlende Folgen nicht gewollt',
    (int) $database->scalar(
        'SELECT COUNT(*) FROM media_unit u WHERE u.item_id = ? AND u.monitored = 1
            AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)', [$sid]) === 0
    && (int) $database->scalar('SELECT COUNT(*) FROM media_unit WHERE item_id = ?', [$sid]) === 5);


// --- Titel aus Releasenamen -------------------------------------------------
// Was «Entdecken» aufnimmt, heisst wie der Releasename: «Selbst ist der Koch -
// The Recipe», «Ploetzlich Professor 2». Verlangt war bisher ein genau
// gleicher Titel; TMDB fand die Filme zwar oder gar nicht, zugeordnet wurde
// nichts. Ohne Zuordnung keine Beschreibung und kein Poster.
echo "\n== Titel aus Releasenamen\n";
$config->saveSetting('metadata_provider_movie', 'tmdb');
$config->saveSetting('metadata_fallback_movie', '');
$profilId = (int) $database->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');
$zuordnen = static function (string $titel, ?int $jahr, array $mehr = []) use ($database, $config, $profilId): array {
    $parser = new \App\Parser\ReleaseParser();
    $id = $database->insert('media_item', [
        'media_type' => 'movie', 'title' => $titel, 'sort_title' => mb_strtolower($titel),
        'clean_title' => $parser->normaliseForMatching($titel), 'year' => $jahr,
        'quality_profile_id' => $profilId, 'monitored' => 1,
    ] + $mehr);
    $database->insert('media_unit', ['item_id' => $id, 'monitored' => 1]);
    $lauf = new TestableRefreshMetadataTask($database, $config, new Logger($database, 'RefreshMetadata', false));
    $lauf->run(['item_id' => $id], new TaskProgress($database, $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started'])));
    $zeile = $database->one('SELECT * FROM media_item WHERE id = ?', [$id]);
    $zeile['alias'] = (string) $database->scalar('SELECT GROUP_CONCAT(clean_title) FROM media_alias WHERE item_id = ? AND source = ?', [$id, 'scan']);
    $zeile['anfragen'] = $lauf->fake->calls;
    $database->execute('DELETE FROM media_item WHERE id = ?', [$id]);

    return $zeile;
};

$z = $zuordnen('Selbst ist der Koch - The Recipe', 2009);
$check('«Deutscher Titel - Originaltitel» wird zugeordnet', (int) $z['tmdb_id'] === 18240, (string) $z['tmdb_id']);
$check('… mit Poster und deutschem Titel', $z['images'] !== null && $z['title'] === 'Selbst ist der Koch', $z['title']);
$check('… und der alte Name bleibt als Alias', $z['alias'] === 'selbstistderkochtherecipe', $z['alias']);
$z = $zuordnen('Der Wolkenfischer - Cloudburst', 2007);
$check('Auch mit Artikel vorne («Der Wolkenfischer - Cloudburst»)', (int) $z['tmdb_id'] === 2270, (string) $z['tmdb_id']);
$z = $zuordnen('Ploetzlich Professor 2', 2004);
$check('Umschrift «oe» findet «Plötzlich Professor 2»', (int) $z['tmdb_id'] === 11130, (string) $z['tmdb_id']);
$check('… über die Suche ohne Umschrift', in_array('/search/movie', $z['anfragen'], true));
$z = $zuordnen('Professorentausch Wieder vertauscht', 2020);
$check('Fehlende Nummer im Releasenamen («… 2 - Wieder vertauscht»)', (int) $z['tmdb_id'] === 643882, (string) $z['tmdb_id']);

// Die Grenzen: lieber keine Zuordnung als eine falsche.
$z = $zuordnen('Cloudburst - Ein ganz anderer Film', 2007);
$check('Nur ein Teil passt: bleibt ohne Zuordnung', $z['tmdb_id'] === null && $z['metadata_id'] === null);
$z = $zuordnen('Professorentausch Wieder vertauscht', 2018);
$check('Ohne Nummer, aber anderes Jahr: bleibt ohne Zuordnung', $z['tmdb_id'] === null);
$z = $zuordnen('Cloudburst', 2007);
$check('Genau gleicher Titel wie bisher (Originaltitel)', (int) $z['tmdb_id'] === 2270, (string) $z['tmdb_id']);

// Kennungen vom Indexer: der Titel ist dann gleichgueltig.
$z = $zuordnen('Voellig.Unpassender.Releasetitel', 1999, ['tmdb_id' => 603]);
$check('TMDB-Kennung vom Indexer ordnet unmittelbar zu', $z['metadata_id'] === '603' && $z['title'] === 'Mantel', (string) $z['title']);
$z = $zuordnen('Auch.Unpassend', 2004, ['imdb_id' => 'tt0368933']);
$check('IMDb-Kennung vom Indexer, aufgelöst über TMDB', (int) $z['tmdb_id'] === 11130, (string) $z['tmdb_id']);
$check('… ohne Suche nach dem Titel', !in_array('/search/movie', $z['anfragen'], true), implode(',', $z['anfragen']));
$z = $zuordnen('Innenhof', 1990, ['imdb_id' => 'tt1375666']);
$check('Kennung mit falschem Jahr wird nicht übernommen', $z['tmdb_id'] === null, (string) $z['tmdb_id']);

// --- Die TMDB-Nummer folgt der Zuordnung ------------------------------------
//
// Bis 0.8.10 schrieb das Auffrischen die TMDB-Nummer nie, nur das erste
// Zuordnen. Nach «Zuordnen» von Hand blieb sie leer (produktiv bei drei
// Filmen) oder zeigte auf den alten Titel, und die Suche fragte den Indexer
// mit der falschen tmdbid.
echo "\n== Die TMDB-Nummer folgt der Zuordnung\n";

$auffrischen = static function (array $werte) use ($database, $config, $profilId): array {
    $parser = new \App\Parser\ReleaseParser();
    $id = $database->insert('media_item', [
        'media_type' => 'movie', 'title' => $werte['title'], 'sort_title' => mb_strtolower($werte['title']),
        'clean_title' => $parser->normaliseForMatching($werte['title']), 'year' => $werte['year'] ?? null,
        'quality_profile_id' => $profilId, 'monitored' => 1,
    ] + array_diff_key($werte, ['title' => true, 'year' => true]));
    $database->insert('media_unit', ['item_id' => $id, 'monitored' => 1]);
    $lauf = new TestableRefreshMetadataTask($database, $config, new Logger($database, 'RefreshMetadata', false));
    $lauf->run(['item_id' => $id], new TaskProgress($database, $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started'])));

    return $database->one('SELECT * FROM media_item WHERE id = ?', [$id]);
};

$z = $auffrischen(['title' => 'Der Wolkenfischer', 'year' => 2007, 'metadata_source' => 'tmdb', 'metadata_id' => '2270']);
$check('Leere TMDB-Nummer wird beim Auffrischen nachgetragen', (int) $z['tmdb_id'] === 2270, (string) $z['tmdb_id']);
$database->execute('DELETE FROM media_item WHERE id = ?', [$z['id']]);

$z = $auffrischen(['title' => 'Selbst ist der Koch', 'year' => 2009, 'metadata_source' => 'tmdb',
                   'metadata_id' => '18240', 'tmdb_id' => 2270]);
$check('Eine veraltete wird ersetzt', (int) $z['tmdb_id'] === 18240, (string) $z['tmdb_id']);

// Schon vergeben: nicht doppelt eintragen, aber auch nicht den ganzen Abgleich
// scheitern lassen — vorher brach er an «Duplicate entry» ab, bei jedem Lauf.
$zwilling = $auffrischen(['title' => 'Selbst ist der Koch', 'year' => 2009, 'metadata_source' => 'tmdb', 'metadata_id' => '18240']);
$check('Eine vergebene Nummer wird nicht doppelt eingetragen', $zwilling['tmdb_id'] === null, (string) $zwilling['tmdb_id']);
$check('Der Abgleich gelingt trotzdem', $zwilling['last_info_sync'] !== null);
$check('Und sagt, warum',
    (int) $database->scalar("SELECT COUNT(*) FROM app_log WHERE level = 'warn' AND message LIKE ?",
        ['%Die TMDB-Nummer 18240 führt schon%']) >= 1);
$database->execute('DELETE FROM media_item WHERE id IN (?, ?)', [$z['id'], $zwilling['id']]);

// Was die Quelle nicht kennt, bleibt stehen: TMDB nennt zu Filmen keine
// TVDB-Nummer, und eine IMDb-Nummer vom Indexer ist nicht falsch, nur weil
// die Quelle schweigt.
$z = $auffrischen(['title' => 'Innenhof', 'year' => 2010, 'metadata_source' => 'tmdb', 'metadata_id' => '27205',
                   'tvdb_id' => 4711]);
$check('Eine Nummer, die die Quelle nicht kennt, bleibt', (int) $z['tvdb_id'] === 4711, (string) $z['tvdb_id']);
$check('Und die IMDb-Nummer der Quelle kommt dazu', (string) $z['imdb_id'] !== '', (string) $z['imdb_id']);
$database->execute('DELETE FROM media_item WHERE id = ?', [$z['id']]);

// --- 14 Filmtermin und Staffelauswahl ------------------------------------------
echo "\n== 14 Filmtermin und Staffelauswahl\n";

// Aus Antrag und Merkliste kommt ein Film ohne Datum, und ohne Datum gilt er
// als erschienen: gesucht wurde bei jedem Lauf, auch lange vor dem Start.
$z = $auffrischen(['title' => 'Innenhof', 'year' => 2010, 'metadata_source' => 'tmdb', 'metadata_id' => '27205']);
$check('Ein Film ohne Termin bekommt das Erscheinungsdatum',
    (string) $database->scalar('SELECT air_date FROM media_unit WHERE item_id = ?', [$z['id']]) === '2010-07-15');
$database->execute('UPDATE media_unit SET air_date = ? WHERE item_id = ?', ['2031-05-01', $z['id']]);
(new TestableRefreshMetadataTask($database, $config, new Logger($database, 'RefreshMetadata', false)))
    ->run(['item_id' => (int) $z['id']], new TaskProgress($database, $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started'])));
$check('Ein vorhandenes Datum bleibt (der deutsche Termin aus dem Kalender)',
    (string) $database->scalar('SELECT air_date FROM media_unit WHERE item_id = ?', [$z['id']]) === '2031-05-01');
$database->execute('DELETE FROM media_item WHERE id = ?', [$z['id']]);

/** TMDB, bei dem eine Staffel nicht abrufbar ist. */
final class StaffelZweiKaputt implements \App\Core\HttpClientInterface
{
    private FakeTmdbHttp $tmdb;

    public function __construct()
    {
        $this->tmdb = new FakeTmdbHttp();
    }

    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        if (str_contains($url, '/tv/70523/season/2')) {
            return new \App\Core\HttpResponse(500, '{}', 'application/json');
        }

        return $this->tmdb->get($url, $query, $headers);
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): \App\Core\HttpResponse
    {
        return $this->tmdb->postForm($url, $query, $fields, $headers);
    }

    public function postJson(string $url, array $payload, array $headers = []): \App\Core\HttpResponse
    {
        return $this->tmdb->postJson($url, $payload, $headers);
    }
}

final class AuswahlMitFehler extends RefreshMetadataTask
{
    protected function httpClient(): \App\Core\HttpClientInterface
    {
        return new StaffelZweiKaputt();
    }
}

/** TMDB, das die Serie nicht (mehr) kennt. */
final class TmdbKenntSieNicht implements \App\Core\HttpClientInterface
{
    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        return new \App\Core\HttpResponse(404, '{"status_code":34}', 'application/json');
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): \App\Core\HttpResponse
    {
        return new \App\Core\HttpResponse(404, '{}', 'application/json');
    }

    public function postJson(string $url, array $payload, array $headers = []): \App\Core\HttpResponse
    {
        return new \App\Core\HttpResponse(404, '{}', 'application/json');
    }
}

final class AuswahlUnbekannt extends RefreshMetadataTask
{
    protected function httpClient(): \App\Core\HttpClientInterface
    {
        return new TmdbKenntSieNicht();
    }
}

$serie = $database->insert('media_item', ['media_type' => 'series', 'title' => 'Auswahlprobe',
    'sort_title' => 'auswahlprobe', 'clean_title' => 'auswahlprobe', 'year' => 2017,
    'quality_profile_id' => $profilId, 'monitored' => 1, 'metadata_source' => 'tmdb', 'metadata_id' => '70523']);
$ueberwacht = static fn (): array => array_column($database->all(
    "SELECT CONCAT(g.number, ':', u.number) AS k FROM media_unit u JOIN media_group g ON g.id = u.group_id
      WHERE u.item_id = ? AND u.monitored = 1 ORDER BY g.number, u.number", [$serie]), 'k');
$database->execute("DELETE FROM command WHERE name = 'RefreshMetadata'");

// Scheitert der Auftrag mit der Auswahl, ging sie bisher verloren: der Auftrag
// galt als erledigt, und eine Folgenliste, die ein Auftrag ohne Auswahl
// vorher angelegt hatte, blieb komplett überwacht.
(new AuswahlMitFehler($database, $config, new Logger($database, 'RefreshMetadata', false)))
    ->run(['item_id' => $serie, 'ueberwache' => ['1:2', '1:3']],
        new TaskProgress($database, $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started'])));
$wiederholung = $database->one(
    "SELECT body, queued_at > NOW() AS spaeter FROM command WHERE name = 'RefreshMetadata' AND status = 'queued'");
$check('Nach einem Fehlschlag ist nichts überwacht', $ueberwacht() === [], implode(',', $ueberwacht()));
$check('Die Auswahl wird später wiederholt', $wiederholung !== null && (int) $wiederholung['spaeter'] === 1);
$check('Mit Auswahl und Zähler', ($w = json_decode((string) ($wiederholung['body'] ?? ''), true)) !== null
    && ($w['ueberwache'] ?? null) === ['1:2', '1:3'] && ($w['versuch'] ?? null) === 1);
// Bis 0.8.12 zehn Minuten, auch wenn TMDB nach Sekunden wieder antwortete.
$abstand = (int) $database->scalar(
    "SELECT TIMESTAMPDIFF(SECOND, NOW(), queued_at) FROM command WHERE name = 'RefreshMetadata' AND status = 'queued'");
$check('Der erste neue Versuch schon nach einer Minute', $abstand > 0 && $abstand <= 70, (string) $abstand);

// Gelingt der Abgleich, gilt genau die Auswahl, auch für Folgen, die erst
// dieser Lauf anlegt.
$database->execute("DELETE FROM command WHERE name IN ('RefreshMetadata', 'SearchWanted')");
(new TestableRefreshMetadataTask($database, $config, new Logger($database, 'RefreshMetadata', false)))
    ->run(['item_id' => $serie, 'ueberwache' => ['1:2', '1:3'], 'versuch' => 1],
        new TaskProgress($database, $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started'])));
$check('Dann ist genau die Auswahl überwacht', $ueberwacht() === ['1:2', '1:3'], implode(',', $ueberwacht()));
$check('Und es wird gesucht', (int) $database->scalar(
    "SELECT COUNT(*) FROM command WHERE name = 'SearchWanted' AND status = 'queued'") === 1);

// Ganze Staffeln, wie die Plex-Merkliste sie schickt: «1:*» und «neueste:*».
$auswahlLauf = static function (array $auswahl) use ($database, $config, $serie): void {
    (new TestableRefreshMetadataTask($database, $config, new Logger($database, 'RefreshMetadata', false)))
        ->run(['item_id' => $serie, 'ueberwache' => $auswahl],
            new TaskProgress($database, $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started'])));
};
$auswahlLauf(['1:*']);
$check('«1:*» überwacht die ganze erste Staffel',
    $ueberwacht() === array_map(static fn (int $n): string => "1:$n", range(1, 10)), implode(',', $ueberwacht()));
$auswahlLauf(['neueste:*']);
$check('«neueste:*» die jüngste, ohne die Extras',
    $ueberwacht() === array_map(static fn (int $n): string => "2:$n", range(1, 8)), implode(',', $ueberwacht()));

// Kennt die Quelle den Eintrag nicht, aendert Warten nichts.
$database->execute("DELETE FROM command WHERE name IN ('RefreshMetadata', 'SearchWanted')");
(new AuswahlUnbekannt($database, $config, new Logger($database, 'RefreshMetadata', false)))
    ->run(['item_id' => $serie, 'ueberwache' => ['1:2']],
        new TaskProgress($database, $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started'])));
$check('Eine unbekannte Kennung wird nicht wiederholt', (int) $database->scalar(
    "SELECT COUNT(*) FROM command WHERE name = 'RefreshMetadata' AND status = 'queued'") === 0);
$check('Sondern gesagt, was zu tun ist', (int) $database->scalar(
    "SELECT COUNT(*) FROM app_log WHERE level = 'error' AND message LIKE ?",
    ['%kennt diesen Eintrag nicht%Zuordnen%']) === 1);

// Nach sechs Versuchen ist Schluss, mit einer Zeile, die sagt, was zu tun ist.
$database->execute("DELETE FROM command WHERE name IN ('RefreshMetadata', 'SearchWanted')");
(new AuswahlMitFehler($database, $config, new Logger($database, 'RefreshMetadata', false)))
    ->run(['item_id' => $serie, 'ueberwache' => ['1:2'], 'versuch' => 6],
        new TaskProgress($database, $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started'])));
$check('Nach sechs Versuchen keine weitere Wiederholung', (int) $database->scalar(
    "SELECT COUNT(*) FROM command WHERE name = 'RefreshMetadata' AND status = 'queued'") === 0);
$check('Sondern ein Hinweis auf «Staffeln ändern»', (int) $database->scalar(
    "SELECT COUNT(*) FROM app_log WHERE level = 'error' AND message LIKE ?",
    ['%Staffelauswahl liess sich nach 6 Versuchen%Staffeln ändern%']) === 1);
$database->execute("DELETE FROM app_log WHERE message LIKE '%Staffelauswahl%'");
$database->execute('DELETE FROM media_item WHERE id = ?', [$serie]);
$database->execute("DELETE FROM command WHERE name IN ('RefreshMetadata', 'SearchWanted')");

$quelle = (string) file_get_contents(dirname(__DIR__) . '/src/Task/Handler/RefreshMetadataTask.php');
$check('Mit Auswahl kommen neue Folgen erst ungewollt herein',
    str_contains($quelle, "'monitored' => \$staffelAus || \$this->auswahlFolgt ? 0 : 1"));
$anlage = (string) file_get_contents(dirname(__DIR__) . '/src/Web/Controller/QueueController.php');
$check('Und die Anlage reiht dann keinen zweiten Abgleich ohne Auswahl ein',
    str_contains($anlage, "if (!\$auswahlFolgt) {\n            \$this->queue->push('RefreshMetadata'"));
