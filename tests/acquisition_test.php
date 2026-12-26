<?php

declare(strict_types=1);

/**
 * Prueft den Weg vom Indexer bis in die Warteschlange, ohne Usenet-Zugang.
 *
 * Vorbedingung: eingerichtete Datenbank mit eingelesenem Bestand und
 * abgeglichenen Metadaten.
 * Aufruf:  php tests\acquisition_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/doubles/NewznabRss.php';
require __DIR__ . '/doubles/NurGetHttp.php';
require __DIR__ . '/doubles/Vorlage.php';
require __DIR__ . '/doubles/FakeNewznabHttp.php';
require __DIR__ . '/doubles/FakeUsenetHttp.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpClientInterface;
use App\Core\HttpResponse;
use App\Core\Logger;
use App\Download\DownloadClientFactory;
use App\Download\GrabService;
use App\Task\Handler\RssSyncTask;
use App\Task\Handler\SearchWantedTask;
use App\Task\TaskProgress;
use App\Testing\FakeUsenetHttp;

$root = dirname(__DIR__);

if (!is_file($root . '/config/config.php')) {
    exit("Keine Konfiguration gefunden. Erst einrichten.\n");
}

$settings = require $root . '/config/config.php';
date_default_timezone_set($settings['app']['timezone'] ?? 'Europe/Berlin');

$database = new Database($settings['db']);
$config   = new Config($database, $root . '/config/config.php');

/** Setzt fuer Indexer und Download-Client dieselbe gefaelschte HTTP-Ebene ein. */
trait UsesFakeUsenet
{
    public FakeUsenetHttp $fake;

    protected function httpClient(): HttpClientInterface
    {
        return $this->fake ??= new FakeUsenetHttp();
    }

    protected function grabService(): GrabService
    {
        return new GrabService(
            $this->database,
            $this->logger,
            new DownloadClientFactory($this->httpClient())
        );
    }
}

final class TestableRssSyncTask extends RssSyncTask
{
    use UsesFakeUsenet;
}

final class TestableSearchWantedTask extends SearchWantedTask
{
    use UsesFakeUsenet;
}

// --- Ausgangslage ----------------------------------------------------------

$database->execute('DELETE FROM queue_unit');
$database->execute('DELETE FROM queue_item');
$database->execute('DELETE FROM history');
$database->execute('DELETE FROM blocklist');
$database->execute('DELETE FROM pending_release');
$database->execute('DELETE FROM indexer');
$database->execute('DELETE FROM download_client');
$database->execute('UPDATE media_unit SET last_search = NULL');

$database->insert('indexer', [
    'name'           => 'Testindexer',
    'implementation' => 'newznab',
    'priority'       => 10,
    'settings'       => json_encode(['url' => 'https://indexer.test', 'api_key' => 'test']),
]);

$database->insert('download_client', [
    'name'           => 'SABnzbd',
    'implementation' => 'sabnzbd',
    'priority'       => 1,
    'settings'       => json_encode([
        'host'            => 'sab.test',
        'port'            => 8080,
        'api_key'         => 'test',
        'movie_category'  => 'filme',
        'series_category' => 'serien',
    ]),
]);

// Profile bewusst gemischt: Serien duerfen 720p bis 2160p, Filme nur 1080p.
// Damit laufen Aufwertung, Wunschqualitaet und Profilgrenze im selben Test.
$database->execute("UPDATE media_item SET quality_profile_id = 3 WHERE media_type = 'series'");
$database->execute("UPDATE media_item SET quality_profile_id = 1 WHERE media_type = 'movie'");
$database->execute(
    "UPDATE quality_profile SET items = ? WHERE id = 3",
    [json_encode([
        ['quality_id' => 11, 'allowed' => true],  // Bluray-720p
        ['quality_id' => 13, 'allowed' => true],  // WEBRip-1080p
        ['quality_id' => 14, 'allowed' => true],  // WEBDL-1080p
        ['quality_id' => 15, 'allowed' => true],  // Bluray-1080p
        ['quality_id' => 18, 'allowed' => true],  // WEBRip-2160p
        ['quality_id' => 19, 'allowed' => true],  // WEBDL-2160p
    ])]
);
$database->execute('UPDATE quality_profile SET cutoff_quality_id = 19 WHERE id = 3');

// Ein Release ausdruecklich sperren.
$database->insert('blocklist', [
    'source_title' => 'Chronisten.S01E05.720p.BluRay.x264-BADRIP',
    'message'      => 'Im Test gesperrt',
]);

/** Sortiert eine Kopie, damit der Vergleich das Original nicht veraendert. */
function array_sort_kopie(array $werte): array
{
    sort($werte);

    return $werte;
}

$check = static function (string $label, bool $ok, string $detail = ''): void {
    printf("  %-56s %s%s\n", $label, $ok ? 'ok' : 'FEHLGESCHLAGEN', $detail === '' ? '' : "  ($detail)");
};

// --- RSS-Abruf -------------------------------------------------------------

echo str_repeat('=', 78) . "\nRSS-ABRUF\n" . str_repeat('=', 78) . "\n";

$commandId = $database->insert('command', ['name' => 'RssSync', 'status' => 'started']);
$rss       = new TestableRssSyncTask($database, $config, new Logger($database, 'RssSync', true));
$rss->run([], new TaskProgress($database, $commandId));

echo "\nBILANZ: " . $database->scalar('SELECT message FROM command WHERE id = ?', [$commandId]) . "\n";

echo "\nWARTESCHLANGE\n" . str_repeat('-', 78) . "\n";
printf("%-52s %-14s %s\n", 'RELEASE', 'QUALITAET', 'FOLGEN');

foreach ($database->all(
    'SELECT q.title, qd.title AS quality, q.download_id,
            (SELECT COUNT(*) FROM queue_unit qu WHERE qu.queue_id = q.id) AS units
       FROM queue_item q
       JOIN quality_definition qd ON qd.quality_id = q.quality_id
   ORDER BY q.id'
) as $row) {
    


printf("%-52s %-14s %s\n", substr((string) $row['title'], 0, 51), $row['quality'], $row['units']);
}

echo "\nPRUEFUNGEN\n" . str_repeat('-', 78) . "\n";

$queued = static fn (string $like): bool => (int) $GLOBALS['database']->scalar(
    'SELECT COUNT(*) FROM queue_item WHERE title LIKE ?',
    [$like]
) > 0;
$GLOBALS['database'] = $database;

$check('Fehlende Folge S05E05 wurde geholt', $queued('%S05E05%'));
$check(
    'Davon die 2160p-Fassung, nicht die 1080p',
    (int) $database->scalar("SELECT COUNT(*) FROM queue_item WHERE title LIKE '%S05E05%' AND title LIKE '%2160p%'") === 1,
    'beste Qualitaet gewinnt'
);
$check('Bereits vorhandene S05E01 wurde nicht geholt', !$queued('%S05E01%'));
$check('Aufwertung S05E02 auf 2160p wurde geholt', $queued('%S05E02.2160p%'));
$check('Zu kleines Release TINY wurde abgelehnt', !$queued('%TINY%'));
$check('Datentraegerabbild BDMV wurde abgelehnt', !$queued('%BDMV%'));
$check('Release ohne Qualitaetsangabe wurde abgelehnt', !$queued('%ohne-angaben%'));
$check('Gesperrtes Release wurde abgelehnt', !$queued('%BADRIP%'));
$check('Fremde Serie wurde nicht zugeordnet', !$queued('%Irgendeine.Andere%'));
$check('Unbekannter Film wurde nicht zugeordnet', !$queued('%Voellig.Unbekannter%'));
$check('Staffelpaket Damm S01 wurde geholt', $queued('%Damm.S01.COMPLETE%'));

$packUnits = (int) $database->scalar(
    "SELECT COUNT(*) FROM queue_unit qu
       JOIN queue_item q ON q.id = qu.queue_id
      WHERE q.title LIKE '%Damm.S01.COMPLETE%'"
);
$check('Staffelpaket haengt an allen zehn Folgen', $packUnits === 10, "$packUnits Folgen");

$grabbed = (int) $database->scalar("SELECT COUNT(*) FROM history WHERE event_type = 'grabbed'");
$check('Verlauf wurde geschrieben', $grabbed > 0, "$grabbed Einträge");

$check(
    'NZB wurde bei SABnzbd abgegeben',
    count($rss->fake->submitted) > 0,
    count($rss->fake->submitted) . ' Übergaben'
);
$check(
    'Kategorie wurde je Medientyp gesetzt',
    in_array('serien', array_column($rss->fake->submitted, 'category'), true)
);

// --- Zweiter Durchlauf -----------------------------------------------------

echo "\n" . str_repeat('=', 78) . "\nZWEITER RSS-ABRUF\n" . str_repeat('=', 78) . "\n";

$before = (int) $database->scalar('SELECT COUNT(*) FROM queue_item');
$second  = $database->insert('command', ['name' => 'RssSync', 'status' => 'started']);
$rss2    = new TestableRssSyncTask($database, $config, new Logger($database, 'RssSync', false));
$rss2->run([], new TaskProgress($database, $second));
$after  = (int) $database->scalar('SELECT COUNT(*) FROM queue_item');

echo $database->scalar('SELECT message FROM command WHERE id = ?', [$second]) . "\n\n";
$check('Nichts doppelt geholt', $before === $after, "$before -> $after");

// --- Gezielte Suche --------------------------------------------------------

echo "\n" . str_repeat('=', 78) . "\nGEZIELTE SUCHE\n" . str_repeat('=', 78) . "\n";

$searchId = $database->insert('command', ['name' => 'SearchWanted', 'status' => 'started']);
$search   = new TestableSearchWantedTask($database, $config, new Logger($database, 'SearchWanted', true));
$search->run([], new TaskProgress($database, $searchId));

echo "\nBILANZ: " . $database->scalar('SELECT message FROM command WHERE id = ?', [$searchId]) . "\n";

echo "\nPRUEFUNGEN\n" . str_repeat('-', 78) . "\n";

$check('Chronisten S01E03 wurde gefunden und geholt', $queued('%Chronisten.S01E03%'));
$check(
    'Nebelkind nicht geholt, Wunschqualitaet liegt bereits vor',
    !$queued('%Nebelkind.2024%'),
    'Bluray-1080p vorhanden'
);
$check(
    'Suche ordnet keine fremde Serie zu',
    (int) $database->scalar(
        "SELECT COUNT(*) FROM queue_item q JOIN media_item i ON i.id = q.item_id
          WHERE q.title NOT LIKE CONCAT('%', REPLACE(i.title, ' ', '.'), '%')"
    ) === 0
);

$searched = (int) $database->scalar('SELECT COUNT(*) FROM media_unit WHERE last_search IS NOT NULL');
$check('Suchzeitpunkt wurde vermerkt', $searched > 0, "$searched Einheiten");

$stillQueuedTwice = (int) $database->scalar(
    'SELECT COUNT(*) FROM (SELECT unit_id FROM queue_unit GROUP BY unit_id HAVING COUNT(*) > 1) x'
);
$check('Keine Folge zweimal in der Warteschlange', $stillQueuedTwice === 0);

$unaired = (int) $database->scalar(
    "SELECT COUNT(*) FROM queue_unit qu
       JOIN media_unit u ON u.id = qu.unit_id
      WHERE u.air_date > CURDATE()"
);
$check('Keine noch nicht ausgestrahlte Folge geholt', $unaired === 0);

echo "\nAnfragen an den Indexer: " . count($search->fake->indexerQueries()) . "\n";
echo "Beispiele: " . implode(', ', array_slice($search->fake->indexerQueries(), 0, 5)) . "\n";

// --- Releases von Hand -------------------------------------------------------

echo "\n" . str_repeat('=', 78) . "\nRELEASES VON HAND\n" . str_repeat('=', 78) . "\n";

// Ausdrücklich die Serie und Folge, die das Indexer-Doppel kennt. «Die erste
// Zeile» wäre hier Raten: welche das ist, hängt davon ab, was zuvor lief.
$eintrag = $database->one("SELECT * FROM media_item WHERE title = 'The Exilant'");
$folge   = $database->one(
    'SELECT u.* FROM media_unit u JOIN media_group g ON g.id = u.group_id
      WHERE u.item_id = ? AND g.number = 5 AND u.number = 1',
    [$eintrag['id']]
);

$befund = (new \App\Indexer\ReleaseSuche($database, $config, new \App\Testing\FakeNewznabHttp()))
    ->suche((int) $eintrag['id'], (int) $folge['id']);

$check('Die Suche liefert Treffer', count($befund['treffer']) > 0);
$check('Ohne Fehler', $befund['fehler'] === []);

$erster = $befund['treffer'][0] ?? [];
$check('Jeder Treffer trägt ein Urteil', array_key_exists('angenommen', $erster));
$check('Und die Größe', ($erster['groesse'] ?? 0) > 0);
$check('Und den Indexer', ($erster['indexer'] ?? '') !== '');
$check('Und die Adresse zum Holen', ($erster['download'] ?? '') !== '');

// Der eigentliche Zweck: ein abgelehntes Release nennt seinen Grund. Genau das
// fehlte bisher — die selbsttätige Suche verwirft schweigend.
$abgelehnt = array_values(array_filter($befund['treffer'], static fn (array $t): bool => !$t['angenommen']));
$check('Ein abgelehntes Release nennt den Grund',
    $abgelehnt === [] || $abgelehnt[0]['gruende'] !== []);

final class VonHandGeholt extends \App\Task\Handler\GrabReleaseTask
{
    protected function httpClient(): HttpClientInterface
    {
        return new FakeUsenetHttp();
    }
}

$vorher  = (int) $database->scalar('SELECT COUNT(*) FROM queue_item');
$auftrag = $database->insert('command', ['name' => 'GrabRelease', 'status' => 'started']);

(new VonHandGeholt($database, $config, new Logger($database, 'GrabRelease', false)))->run([
    'item_id'  => (int) $eintrag['id'],
    'unit_id'  => (int) $folge['id'],
    'titel'    => 'The.Exilant.S05E01.2160p.WEB-DL.DDP5.1.HDR.H.265-VONHAND',
    'download' => 'https://indexer.test/nzb/vonhand',
    'guid'     => 'vonhand-1',
    'indexer'  => (int) $database->scalar('SELECT id FROM indexer LIMIT 1'),
], new TaskProgress($database, $auftrag));

$check('Das gewählte Release landet in der Warteschlange',
    (int) $database->scalar('SELECT COUNT(*) FROM queue_item') === $vorher + 1);
$check('Unter seinem Namen',
    (int) $database->scalar("SELECT COUNT(*) FROM queue_item WHERE title LIKE '%VONHAND%'") === 1);

// Von Hand gewählt heisst nicht, dass jeder Name passt.
$auftrag2   = $database->insert('command', ['name' => 'GrabRelease', 'status' => 'started']);
$abgewiesen = false;

try {
    (new VonHandGeholt($database, $config, new Logger($database, 'GrabRelease', false)))->run([
        'item_id'  => (int) $eintrag['id'],
        'unit_id'  => (int) $folge['id'],
        'titel'    => 'Ein.Ganz.Anderer.Film.2024.1080p-XYZ',
        'download' => 'https://indexer.test/nzb/falsch',
        'guid'     => 'falsch',
        'indexer'  => 1,
    ], new TaskProgress($database, $auftrag2));
} catch (\RuntimeException $fehler) {
    $abgewiesen = str_contains($fehler->getMessage(), 'keinem Eintrag zuordnen');
}

$check('Ein fremdes Release wird abgewiesen', $abgewiesen);

// --- Sprache im Qualitätsprofil ----------------------------------------------

echo "\n" . str_repeat('=', 78) . "\nSPRACHE IM PROFIL\n" . str_repeat('=', 78) . "\n";

// Nur deutsche Releases zulassen.
$database->execute(
    "UPDATE quality_profile SET languages = 'de', language_required = 1 WHERE id = ?",
    [(int) $eintrag['quality_profile_id']]
);

$befundDeutsch = (new \App\Indexer\ReleaseSuche($database, $config, new \App\Testing\FakeNewznabHttp()))
    ->suche((int) $eintrag['id'], (int) $folge['id']);

$sprachlichAbgelehnt = 0;

foreach ($befundDeutsch['treffer'] as $t) {
    foreach ($t['gruende'] as $grund) {
        if (str_contains($grund, 'Deutsch verlangt')) {
            $sprachlichAbgelehnt++;
        }
    }
}

$check('Englische Releases werden wegen der Sprache abgelehnt', $sprachlichAbgelehnt > 0);

// Nur bevorzugt statt zwingend: dann darf nichts an der Sprache scheitern.
$database->execute(
    'UPDATE quality_profile SET language_required = 0 WHERE id = ?',
    [(int) $eintrag['quality_profile_id']]
);

$befundWeich = (new \App\Indexer\ReleaseSuche($database, $config, new \App\Testing\FakeNewznabHttp()))
    ->suche((int) $eintrag['id'], (int) $folge['id']);

$weichAbgelehnt = 0;

foreach ($befundWeich['treffer'] as $t) {
    foreach ($t['gruende'] as $grund) {
        if (str_contains($grund, 'verlangt')) {
            $weichAbgelehnt++;
        }
    }
}

$check('Ist die Sprache nur bevorzugt, scheitert nichts daran', $weichAbgelehnt === 0);

$database->execute(
    "UPDATE quality_profile SET languages = NULL, language_required = 0 WHERE id = ?",
    [(int) $eintrag['quality_profile_id']]
);

// --- Beim Indexer suchen, ohne Eintrag im Bestand ----------------------------

echo "\n" . str_repeat('=', 78) . "\nFREIE INDEXERSUCHE\n" . str_repeat('=', 78) . "\n";

// Der Anlass: es gab keine Möglichkeit nachzusehen, ob es zu einem Titel
// überhaupt ein Release gibt. Die Releasesuche verlangte einen Eintrag im
// Bestand — also musste man sich entscheiden, bevor man nachsehen konnte.
$suche = new \App\Indexer\ReleaseSuche($database, $config, new \App\Testing\FakeNewznabHttp());

$frei = $suche->frei('Exilant');

$check('Die freie Suche liefert Treffer', count($frei['treffer']) > 0);
$check('Ohne Fehler', $frei['fehler'] === []);

// Ein selbst getippter Begriff ersetzt Titel, Jahr und Kennungen des Eintrags.
// Vorher wurde das Jahr angehaengt: aus «A-Crew» in einem Eintrag von 2009
// wurde die Abfrage «A-Crew 2009», und der Indexer fand nichts. Bei einem
// Eintrag mit TMDB-Nummer verpuffte der Begriff sogar ganz, weil dann ueber
// die Nummer gesucht wird.
//
// Geprueft wird am tatsaechlich abgeschickten Abfrageparameter, nicht an einer
// nachgebauten Methode: nur so faellt auch auf, wenn searchMovie das Jahr
// woanders anhaengt.
final class MerkenderIndexer extends \App\Testing\NurGetHttp
{
    /** @var list<array<string, mixed>> */
    public array $abfragen = [];

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        $this->abfragen[] = $query;

        return \App\Testing\NewznabRss::feed();
    }
}

// Das caps-Dokument liegt eine Woche in var/cache, damit nicht jede Suche eine
// Anfrage extra kostet. Fuer diese Pruefung faengt der Speicher leer an, sonst
// haengt ihr Ergebnis daran, was vorher lief.
array_map('unlink', glob(dirname(__DIR__) . '/var/cache/caps-*.json') ?: []);

$merker = new MerkenderIndexer();
$merkendeSuche = new \App\Indexer\ReleaseSuche($database, $config, $merker);

$mitJahr = (int) $database->scalar(
    "SELECT id FROM media_item WHERE media_type = 'movie' AND year IS NOT NULL ORDER BY id LIMIT 1"
);

$merkendeSuche->suche($mitJahr, null, 'Ganz anderer Begriff');

// Die erste Abfrage ist das caps-Dokument: Foyer fragt einmal je Indexer nach,
// welche Unterkategorien es dort wirklich gibt. Gesucht wird hier die
// eigentliche Suchabfrage, nicht die erste ueberhaupt.
$suchabfragen = array_values(array_filter(
    $merker->abfragen,
    static fn (array $a): bool => ($a['t'] ?? '') !== 'caps'
));

$check('Vor der Suche steht die Frage nach den Kategorien',
    ($merker->abfragen[0]['t'] ?? '') === 'caps');

$abfrage = $suchabfragen[0] ?? [];

$check('Der eigene Begriff geht unverändert raus',
    ($abfrage['q'] ?? '') === 'Ganz anderer Begriff', (string) ($abfrage['q'] ?? '—'));
$check('Ohne das Jahr des Eintrags', !str_contains((string) ($abfrage['q'] ?? ''), '19')
    && !str_contains((string) ($abfrage['q'] ?? ''), '20'));
$check('Und ohne dessen Kennungen',
    !isset($abfrage['tmdbid']) && !isset($abfrage['imdbid']));

$merker->abfragen = [];
$merkendeSuche->suche($mitJahr, null, '');
$suchabfragen = array_values(array_filter(
    $merker->abfragen,
    static fn (array $a): bool => ($a['t'] ?? '') !== 'caps'
));
$abfrageOhne = $suchabfragen[0] ?? [];

$jahrDesEintrags = (string) $database->scalar('SELECT year FROM media_item WHERE id = ?', [$mitJahr]);
$check('Ohne eigenen Begriff zählen Titel und Jahr des Eintrags wieder',
    isset($abfrageOhne['tmdbid']) || isset($abfrageOhne['imdbid'])
    || str_contains((string) ($abfrageOhne['q'] ?? ''), $jahrDesEintrags),
    (string) ($abfrageOhne['q'] ?? '—'));

$ersterFrei = $frei['treffer'][0] ?? [];
$check('Der Name wird zerlegt', ($ersterFrei['erkannt'] ?? '') !== '');
$check('Die Qualität steht dabei', ($ersterFrei['qualitaet'] ?? '') !== '');
$check('Und die Größe', ($ersterFrei['groesse'] ?? 0) > 0);

// Sprache: der Indexer hat Vorrang, sonst der Name, sonst gilt sie als
// unbekannt. Das Doppel liefert kein Sprachmerkmal und die Exilant-Releases
// tragen keins im Namen — hier muss also ehrlich nichts stehen statt eines
// angenommenen «Englisch».
$check('Die Herkunft der Sprache wird benannt',
    in_array($ersterFrei['sprache_herkunft'] ?? '', ['indexer', 'name', 'unbekannt'], true));
$check('Ohne jede Angabe bleibt die Sprache leer',
    ($ersterFrei['sprachen'] ?? null) === []);

// Nach Rang, nicht nach Größe: ein großes Release schlechterer Qualität stand
// sonst über einem kleinen besserer.
$raenge = array_column($frei['treffer'], 'qualitaet_rang');
$check('Sortiert nach Qualität, absteigend', $raenge === array_reverse(array_sort_kopie($raenge)));

// Die Medienart kommt aus dem Release, nicht aus einem Auswahlfeld.
$check('Die Medienart steht am Treffer',
    in_array($ersterFrei['media_type'] ?? '', ['movie', 'series'], true));

// Was schon im Bestand liegt, wird als solches ausgewiesen — sonst nimmt
// jemand zum zweiten Mal auf, was er längst hat.
$imBestand = array_filter($frei['treffer'], static fn (array $t): bool => $t['im_bestand'] !== null);
$check('Vorhandene Titel werden erkannt', $imBestand !== []);

// Und der eigentliche Zweck: ein Titel, den es im Bestand nicht gibt.
//
// Der Eintrag wird dafür nur vorübergehend umbenannt, nicht gelöscht: andere
// Tests arbeiten mit demselben Bestand, und ein gelöschter Eintrag reisst
// Dateien und Folgen mit sich.
$vorher = (string) $database->scalar(
    "SELECT clean_title FROM media_item WHERE title = 'The Exilant'"
);

$database->execute(
    "UPDATE media_item SET clean_title = 'gibtsnichtimbestand' WHERE title = 'The Exilant'"
);

$ohneBestand = $suche->frei('Exilant');

$database->execute(
    'UPDATE media_item SET clean_title = ? WHERE title = ?',
    [$vorher, 'The Exilant']
);

$check('Auch ohne Eintrag im Bestand wird gesucht', count($ohneBestand['treffer']) > 0);
$check('Und nichts gilt als vorhanden',
    array_filter($ohneBestand['treffer'], static fn (array $t): bool => $t['im_bestand'] !== null) === []);

// Ohne Indexer eine verständliche Auskunft statt einer leeren Liste.
// Die freie Suche nimmt das Merkmal für die Handsuche, nicht das für die
// selbsttätige — es sind zwei Entscheidungen.
$database->execute('UPDATE indexer SET enable_auto_search = 0, enable_interactive_search = 0');
$ohneIndexer = $suche->frei('Exilant');
$check('Ohne eingerichteten Indexer sagt es das',
    str_contains($ohneIndexer['fehler'][0] ?? '', 'kein Indexer'));
$database->execute('UPDATE indexer SET enable_auto_search = 1');

echo "\n== Was Foyer NZBGet mitgibt und wie es antwortet\n";

// --- Die Statusauswertung -------------------------------------------------
// Frueher galt «alles ausser SUCCESS ist fehlgeschlagen». Das warf vier
// grundverschiedene Ausgaenge in einen Topf — und sperrte Releases, an denen
// nichts falsch war.
$ausgang = new ReflectionMethod(\App\Download\NzbgetClient::class, 'ausgang');

$faelle = [
    'SUCCESS/ALL'        => 'completed',
    'SUCCESS/UNPACK'     => 'completed',
    // Ein Nachbearbeitungsskript meldete einen Fehler, die Dateien sind da.
    'WARNING/SCRIPT'     => 'completed',
    // Bis 0.8.12 galt jedes WARNING als fertig; der Import fand dann nur
    // Archive oder eine beschaedigte Datei und hing. Am Platz gescheitert ist
    // kein Fehler des Releases: Foyer stoesst das Entpacken neu an.
    'WARNING/SPACE'      => 'platzmangel',
    'WARNING/REPAIRABLE' => 'failed',
    'WARNING/PASSWORD'   => 'failed',
    'FAILURE/PAR'        => 'failed',
    'FAILURE/UNPACK'     => 'failed',
    'FAILURE/HEALTH'     => 'failed',
    // Nicht der Fehler des Releases: jemand hat es von Hand geloescht oder
    // NZBGet hat es als Dublette verworfen.
    'DELETED/MANUAL'     => 'deleted',
    'DELETED/DUPE'       => 'deleted',
    'DELETED/GOOD'       => 'deleted',
];

foreach ($faelle as $status => $erwartet) {
    $ist = $ausgang->invoke(null, $status);
    $check(sprintf('%-20s gilt als %s', $status, $erwartet), $ist === $erwartet, $ist);

}

// Nur ein echter Fehlschlag darf sperren.
$aufgabe = (string) file_get_contents(dirname(__DIR__) . '/src/Task/Handler/CheckDownloadsTask.php');
$abDeleted = substr($aufgabe, strpos($aufgabe, "'deleted'") ?: 0, 700);

// Wie ein Auftrag endet, steht seit 0.8 im Abschluss; der Abgleich ruft ihn nur.
$abschlussText = (string) file_get_contents(dirname(__DIR__) . '/src/Download/Abschluss.php');
$check('Ein Fehlschlag kommt auf die Sperrliste',
    preg_match("/'failed'.*?->gescheitert\(/s", $aufgabe) === 1
    && preg_match('/function gescheitert\(.*?bool \$sperren = true.*?\$this->sperren\(/s', $abschlussText) === 1);
$check('Ein entferntes Release nicht',
    !str_contains($abDeleted, 'blocklist'));

// --- Verworfen, aber die Dateien sind da -----------------------------------
//
// Der Fall, der Foyer in eine Sackgasse fuehrte: NZBGet laedt einen Film
// vollstaendig, stuft ihn danach als Dublette ein und schreibt DELETED/DUPE.
// Der Inhalt liegt im Fertig-Ordner, nur die Buchfuehrung sagt «verworfen».
// Wer das als Fehlschlag abhakt, laesst eine fertige Datei liegen, wo sie
// niemand sucht — und weil der Eintrag weiter als fehlend gilt, holt die
// naechste Suche dasselbe Release, das NZBGet erneut verwirft.
$liegtDa = new ReflectionMethod(\App\Task\Handler\CheckDownloadsTask::class, 'dateienLiegenDa');

$pruefer = (new ReflectionClass(\App\Task\Handler\CheckDownloadsTask::class))
    ->newInstanceWithoutConstructor();

$fertig = sys_get_temp_dir() . '/foyer-dupe-test';
@mkdir($fertig, 0o775, true);

$check('Ein leerer Ordner zählt nicht', !$liegtDa->invoke($pruefer, $fertig));

copy('/tmp/muster/hd.mkv', $fertig . '/Morrow.2026.German.DL.1080p.WEB.h264-GRP.mkv');

$check('Ein Ordner mit Videodatei schon', $liegtDa->invoke($pruefer, $fertig));
$check('Ein Pfad, den es nicht gibt, nicht',
    !$liegtDa->invoke($pruefer, $fertig . '/gibtsnicht'));
$check('Und ein leerer Pfad auch nicht', !$liegtDa->invoke($pruefer, null));

// Und der Weg dahinter: in diesem Fall wird der Auftrag zum Import
// freigegeben statt abgehakt.
// Die Stelle im Ablauf, an der ein verworfener Auftrag mit vorhandenen
// Dateien zum Import freigegeben wird — statt als Fehlschlag zu enden.
$abFreigabe = substr($aufgabe,
    (int) strpos($aufgabe, "elseif (\$item->status === 'deleted' && "));

$check('Dann wird der Auftrag zum Import freigegeben',
    str_contains(substr($abFreigabe, 0, 1500), "= 'completed';"));

// Und der Weg zurueck aus der Sackgasse.
//
// Gescheiterte Auftraege waren vom Abgleich ausgeschlossen. Damit war
// «fehlgeschlagen» endgueltig: der Auftrag wurde nie wieder angesehen, auch
// wenn beim Client laengst etwas Brauchbares lag. Wer «Abgleichen» drueckte,
// bekam jedes Mal dieselbe Null. Jetzt kommen sie mit — aber nur, um
// aufgewertet zu werden.
$abfrage = strstr($aufgabe, 'FROM queue_item') ?: '';

$check('Gescheiterte Aufträge sind wieder dabei',
    str_contains(substr($abfrage, 0, 200), "status <> 'imported'"));
$check('Aber ohne erneut in den Verlauf zu wandern',
    preg_match('/\$schonRaus\).*?continue;/s', $aufgabe) === 1);
$check('Und nur, wenn beim Client etwas Brauchbares liegt',
    str_contains($aufgabe, '$brauchbar'));

// --- Der Kreislauf zwischen Abgleich und Import ----------------------------
//
// «warning» ist kein Zustand des Clients, sondern das Ergebnis eines
// Importversuchs. Geschuetzt war aber nur «failed»: ein Auftrag auf «warning»
// lief durch die normale Fortschreibung, bekam vom Client wieder «completed»
// aufgedrueckt und war damit fuer ProcessImports erneut faellig. Der Import
// scheiterte an derselben Ursache, setzte wieder «warning» — und eine Minute
// spaeter begann es von vorn. In den Daten stand das dreissig Stunden am
// Stueck, mit je einer Fehlerzeile im Protokoll pro Minute.
// Seit 0.8.13 traegt ein solcher Hinweis seine Ursache, und der Client hat
// darueber nichts mehr zu sagen: wann es weitergeht, entscheidet die
// Wiedervorlage (hindernis_test.php prueft das am Ablauf).
$check('Auch geprüfte Aufträge bleiben, wo sie sind',
    str_contains($aufgabe, "\$schonRaus   = (string) \$entry['status'] === 'failed';")
    && preg_match("/'warning' && \(\\\$entry\['hindernis'\] \?\? null\) !== null\).*?continue;/s", $aufgabe) === 1);

// Und der Grund, warum «completed» allein nicht genuegt: der Client meldet das
// auch fuer einen Ablageordner ohne eine einzige Videodatei — also genau fuer
// den Fall, an dem der Import gescheitert ist. Entscheidend ist, ob inzwischen
// etwas da liegt, nicht was der Client sagt.
$check('Wiederaufnahme nur mit tatsächlich vorhandener Datei',
    preg_match('/\\$brauchbar\\s*=\\s*!\\$bereitsGesehen.*?\\$this->dateienLiegenDa/s', $aufgabe) === 1);

// Und auch das nicht, wenn der Import den Ablageordner schon geprueft hat.
//
// Der zweite Kreislauf, gefunden erst nach dem ersten: liegt eine Videodatei
// da, die der Import geprueft und verworfen hat, ist «es liegt etwas da» keine
// Veraenderung — es lag beim letzten Mal schon da. Der Auftrag ging zurueck
// auf «fertig», der Import verwarf erneut, und das im Minutentakt.
$check('Und nicht, wenn der Import schon geprüft hat',
    str_contains($aufgabe, 'Abschluss::IMPORT') && str_contains($abschlussText, 'self::IMPORT . $grund'));

// Die beiden Gruende muessen unterscheidbar bleiben: «im Regal steht etwas
// Besseres» ist in Ordnung, «liess sich keiner Folge zuordnen» ist ein Fall
// fuer jemanden, der hinsieht. Ein gemeinsamer Satz fuer beides sagt nichts.
$check('Der Import nennt beide Gründe getrennt',
    \App\Task\Handler\ProcessImportsTask::NICHTS_ZU_UEBERNEHMEN
        !== \App\Task\Handler\ProcessImportsTask::OHNE_ZUORDNUNG);

// Und der Filter, der genau den gesuchten Auftrag verstecken konnte: gefragt
// wurde je eingestellter Kategorie. Heisst sie in Foyer «Filme» und im Client
// «filme», war der Auftrag fuer Foyer verschwunden, waehrend der Client ihn
// zu Ende lud. Zugeordnet wird ohnehin ueber die eindeutige Kennung.
$check('Der Client wird ohne Kategoriefilter gefragt',
    str_contains($aufgabe, "items('')") && !str_contains($aufgabe, '$this->categories($row)'));

// --- Die Dublette weist auf ihren Zwilling ---------------------------------
//
// NZBGet meldet zwei Auftraege zum selben Release,
// 1=completed und 2=deleted. Foyers Warteschlange kennt nur die 2 — und deren
// Ablageordner ist der leergeraeumte «...#2» im intermediate-Verzeichnis.
// Wer nur dorthin sieht, kommt zu dem Schluss, es sei nichts da. Da liegt aber
// etwas: beim Zwilling, der durchgelaufen ist.
$zwilling = new ReflectionMethod(\App\Task\Handler\CheckDownloadsTask::class, 'zwilling');

$name       = 'Morrow.2026.German.5.1.MD.DL.1080p.WEB.h264-LiNEAL';
$fertigWeg  = sys_get_temp_dir() . '/foyer-zwilling/complete';
$leererWeg  = sys_get_temp_dir() . '/foyer-zwilling/intermediate.#2';
@mkdir($fertigWeg, 0o775, true);
@mkdir($leererWeg, 0o775, true);
copy('/tmp/muster/hd.mkv', $fertigWeg . '/' . $name . '.mkv');

$mach = static fn (string $id, string $status, ?string $pfad): \App\Download\DownloadItem
    => new \App\Download\DownloadItem(
        downloadId: $id, title: $name, size: 8160437862, sizeLeft: 0,
        status: $status, outputPath: $pfad,
    );

$verworfen = $mach('2', 'deleted', $leererWeg);
$fertiger  = $mach('1', 'completed', $fertigWeg);
$alle      = ['1' => $fertiger, '2' => $verworfen];

$gefunden = $zwilling->invoke($pruefer, $verworfen, $alle);

$check('Der fertige Zwilling wird gefunden',
    $gefunden !== null && $gefunden->downloadId === '1',
    $gefunden?->downloadId ?? 'keiner');

// Ohne fertigen Zwilling bleibt es dabei: nichts erfinden.
$check('Ohne Zwilling bleibt es beim Fehlschlag',
    $zwilling->invoke($pruefer, $verworfen, ['2' => $verworfen]) === null);

// Und ein Zwilling, dessen Dateien auch weg sind, hilft nicht.
$leerZwilling = $mach('1', 'completed', $leererWeg);
$check('Ein Zwilling ohne Dateien zählt nicht',
    $zwilling->invoke($pruefer, $verworfen, ['1' => $leerZwilling, '2' => $verworfen]) === null);

// Ein anderer Titel ist ein anderer Inhalt.
$fremd = new \App\Download\DownloadItem(
    downloadId: '3', title: 'Ganz.anderer.Film.2026.1080p', size: 1, sizeLeft: 0,
    status: 'completed', outputPath: $fertigWeg,
);
$check('Ein fremdes Release wird nicht übernommen',
    $zwilling->invoke($pruefer, $verworfen, ['3' => $fremd, '2' => $verworfen]) === null);

// Und der fertige Auftrag selbst braucht keinen Zwilling.
$check('Ein fertiger Auftrag sucht keinen',
    $zwilling->invoke($pruefer, $fertiger, $alle) === null);

// Nach der Übernahme muss die Kennung mitwandern, sonst sucht der nächste Lauf
// wieder den verworfenen Auftrag — und Foyer räumte beim Client den falschen weg.
$check('Die Kennung des Zwillings wandert mit',
    str_contains($aufgabe, "'download_id'    => \$item->downloadId,"));

array_map('unlink', glob($fertigWeg . '/*') ?: []);
@rmdir($fertigWeg);
@rmdir($leererWeg);

array_map('unlink', glob($fertig . '/*') ?: []);
@rmdir($fertig);

// --- Dublettenerkennung ---------------------------------------------------
// Schluessel und Wertung waren leer und null. Damit war NZBGets
// Dublettenerkennung wirkungslos: dieselbe Folge konnte zweimal laufen, und
// eine bessere Fassung verdraengte die laufende schlechtere nicht.
$clientQuelle = (string) file_get_contents(dirname(__DIR__) . '/src/Download/NzbgetClient.php');

$check('Der Dublettenschlüssel wird durchgereicht',
    str_contains($clientQuelle, "\$dupeKey ?? ''"));
$check('Und die Wertung auch', str_contains($clientQuelle, '$dupeScore,'));

$greifer = (string) file_get_contents(dirname(__DIR__) . '/src/Download/GrabService.php');

// Aus Kennung und Folgennummern, nicht aus dem Titel: derselbe Inhalt heisst
// bei zwei Indexern selten gleich.
$check('Der Schlüssel kommt aus Kennung und Folgen',
    str_contains($greifer, 'dublettenschluessel'));
$check('Die Wertung steigt mit der Qualität',
    str_contains($greifer, 'qualityId() * 10 + $candidate->revision()'));

// SABnzbd kennt das nicht, muss die Angaben aber annehmen.
$check('SABnzbd bleibt austauschbar',
    str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Download/SabnzbdClient.php'),
        '$dupeScore = 0'));

// --- Die Aufwertungssuche --------------------------------------------------
//
// Ein Rueckfallprofil holt die Notloesung. Danach wurde nie wieder gesucht:
// die gezielte Suche sieht nur Einheiten OHNE Datei, der RSS-Abruf nur, was
// gerade erscheint. Lag das bessere Release schon eine Woche im Indexer, hat
// Foyer es nie gefunden — das Rueckfallprofil war damit nur halb so viel wert.
echo "\n== Die Aufwertungssuche\n";

$auswahlAufwertung = new ReflectionMethod(\App\Task\Handler\SearchUpgradesTask::class, 'auswahl');
$aufwertungsLauf = (new ReflectionClass(\App\Task\Handler\SearchUpgradesTask::class))
    ->newInstanceWithoutConstructor();

$zaehle = static function (string $bedingung) use ($database): int {
    return (int) $database->scalar(
        "SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id
          WHERE $bedingung AND u.monitored = 1 AND i.monitored = 1"
    );
};

$profilId = (int) $database->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');
$database->execute('UPDATE media_item SET quality_profile_id = ?', [$profilId]);
$database->execute('UPDATE quality_profile SET cutoff_quality_id = 21, upgrade_allowed = 1 WHERE id = ?',
    [$profilId]);
// Alles Vorhandene auf eine Fassung weit unter der Wunschqualitaet setzen.
$database->execute('UPDATE media_file SET quality_id = 3');

$auswahl   = $auswahlAufwertung->invoke($aufwertungsLauf);
$mitDatei  = $zaehle($auswahl);

$check('Was unter der Wunschqualität liegt, wird gefunden', $mitDatei > 0, "$mitDatei Einheiten");

// Die Seite muss dasselbe zeigen, was der Lauf sucht — sonst steht dort etwas
// anderes, als geschieht.
$check('Die Ansicht zählt genau dasselbe',
    $zaehle(\App\Web\Controller\LibraryController::UNTER_WUNSCH) === $mitDatei);

// Ist die Wunschqualitaet erreicht, hoert die Suche auf.
$database->execute('UPDATE quality_profile SET cutoff_quality_id = 3 WHERE id = ?', [$profilId]);
$check('Bei erreichter Wunschqualität wird nicht mehr gesucht', $zaehle($auswahl) === 0);

// Und wer Aufwertung abschaltet, will keine.
$database->execute('UPDATE quality_profile SET cutoff_quality_id = 21, upgrade_allowed = 0 WHERE id = ?',
    [$profilId]);
$check('Ohne erlaubte Aufwertung ebenfalls nicht', $zaehle($auswahl) === 0);

$database->execute('UPDATE quality_profile SET upgrade_allowed = 1 WHERE id = ?', [$profilId]);

// Die gezielte Suche und die Aufwertungssuche duerfen sich nicht ins Gehege
// kommen: die eine sucht Einheiten ohne Datei, die andere Einheiten mit einer
// schlechteren. Ueberschneidung waere ein doppelter Griff.
$auswahlFehlend = new ReflectionMethod(\App\Task\Handler\SearchWantedTask::class, 'auswahl');

$check('Fehlendes und Aufwertbares überschneiden sich nicht',
    $zaehle($auswahlFehlend->invoke($aufwertungsLauf) . ' AND ' . $auswahl) === 0);

// Der Takt: einmal am Tag, und je Einheit erst nach drei Tagen wieder. Was
// hier gesucht wird, ist bereits versorgt.
$wartezeit = new ReflectionMethod(\App\Task\Handler\SearchUpgradesTask::class, 'wartezeit');

$check('Je Einheit erst nach drei Tagen wieder',
    $wartezeit->invoke($aufwertungsLauf) === 72);
$check('Und der Lauf selbst einmal am Tag',
    (int) $database->scalar("SELECT interval_minutes FROM scheduled_task WHERE name = 'SearchUpgrades'") === 1440);
$check('Die Aufgabe ist eingetragen',
    array_key_exists('SearchUpgrades', \App\Task\Registry::TASKS));

// --- Wenn der Indexer abwinkt ---------------------------------------------
//
// HTTP 429 heisst «zu viele Anfragen». Der Indexer hat nicht gesucht — und wer
// das als leeres Ergebnis verbucht, merkt den Eintrag als erfolglos vor und
// fragt tagelang nicht wieder, obwohl nie jemand gefragt hat. Bei der
// Aufwertungssuche waeren das drei Tage je Titel.
echo "\n== Wenn der Indexer abwinkt\n";

final class AbwinkenderIndexerHttp extends \App\Testing\NurGetHttp
{
    public int $anfragen = 0;

    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        if (($query['t'] ?? '') === 'caps') {
            return new \App\Core\HttpResponse(404, '', 'text/plain');
        }

        $this->anfragen++;

        return new \App\Core\HttpResponse(429, 'Request limit reached', 'text/plain');
    }
}

// Der Abschnitt davor hat die Indexer abgeschaltet, und einer weiter oben hat
// einen ausgesetzt. Beides zuruecknehmen, sonst wird hier gar nicht gefragt.
$database->execute(
    'UPDATE indexer SET enable_auto_search = 1, enable_interactive_search = 1, disabled_till = NULL'
);

$abwinker = new AbwinkenderIndexerHttp();
$befundAbsage = (new \App\Indexer\ReleaseSuche($database, $config, $abwinker))
    ->frei('Rancher', \App\Domain\MediaType::Series);

// Seit der Indexer dabei auch ausgesetzt wird, steht das mit in der Zeile:
// wer zweimal sucht, soll nicht zweimal an derselben verschlossenen Tür
// klopfen.
$check('Die Absage steht in der Auskunft',
    str_contains($befundAbsage['auskunft'][0]['meldung'] ?? '', 'HTTP 429'),
    $befundAbsage['auskunft'][0]['meldung'] ?? 'keine');
$check('Und der Indexer wird ausgesetzt',
    str_contains($befundAbsage['auskunft'][0]['meldung'] ?? '', 'ausgesetzt'));
$check('Und als Meldung darunter',
    str_contains($befundAbsage['fehler'][0] ?? '', '429'));

// Die eigene Ausnahme ist der Punkt: nur so laesst sich «hat abgewunken» von
// «hat nichts gefunden» unterscheiden.
$geworfen = false;

try {
    (new \App\Indexer\NewznabClient($abwinker, new \App\Core\Logger($database, 'test', false)))
        ->frei(['id' => 1, 'name' => 'Abwinker',
                'settings' => ['url' => 'https://sechs.test', 'api_key' => 'k']], 'Rancher');
} catch (\App\Indexer\IndexerUeberlastet) {
    $geworfen = true;
}

$check('429 wirft eine eigene Ausnahme', $geworfen);

// Und die Suche stellt den Titel zurueck, statt ihn abzuhaken.
$suchlauf = (string) file_get_contents(dirname(__DIR__) . '/src/Task/Handler/SearchWantedTask.php');

$check('Ohne Antwort wird nichts vorgemerkt',
    str_contains($suchlauf, 'if (!$this->gefragt)')
    && str_contains($suchlauf, 'zurückgestellt'));
$check('Ein abwinkender Indexer wird im Lauf übersprungen',
    str_contains($suchlauf, '$this->ueberlastet[(int) $indexer[\'id\']]'));
$check('Und winken alle ab, endet der Lauf',
    str_contains($suchlauf, 'Alle Indexer winken ab'));

// --- Abwaehlen heisst abwaehlen, nicht loeschen ----------------------------
//
// Die Aufwertungsseite hat zuerst die Knoepfe von «In Bearbeitung» geerbt:
// Löschen, Serie löschen, Aufgeben. Dort ist das richtig — eine Datei fehlt,
// und Loeschen ist die verstaendliche Antwort darauf. Hier waere es die
// falsche: der Eintrag ist versorgt und in Ordnung, das Einzige, was wegkann,
// ist der Wunsch nach etwas Besserem.
echo "\n== Abwählen heisst abwählen\n";

$vorherDateien  = (int) $database->scalar('SELECT COUNT(*) FROM media_file');
$vorherEintrage = (int) $database->scalar('SELECT COUNT(*) FROM media_item');

$serie = (int) $database->scalar("SELECT id FROM media_item WHERE media_type = 'series' LIMIT 1");
$database->execute('UPDATE media_unit SET upgrade_wanted = 0 WHERE item_id = ?', [$serie]);

$check('Die Dateien bleiben unangetastet',
    (int) $database->scalar('SELECT COUNT(*) FROM media_file') === $vorherDateien);
$check('Und der Eintrag auch',
    (int) $database->scalar('SELECT COUNT(*) FROM media_item') === $vorherEintrage);

// Der Unterschied zu «nicht ueberwacht» ist der entscheidende: verschwindet
// die Datei, wird sie weiterhin gesucht.
$check('Überwacht bleibt sie trotzdem',
    (int) $database->scalar('SELECT COUNT(*) FROM media_unit WHERE item_id = ? AND monitored = 0',
        [$serie]) === 0);

$auswahlNachAbwahl = $auswahlAufwertung->invoke($aufwertungsLauf);

$check('Die Aufwertungssuche lässt sie künftig aus',
    (int) $database->scalar(
        "SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id
          WHERE u.item_id = ? AND $auswahlNachAbwahl", [$serie]) === 0);
$check('Und die Ansicht zeigt sie nicht mehr',
    (int) $database->scalar(
        'SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id
          WHERE u.item_id = ? AND ' . \App\Web\Controller\LibraryController::UNTER_WUNSCH,
        [$serie]) === 0);
$check('Dafür steht sie unter «ausgenommen»',
    (int) $database->scalar(
        'SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id
          WHERE u.item_id = ? AND ' . \App\Web\Controller\LibraryController::AUFWERTUNG_AUS,
        [$serie]) > 0);

// Und abgewaehlt heisst auf JEDEM Weg abgewaehlt. Bisher fragte nur die
// Aufwertungssuche; der RSS-Abruf ersetzte die Folgen trotzdem, sobald dort
// eine bessere Fassung auftauchte.
$geschuetzt = $database->one(
    'SELECT u.id, u.number, g.number AS staffel, i.title, i.quality_profile_id
       FROM media_unit u JOIN media_group g ON g.id = u.group_id JOIN media_item i ON i.id = u.item_id
      WHERE u.item_id = ? AND EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)
      ORDER BY u.id LIMIT 1', [$serie]);
$ohneDatei = (int) $database->scalar(
    'SELECT u.id FROM media_unit u
      WHERE u.item_id = ? AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)
      ORDER BY u.id LIMIT 1', [$serie]);
$pruefeAufwertung = new ReflectionMethod(\App\Decision\Specifications::class, 'upgradeable');
$aufwertungsTitel = sprintf('%s.S%02dE%02d.2160p.WEB-DL.DDP5.1.H.265-GRP',
    str_replace(' ', '.', (string) $geschuetzt['title']), $geschuetzt['staffel'], $geschuetzt['number']);
$machAufwertung = static fn (array $einheiten): \App\Decision\ReleaseCandidate
    => new \App\Decision\ReleaseCandidate(
        new \App\Indexer\ReleaseInfo(title: $aufwertungsTitel, downloadUrl: 'd', guid: 'g-aufwertung',
            size: 1, publishedAt: new DateTimeImmutable('-2 days'), indexerId: 1, indexerName: 'A'),
        (new \App\Parser\ReleaseParser())->parse($aufwertungsTitel),
        $database->one('SELECT * FROM media_item WHERE id = ?', [$serie]),
        $einheiten, [],
    );
$aufwertungsProfil = new \App\Domain\QualityProfile(
    $database->one('SELECT * FROM quality_profile WHERE id = ?', [$geschuetzt['quality_profile_id']]), $database);
$aufwertungsRegeln = new \App\Decision\Specifications($database, $config);
$einzeln = $pruefeAufwertung->invoke($aufwertungsRegeln, $machAufwertung([['id' => (int) $geschuetzt['id']]]), $aufwertungsProfil);

$check('Auch der RSS-Weg lässt abgewählte Folgen in Ruhe',
    $einzeln !== null && str_contains($einzeln->reason, 'abgewählt'));
$check('Ein Paket, das eine abgewählte Folge mitbringt, ebenso',
    $ohneDatei === 0 || str_contains((string) $pruefeAufwertung->invoke($aufwertungsRegeln,
        $machAufwertung([['id' => (int) $geschuetzt['id']], ['id' => $ohneDatei]]), $aufwertungsProfil)?->reason, 'abgewählt'));
$check('Eine fehlende Folge allein wird weiter geholt',
    $ohneDatei === 0 || $pruefeAufwertung->invoke($aufwertungsRegeln,
        $machAufwertung([['id' => $ohneDatei]]), $aufwertungsProfil) === null);

// Und zurueck.
$database->execute('UPDATE media_unit SET upgrade_wanted = 1 WHERE item_id = ?', [$serie]);
$wiederFrei = $pruefeAufwertung->invoke($aufwertungsRegeln, $machAufwertung([['id' => (int) $geschuetzt['id']]]), $aufwertungsProfil);
$check('Nach dem Zurücknehmen greift die Sperre nicht mehr',
    $wiederFrei === null || !str_contains($wiederFrei->reason, 'abgewählt'));
$check('Zurücknehmen bringt sie wieder',
    (int) $database->scalar(
        'SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id
          WHERE u.item_id = ? AND ' . \App\Web\Controller\LibraryController::UNTER_WUNSCH,
        [$serie]) > 0);

// Auf der Aufwertungsseite darf kein Loeschknopf stehen.
$seite = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/wanted.twig');

// Der Zweig fuer die Aufwertung reicht von seiner Bedingung bis zu dem Punkt,
// an dem die Knoepfe von «In Bearbeitung» beginnen.
$von = (int) strpos($seite, 'Auf dieser Seite wird nichts geloescht');
$bis = (int) strpos($seite, "filmLoeschen(this)", $von);

$check('Kein Löschknopf im Aufwertungszweig',
    !str_contains(substr($seite, $von, $bis - $von), 'Loeschen(this)'));
$check('Und der Löschzweig hängt an «nicht aufwertung»',
    str_contains(substr($seite, $von, $bis - $von), '{% else %}'));

// --- «lädt» heisst laufend, nicht «lag mal in der Warteschlange» -----------
//
// Ein importierter Auftrag bleibt in der Warteschlangentabelle stehen, samt
// seiner Verknuepfung zur Einheit. Wer die mitzaehlt, zeigt Wochen spaeter
// noch «lädt» an — bei einer Datei, die laengst an Ort und Stelle liegt. Beim
// ersten Tausch fiel genau das auf: der Film war importiert, der Download
// laengst weg, und die Seite behauptete weiter, er lade.
echo "\n== «lädt» heisst laufend\n";

$einheit = (int) $database->scalar(
    'SELECT u.id FROM media_unit u JOIN unit_file uf ON uf.unit_id = u.id LIMIT 1'
);
$eintrag = (int) $database->scalar('SELECT item_id FROM media_unit WHERE id = ?', [$einheit]);
$klient  = (int) $database->scalar('SELECT id FROM download_client LIMIT 1');

if ($klient === 0) {
    $klient = $database->insert('download_client', [
        'name' => 'Testclient', 'implementation' => 'nzbget', 'enabled' => 1,
        'settings' => json_encode(['host' => '127.0.0.1', 'port' => 6789]),
    ]);
}

$laufend = static function (int $einheit) use ($database): int {
    return (int) $database->scalar(
        "SELECT COUNT(*) FROM queue_unit qu
           JOIN queue_item q ON q.id = qu.queue_id
          WHERE qu.unit_id = ? AND q.status NOT IN ('imported', 'failed')",
        [$einheit]
    );
};

foreach (['imported', 'failed'] as $zustand) {
    $q = $database->insert('queue_item', [
        'item_id' => $eintrag, 'download_client_id' => $klient,
        'download_id' => 'alt-' . $zustand, 'title' => 'Alt', 'quality_id' => 3,
        'size' => 1, 'size_left' => 0, 'status' => $zustand,
    ]);
    $database->execute('INSERT INTO queue_unit (queue_id, unit_id) VALUES (?, ?)', [$q, $einheit]);
}

$check('Ein importierter Auftrag lädt nicht mehr', $laufend($einheit) === 0);

$q = $database->insert('queue_item', [
    'item_id' => $eintrag, 'download_client_id' => $klient,
    'download_id' => 'laeuft', 'title' => 'Laufend', 'quality_id' => 3,
    'size' => 1, 'size_left' => 1, 'status' => 'downloading',
]);
$database->execute('INSERT INTO queue_unit (queue_id, unit_id) VALUES (?, ?)', [$q, $einheit]);

$check('Ein laufender dagegen schon', $laufend($einheit) === 1);

// Und die Ansicht darf nicht anders zaehlen als diese Regel.
$ansicht = (string) file_get_contents(dirname(__DIR__) . '/src/Web/Controller/LibraryController.php');

$check('Keine Zählstelle zählt mehr blind mit',
    !str_contains($ansicht, '(SELECT COUNT(*) FROM queue_unit qu WHERE qu.unit_id = u.id) AS queued'));
// Die Bearbeitungsliste zaehlt seit 0.8.30 ueber eine Gruppierung je Folge
// statt ueber vier Unterabfragen je Zeile; auch die nur, was laeuft.
$check('Alle drei zählen nur laufende',
    substr_count($ansicht, "q.status NOT IN (\\'imported\\', \\'failed\\')) AS queued")
    + substr_count($ansicht, "q.status NOT IN ('imported', 'failed')) AS queued")
    + preg_match("/WHERE q\\.status NOT IN \\('imported', 'failed'\\)\\s+GROUP BY qu\\.unit_id\\) offen/", $ansicht) === 3);

$database->execute('DELETE FROM queue_item WHERE item_id = ?', [$eintrag]);

// --- Ein Ausfall wird einmal gemeldet, nicht jede Minute -------------------
//
// Der Abgleich laeuft im Minutentakt. Faellt der Client aus — ein Neustart des
// Rechners genuegt, denn NZBGet laeuft unter Windows oft nicht als Dienst —,
// schrieb er dieselbe Zeile sechzig Mal in der Stunde. Nach einem halben Tag
// stand im Protokoll nichts mehr ausser dieser einen Meldung, und genau die
// Zeilen, die man dann sucht, waren weg.
echo "\n== Ein Ausfall wird einmal gemeldet\n";

$melden  = new ReflectionMethod(\App\Task\Handler\CheckDownloadsTask::class, 'stoerungMelden');
$beendet = new ReflectionMethod(\App\Task\Handler\CheckDownloadsTask::class, 'stoerungBeendet');

$aufgabeText = (string) file_get_contents(
    dirname(__DIR__) . '/src/Task/Handler/CheckDownloadsTask.php'
);

$check('Der Ausfall wird vermerkt', str_contains($aufgabeText, "'client_stoerung_'"));
$check('Und beim zweiten Mal geschwiegen',
    preg_match('/setting\(\$schluessel\) !== null.*?logger->debug/s', $aufgabeText) === 1);
$check('Die Entwarnung räumt den Vermerk weg',
    preg_match('/config->loeschen\(\$schluessel\).*?wieder erreichbar/s', $aufgabeText) === 1);

// Und zwar auch im Zwischenspeicher. Bis 0.8.10 loeschte ein DELETE am
// Speicher der Config vorbei; der Worker benutzt dieselbe Config den ganzen
// Tag, und dort stand der Vermerk weiter: ein zweiter Ausfall blieb stumm, und
// «wieder erreichbar» kam jede Minute.
$geteilt = new Config($database, dirname(__DIR__) . '/config/config.php');
$abgleich = new \App\Task\Handler\CheckDownloadsTask($database, $geteilt, new Logger($database, 'probe', false));
$probeClient = ['id' => 9999, 'name' => 'Probeclient'];
$zaehle = static fn (string $muster): int => (int) $database->scalar(
    'SELECT COUNT(*) FROM app_log WHERE message LIKE ?', [$muster]
);

$melden->invoke($abgleich, $probeClient, 'Zeitüberschreitung');
$beendet->invoke($abgleich, $probeClient);
$beendet->invoke($abgleich, $probeClient);
$melden->invoke($abgleich, $probeClient, 'Zeitüberschreitung');

$check('Ein zweiter Ausfall wird wieder gemeldet', $zaehle('Probeclient nicht erreichbar%') === 2);
$check('Die Entwarnung kommt einmal, nicht bei jedem Lauf', $zaehle('Probeclient ist wieder erreichbar%') === 1);
$beendet->invoke($abgleich, $probeClient);
$geteilt->loeschen('client_stoerung_9999');
$check('Kein Vermerk bleibt liegen',
    (int) $database->scalar("SELECT COUNT(*) FROM config WHERE name = 'client_stoerung_9999'") === 0);

// Der Worker liest die Einstellungen vor jedem Auftrag neu.
$geteilt->saveSetting('probe_wert', 'alt');
$database->execute("UPDATE config SET value = 'neu' WHERE name = 'probe_wert'");
$vorher = $geteilt->setting('probe_wert');
$geteilt->neuLaden();
$check('Nach neuLaden() gilt, was in der Tabelle steht', [$vorher, $geteilt->setting('probe_wert')] === ['alt', 'neu']);
$geteilt->loeschen('probe_wert');
$check('Und der Worker ruft es vor jedem Auftrag auf',
    preg_match('/\$config->neuLaden\(\);.*?new \$tasks\[\$name\]/s',
        (string) file_get_contents(dirname(__DIR__) . '/bin/worker.php')) === 1);

// Und die Zugangsdaten: NZBGet laesst sich auch ohne Anmeldung betreiben, dann
// stehen die Felder gar nicht in den Einstellungen.
$check('Ein Client ohne Anmeldung wirft keine Warnungen',
    str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Download/NzbgetClient.php'),
        "(\$this->settings['username'] ?? '')"));

// --- Was läuft unverschlüsselt? -------------------------------------------
//
// Die Frage laesst sich nicht an einer Stelle beantworten: die Daten laufen
// vom Browser zu Foyer, von Foyer zu den Indexern, von Foyer zum Client — und
// vom Client zum Newsserver. Die letzte Strecke ist die einzige, ueber die der
// Inhalt selbst geht, und ausgerechnet die kann Foyer nicht sehen. Also wird
// der Client nach seinen eigenen Einstellungen gefragt.
echo "\n== Was läuft unverschlüsselt\n";

final class NzbgetConfigHttp implements \App\Core\HttpClientInterface
{
    public function postJson(string $u, array $p, array $h = []): \App\Core\HttpResponse
    {
        return new \App\Core\HttpResponse(200, json_encode(['result' => [
            ['Name' => 'Server1.Host', 'Value' => 'news.example.net'],
            ['Name' => 'Server1.Port', 'Value' => '563'],
            ['Name' => 'Server1.Encryption', 'Value' => 'yes'],
            ['Name' => 'Server2.Host', 'Value' => 'alt.example.net'],
            ['Name' => 'Server2.Port', 'Value' => '119'],
            ['Name' => 'Server2.Encryption', 'Value' => 'no'],
            // Ein stillgelegter Server sagt nichts ueber die laufenden aus.
            ['Name' => 'Server3.Host', 'Value' => 'abgeschaltet.example'],
            ['Name' => 'Server3.Active', 'Value' => 'no'],
            ['Name' => 'SecureControl', 'Value' => 'no'],
            ['Name' => 'Server1.Password', 'Value' => 'geheim'],
        ]]), 'application/json');
    }

    public function get(string $u, array $q = [], array $h = []): \App\Core\HttpResponse
    {
        return new \App\Core\HttpResponse(200, '{}', 'application/json');
    }

    public function postForm(string $u, array $q, array|string $f, array $h = []): \App\Core\HttpResponse
    {
        return new \App\Core\HttpResponse(405, '', 'text/plain');
    }
}

$verbindungen = (new \App\Download\NzbgetClient(
    new NzbgetConfigHttp(), ['host' => '127.0.0.1', 'port' => 6789]
))->verbindungen();

$check('Der verschlüsselte Newsserver wird erkannt',
    ($verbindungen[0]['stufe'] ?? null) === 'ok', $verbindungen[0]['name'] ?? 'keiner');
$check('Der unverschlüsselte auch', ($verbindungen[1]['stufe'] ?? null) === 'warn');
$check('Ein stillgelegter Server zählt nicht mit', count($verbindungen) === 3,
    count($verbindungen) . ' Zeilen');
$check('Die eigene Steuerung kommt dazu',
    str_contains($verbindungen[2]['name'] ?? '', 'Steuerung'));
// Auf demselben Rechner ist eine unverschluesselte Steuerung ein Hinweis und
// kein offener Punkt: die Verbindung verlaesst die Maschine nicht. Diese
// Unterscheidung kann nur der Client treffen, der seinen Host kennt.
$check('Und zählt lokal nicht als offener Punkt',
    ($verbindungen[2]['stufe'] ?? null) === 'hinweis', $verbindungen[2]['stufe'] ?? '?');

$ueberNetz = (new \App\Download\NzbgetClient(
    new NzbgetConfigHttp(), ['host' => '192.168.1.30', 'port' => 6789]
))->verbindungen();

$check('Über das Netz dagegen schon',
    ($ueberNetz[2]['stufe'] ?? null) === 'warn', $ueberNetz[2]['stufe'] ?? '?');

// Kennwoerter stehen in derselben Antwort. Sie haben in Foyer nichts verloren.
$check('Kein Kennwort wandert mit',
    !str_contains(json_encode($verbindungen), 'geheim'));

// Und der Weg, der das alles zusammenträgt.
$sicherheit = (string) file_get_contents(
    dirname(__DIR__) . '/src/Web/Controller/SettingsController.php'
);

$check('Die Seite fragt alle vier Strecken ab',
    str_contains($sicherheit, 'sicherheitFoyer')
    && str_contains($sicherheit, 'sicherheitIndexer')
    && str_contains($sicherheit, 'sicherheitClients')
    && str_contains($sicherheit, 'sicherheitQuellen'));
$check('Nur Verwalter dürfen sie sehen',
    preg_match('/function sicherheit\(\).*?requireRole\(\x27admin\x27\)/s', $sicherheit) === 1);
// Ein Hinweis ist kein offener Punkt: «unverschlüsselt, aber auf demselben
// Rechner» gehoert nicht auf eine Liste zum Abarbeiten.
$check('Gezählt wird nur, was wirklich offen ist',
    preg_match('/\x27offen\x27.*?stufe.*?===\s*\x27warn\x27/s', $sicherheit) === 1);

// --- Zweimal derselbe Zugriff ---------------------------------------------
//
// Von Hand angestossen, abgebrochen, und gleich darauf greift die
// selbsttaetige Suche nach demselben Release: der Client gibt fuer dasselbe
// NZB dieselbe Kennung zurueck. Foyer legte daraufhin einen zweiten Eintrag
// an, lief in den doppelten Schluessel und schrieb einen Fehler ins Protokoll
// — obwohl alles seinen Gang ging und der Download lief.
echo "\n== Zweimal derselbe Zugriff\n";

$greifText = (string) file_get_contents(dirname(__DIR__) . '/src/Download/GrabService.php');

$check('Vor dem Anlegen wird nachgesehen',
    preg_match('/SELECT id, item_id, status\s+FROM queue_item\s+WHERE download_client_id = \? AND download_id = \?/', $greifText) === 1);
$check('Der bekannte Auftrag wird zusammengeführt',
    str_contains($greifText, 'function zusammenfuehren'));
// Und auch dann noch, wenn zwei Laeufe sich ueberholen: zwischen Abfrage und
// Schreiben kann der andere den Eintrag angelegt haben.
$check('Auch beim Wettlauf zweier Läufe',
    substr_count($greifText, 'SELECT id, item_id, status') === 2);
// Beide Male muss der Status mitgelesen werden: ohne ihn laesst sich ein
// erledigter Auftrag nicht von einem laufenden unterscheiden.
$check('Und beide Male mit Blick auf den Status',
    substr_count($greifText, '$this->kennungPruefen(') === 2);

$zusammen = new ReflectionMethod(\App\Download\GrabService::class, 'zusammenfuehren');

$dienst = new \App\Download\GrabService($database, new \App\Core\Logger($database, 'test', false));

$eintragId = (int) $database->scalar("SELECT id FROM media_item WHERE media_type = 'series' LIMIT 1");
$einheitId = (int) $database->scalar('SELECT id FROM media_unit WHERE item_id = ? LIMIT 1', [$eintragId]);
$klientId  = (int) $database->scalar('SELECT id FROM download_client LIMIT 1');
// Am Ende wird nur weggeraeumt, was dieser Abschnitt anlegt. Frueher traf es
// alle Auftraege des Clients, auch die echten aus dem RSS-Abruf oben, und
// import_test.php fand danach eine leere Warteschlange.
$ersterEigenerAuftrag = (int) $database->scalar('SELECT COALESCE(MAX(id), 0) FROM queue_item') + 1;

if ($klientId === 0) {
    $klientId = $database->insert('download_client', [
        'name' => 'Testclient', 'implementation' => 'nzbget', 'enabled' => 1,
        'settings' => json_encode(['host' => '127.0.0.1', 'port' => 6789]),
    ]);
}

$auftragId = $database->insert('queue_item', [
    'item_id' => $eintragId, 'download_client_id' => $klientId, 'download_id' => 'doppelt-1',
    'title' => 'Tin.Story.1995.UHD.BluRay.2160p.Remux-TvX', 'quality_id' => 21,
    'size' => 1, 'size_left' => 1, 'status' => 'queued',
]);

$machKandidat = static function (int $item) use ($einheitId): \App\Decision\ReleaseCandidate {
    return new \App\Decision\ReleaseCandidate(
        new \App\Indexer\ReleaseInfo(
            title: 'Tin.Story.1995.UHD.BluRay.2160p.Remux-TvX', downloadUrl: 'd', guid: 'g',
            size: 1, publishedAt: new DateTimeImmutable('-2 days'), indexerId: 1, indexerName: 'A',
        ),
        (new \App\Parser\ReleaseParser())->parse('Tin.Story.1995.UHD.BluRay.2160p.Remux-TvX'),
        ['id' => $item, 'media_type' => 'series'],
        [['id' => $einheitId]],
        [],
    );
};

$zurueck = $zusammen->invoke($dienst, $machKandidat($eintragId),
    ['id' => $auftragId, 'item_id' => $eintragId], ['name' => 'Testclient'], 'doppelt-1');

$check('Es entsteht kein zweiter Auftrag', $zurueck === $auftragId);
$check('Und die Folge hängt am vorhandenen',
    (int) $database->scalar('SELECT COUNT(*) FROM queue_unit WHERE queue_id = ? AND unit_id = ?',
        [$auftragId, $einheitId]) === 1);

// Traegt der Client zwei verschiedene Inhalte unter derselben Kennung, wird
// nichts angehaengt: das aufzuloesen ist nicht Sache eines Zugriffs.
$andererId = (int) $database->scalar(
    "SELECT id FROM media_item WHERE id <> ? LIMIT 1", [$eintragId]);

$zusammen->invoke($dienst, $machKandidat($andererId),
    ['id' => $auftragId, 'item_id' => $eintragId], ['name' => 'Testclient'], 'doppelt-1');

$check('Ein fremder Eintrag wird nicht angehängt',
    (int) $database->scalar('SELECT COUNT(*) FROM queue_unit WHERE queue_id = ?', [$auftragId]) === 1);

$database->execute('DELETE FROM queue_item WHERE id = ?', [$auftragId]);

// --- NZBGet vergibt seine Kennungen wieder von vorn -------------------------
//
// Die NZBID kommt aus einem Zaehler, den NZBGet neben Warteschlange und
// Verlauf fuehrt. Wird der Verlauf geleert, faengt der Zaehler klein an und
// vergibt Nummern, die Foyer noch kennt: erledigte Auftraege bleiben vierzehn
// Tage stehen, und der Schluessel uq_queue_download gilt fuer alle Zeilen.
//
// Foyer hielt den neuen Download dann fuer den alten — legte nichts an,
// haengte nichts an, meldete Erfolg und schrieb trotzdem «geholt» in den
// Verlauf. In der Oberflaeche stand ein Zugriff, den es in der Warteschlange
// nicht gab; NZBGet lud, und ProcessImports sah nie etwas davon.
echo "\n== Eine wiederverwendete Kennung\n";

$pruefe = new ReflectionMethod(\App\Download\GrabService::class, 'kennungPruefen');
$dienst2 = new \App\Download\GrabService($database, new \App\Core\Logger($database, 'test', false));

$erledigtId = $database->insert('queue_item', [
    'item_id' => $eintragId, 'download_client_id' => $klientId, 'download_id' => '7',
    'title' => 'Alt.Und.Laengst.Importiert-GRP', 'quality_id' => 9,
    'size' => 1, 'size_left' => 0, 'status' => 'imported',
]);

$frei = $pruefe->invoke($dienst2,
    ['id' => $erledigtId, 'item_id' => $eintragId, 'status' => 'imported'],
    ['name' => 'Testclient'], '7');

$check('Ein erledigter Auftrag blockiert die Kennung nicht', $frei === null);
$check('Seine Zeile bleibt erhalten',
    (int) $database->scalar('SELECT COUNT(*) FROM queue_item WHERE id = ?', [$erledigtId]) === 1);
$check('Nur die Kennung wird freigegeben',
    (string) $database->scalar('SELECT download_id FROM queue_item WHERE id = ?', [$erledigtId])
        === 'erledigt-' . $erledigtId);
$check('Und der Schlüssel nimmt den neuen Auftrag an',
    $database->insert('queue_item', [
        'item_id' => $eintragId, 'download_client_id' => $klientId, 'download_id' => '7',
        'title' => 'Neu.Und.Laedt.Gerade-GRP', 'quality_id' => 9,
        'size' => 1, 'size_left' => 1, 'status' => 'queued',
    ]) > 0);

// Ein laufender Auftrag dagegen meint die Kennung wirklich: da wird nichts
// freigegeben, sondern zusammengefuehrt.
$laeuftId = $database->insert('queue_item', [
    'item_id' => $eintragId, 'download_client_id' => $klientId, 'download_id' => '8',
    'title' => 'Laeuft.Noch-GRP', 'quality_id' => 9,
    'size' => 1, 'size_left' => 1, 'status' => 'downloading',
]);

$laufend = $pruefe->invoke($dienst2,
    ['id' => $laeuftId, 'item_id' => $eintragId, 'status' => 'downloading'],
    ['name' => 'Testclient'], '8');

$check('Ein laufender Auftrag behält seine Kennung', is_array($laufend));
$check('Und sie steht unverändert in der Zeile',
    (string) $database->scalar('SELECT download_id FROM queue_item WHERE id = ?', [$laeuftId]) === '8');

$database->execute(
    'DELETE FROM queue_item WHERE download_client_id = ? AND id >= ?',
    [$klientId, $ersterEigenerAuftrag]
);

// --- Aufräumen: erledigte Aufträge bleiben nicht ewig ----------------------
//
// Importierte Auftraege standen fuer immer in der Warteschlangentabelle. Was
// sie erzaehlen, steht laengst im Verlauf; in der Warteschlange sind sie nur
// noch Ballast, den jede Abfrage mitliest — und die Tabelle wuchs unbegrenzt.
echo "\n== Erledigte Aufträge werden aufgeräumt\n";

$wartung = (string) file_get_contents(
    dirname(__DIR__) . '/src/Task/Handler/HousekeepingTask.php'
);

$check('Erledigte Aufträge haben eine Frist',
    str_contains($wartung, "'auftraege_fertig' => 14"));
$check('Und werden nach dieser Frist entfernt',
    preg_match("/DELETE FROM queue_item WHERE status = 'imported'/", $wartung) === 1);

// Die Verknuepfungen zu den Folgen muessen mitgehen, sonst bleiben Waisen.
$regel = (string) $database->scalar(
    "SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'queue_unit'
        AND CONSTRAINT_NAME = 'fk_qu_queue'"
);

$check('Die Verknüpfungen gehen mit', $regel === 'CASCADE', $regel);

// Und der Index, der die Liste bedient, solange die Aufträge noch da sind.
$indizes = array_column($database->all(
    "SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'queue_item'"
), 'INDEX_NAME');

$check('Die Warteschlangenliste hat einen Index', in_array('ix_queue_liste', $indizes, true));
// Zwei Indizes fuer dieselbe Frage kosten bei jedem Schreiben doppelt.
$check('Der alte auf status allein ist weg', !in_array('ix_queue_status', $indizes, true));

// --- Formate: was die Qualitätsstufe nicht sagt ---------------------------
//
// «WEBDL-2160p» kennt Aufloesung und Quelle, und damit hoert es auf. Ob eine
// deutsche Tonspur dabei ist, ob sie synchronisiert ist, ob Atmos draufsteht:
// das steht im Namen und war Foyer bisher gleichgueltig. Zwei Fassungen
// derselben Stufe waren gleichwertig, und genommen wurde, was zuerst kam.
echo "\n== Formate bewerten, was im Namen steht\n";

$database->execute('DELETE FROM profile_format_score');
$database->execute('DELETE FROM custom_format');

$profilId = (int) $database->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');

$deutsch = $database->insert('custom_format', ['name' => 'Deutsche Tonspur',
    'specifications' => json_encode(['begriffe' => ['german', 'deutsch']])]);
$atmos = $database->insert('custom_format', ['name' => 'Atmos',
    'specifications' => json_encode(['begriffe' => ['atmos', 'truehd']])]);
$ohneSynchro = $database->insert('custom_format', ['name' => 'Ohne Synchro',
    'specifications' => json_encode(['begriffe' => ['dubbed'], 'negiert' => true])]);

foreach ([[$deutsch, 100], [$atmos, 30], [$ohneSynchro, 10]] as [$id, $punkte]) {
    $database->execute(
        'INSERT INTO profile_format_score (profile_id, format_id, score) VALUES (?, ?, ?)',
        [$profilId, $id, $punkte]
    );
}

$bewertung = new \App\Decision\Formatbewertung($database);

$check('Ein Begriff im Namen zählt',
    $bewertung->punkte('Morrow.2026.German.DL.1080p.WEB.h264-LiNEAL', $profilId) === 110,
    (string) $bewertung->punkte('Morrow.2026.German.DL.1080p.WEB.h264-LiNEAL', $profilId));
$check('Mehrere Formate summieren sich',
    $bewertung->punkte('K2.2025.German.Atmos.DL.2160p.WEB', $profilId) === 140,
    (string) $bewertung->punkte('K2.2025.German.Atmos.DL.2160p.WEB', $profilId));

// Ein negiertes Format trifft, wenn KEINER seiner Begriffe vorkommt: «ohne
// Synchro» ist genauso eine Aussage wie «mit Atmos».
$check('Ein negiertes Format trifft bei Abwesenheit',
    $bewertung->punkte('K2.2025.German.Dubbed.DL.2160p.WEB', $profilId) === 100,
    (string) $bewertung->punkte('K2.2025.German.Dubbed.DL.2160p.WEB', $profilId));
$check('Ohne passenden Begriff bleibt es bei null',
    $bewertung->punkte('Nebelkind.2024.Dubbed.1080p.BluRay', $profilId) === 0);

// Gross- und Kleinschreibung darf nicht entscheiden.
$check('Die Schreibweise spielt keine Rolle',
    $bewertung->punkte('MORROW.2026.GERMAN.DL.1080p', $profilId) === 110);

// Und die Namen der Treffer.
$namen = array_column($bewertung->treffer('K2.2025.German.Atmos.DL.2160p.WEB'), 'name');
$check('Die Treffer lassen sich benennen',
    $namen === ['Atmos', 'Deutsche Tonspur', 'Ohne Synchro'], implode('|', $namen));

// Die Untergrenze am Profil: was darunter liegt, kommt gar nicht in Frage.
$database->execute('UPDATE quality_profile SET min_format_score = 50 WHERE id = ?', [$profilId]);

$profil = new \App\Domain\QualityProfile(
    $database->one('SELECT * FROM quality_profile WHERE id = ?', [$profilId]), $database
);

$check('Das Profil kennt seine Untergrenze', $profil->mindestpunkte() === 50);
$check('Und seine Kennung', $profil->id() === $profilId);

$formateStimmen = new ReflectionMethod(\App\Decision\Specifications::class, 'formateStimmen');

$machKandidat = static fn (string $titel): \App\Decision\ReleaseCandidate
    => new \App\Decision\ReleaseCandidate(
        new \App\Indexer\ReleaseInfo(title: $titel, downloadUrl: 'd', guid: 'g', size: 1,
            publishedAt: new DateTimeImmutable('-2 days'), indexerId: 1, indexerName: 'A'),
        (new \App\Parser\ReleaseParser())->parse($titel),
        ['id' => 1, 'media_type' => 'movie'], [], [],
    );

$regeln = new \App\Decision\Specifications($database, $config);

$check('Genug Punkte werden angenommen',
    $formateStimmen->invoke($regeln, $machKandidat('Morrow.2026.German.DL.1080p'), $profil) === null);
$check('Zu wenige werden abgelehnt',
    $formateStimmen->invoke($regeln, $machKandidat('Nebelkind.2024.Dubbed.1080p'), $profil) !== null);

$database->execute('UPDATE quality_profile SET min_format_score = 0 WHERE id = ?', [$profilId]);

// Die Kennung des Indexers gegen die des Eintrags.
$kennungStimmt = new ReflectionMethod(\App\Decision\Specifications::class, 'kennungStimmt');

$mitKennung = static fn (array $release, array $eintrag): \App\Decision\ReleaseCandidate
    => new \App\Decision\ReleaseCandidate(
        new \App\Indexer\ReleaseInfo(...[
            'title' => 'Nebelkind.2024.1080p', 'downloadUrl' => 'd', 'guid' => 'g', 'size' => 1,
            'publishedAt' => new DateTimeImmutable('-2 days'), 'indexerId' => 1, 'indexerName' => 'A',
            ...$release,
        ]),
        (new \App\Parser\ReleaseParser())->parse('Nebelkind.2024.1080p'),
        ['id' => 1, 'media_type' => 'movie', ...$eintrag], [], [],
    );

$check('Gleiche TMDB-Kennung passt',
    $kennungStimmt->invoke($regeln, $mitKennung(['tmdbId' => 426063], ['tmdb_id' => 426063])) === null);
$check('Andere TMDB-Kennung wird abgelehnt',
    $kennungStimmt->invoke($regeln, $mitKennung(['tmdbId' => 616], ['tmdb_id' => 426063]))?->source === 'Kennung');
$check('IMDb mit und ohne «tt» ist dieselbe',
    $kennungStimmt->invoke($regeln, $mitKennung(['imdbId' => '5040012'], ['imdb_id' => 'tt5040012'])) === null);
$check('Andere IMDb-Kennung wird abgelehnt',
    $kennungStimmt->invoke($regeln, $mitKennung(['imdbId' => '0013442'], ['imdb_id' => 'tt5040012'])) !== null);
$check('Andere TVDB-Kennung wird abgelehnt',
    $kennungStimmt->invoke($regeln, $mitKennung(['tvdbId' => 81189], ['tvdb_id' => 280619])) !== null);
$check('Schweigt der Indexer, entscheidet der Name',
    $kennungStimmt->invoke($regeln, $mitKennung([], ['tmdb_id' => 426063, 'imdb_id' => 'tt5040012'])) === null);
$check('Eine 0 vom Indexer heisst «unbekannt»',
    $kennungStimmt->invoke($regeln, $mitKennung(['tmdbId' => 0, 'tvdbId' => 0], ['tmdb_id' => 426063])) === null);
$check('Ein Eintrag ohne Kennung lehnt nichts ab',
    $kennungStimmt->invoke($regeln, $mitKennung(['tmdbId' => 616], [])) === null);

$check('Ohne Untergrenze lehnt nichts ab',
    $formateStimmen->invoke($regeln,
        $machKandidat('Nebelkind.2024.Dubbed.1080p'),
        new \App\Domain\QualityProfile(
            $database->one('SELECT * FROM quality_profile WHERE id = ?', [$profilId]), $database
        )) === null);

// Und bei gleicher Stufe entscheiden sie die Auswahl.
$auswahl = (string) file_get_contents(
    dirname(__DIR__) . '/src/Task/Handler/AbstractAcquisitionTask.php'
);

$check('Bei gleicher Stufe entscheiden die Formate',
    preg_match('/byRevision.*?byFormat = \$this->formate\(\)->punkte/s', $auswahl) === 1);

echo "\n== Warten vor dem Zugriff\n";

// Der Mechanismus gab es seit dem Grundschema; einstellen liess er sich nie,
// weil die Tabelle leer war und die Frist damit immer null.
$verzoegerung = $database->one('SELECT * FROM delay_profile ORDER BY `order` ASC LIMIT 1');

$check('Es gibt eine Zeile zum Einstellen', $verzoegerung !== null);
$check('Und sie steht auf null Minuten', (int) $verzoegerung['usenet_delay'] === 0);

// Die Ausnahme wird jetzt gelesen statt fest angenommen.
$check('Die Ausnahme kommt aus der Einstellung',
    str_contains($auswahl, "bypass_if_highest_quality"));

// --- Die Zugriffsgrenze ist die knappere -----------------------------------
//
// Ein Indexer zaehlt Zugriffe getrennt von Abfragen, und meist viel knapper:
// bei einem Indexer etwa fuenf in 24 Stunden gegenueber hundert Abfragen. Im
// Protokoll stand dann «Übergabe an SABnzbd fehlgeschlagen (HTTP 429)» — und
// man suchte den Fehler beim Download-Client, dabei lag er beim Indexer.
//
// Schlimmer: jeder weitere Versuch zaehlte dort mit. Wer alle paar Minuten
// erneut greift, haelt sich die Grenze selbst offen.
echo "\n== Die Zugriffsgrenze ist die knappere\n";

$greifQuelle = (string) file_get_contents(dirname(__DIR__) . '/src/Download/GrabService.php');

$check('Vor dem Zugriff wird die Grenze geprüft',
    str_contains($greifQuelle, 'erschoepft($indexer, \App\Indexer\Anfragezaehler::ZUGRIFF)'));

// Gezaehlt wird aber erst NACH dem Zugriff. Der Anbieter zaehlt eine
// ausgelieferte NZB-Datei; ein mit 429 abgewiesener Versuch hat nichts
// ausgeliefert und steht dort nicht in der Statistik. Foyer zaehlte ihn
// trotzdem und blockierte sich selbst: das Konto sagte «0 von 5», Foyer «8
// erreicht».
$check('Gezählt wird erst nach dem gelungenen Zugriff',
    strpos($greifQuelle, 'Erst jetzt zaehlen, nicht vorher')
    > strpos($greifQuelle, '$downloadId = $client->add('));
$check('Und der Titel bleibt dabei vorgemerkt',
    str_contains($greifQuelle, 'bleibt vorgemerkt'));
$check('Eine Absage setzt den Indexer aus',
    preg_match('/IndexerUeberlastet(\|[\\\\\w]+)* \\$absage.*?markFailure/s', $greifQuelle) === 1);
// Sie ist eine Warnung, kein Fehler: es ist nichts kaputt, es ist nur alle.
$check('Sie steht als Warnung im Protokoll, nicht als Fehler',
    preg_match('/IndexerUeberlastet(\|[\\\\\w]+)* \$absage.*?logger->warn/s', $greifQuelle) === 1);

// Und die Clients unterscheiden eine Absage von einem echten Fehlschlag; die
// Pruefung sitzt seit 0.6.6 in NzbAbruf. Seit 0.8.30 ruft sie die gemeinsame
// Grundklasse beim Holen der NZB auf, und beide Clients holen sie dort.
$check('Die Grundklasse prüft die NZB auf eine Absage', str_contains(
    (string) file_get_contents(dirname(__DIR__) . '/src/Download/AbstractDownloadClient.php'),
    'NzbAbruf::pruefe($nzb)'
));
foreach (['NzbgetClient', 'SabnzbdClient'] as $klient) {
    $quelle = (string) file_get_contents(dirname(__DIR__) . '/src/Download/' . $klient . '.php');
    $check(
        sprintf('%s erkennt die Absage beim NZB-Abruf', $klient),
        str_contains($quelle, 'extends AbstractDownloadClient')
        && str_contains($quelle, '$this->nzbMitKennwort($release)')
        && !str_contains($quelle, '$this->http->get($release->downloadUrl)')
    );
}

$zaehlerGrenze = new \App\Indexer\Anfragezaehler($database);
$grenzId = $database->insert('indexer', ['name' => 'Knapp bei Kasse', 'implementation' => 'newznab',
    'priority' => 40, 'grab_limit' => 2,
    'settings' => json_encode(['url' => 'https://knapp.test', 'api_key' => 'k'])]);

$zaehlerGrenze->zaehle($grenzId, \App\Indexer\Anfragezaehler::ZUGRIFF);
$zeileKnapp = $database->one('SELECT * FROM indexer WHERE id = ?', [$grenzId]);

$check('Ein Zugriff unter der Grenze ist erlaubt',
    (new \App\Indexer\Anfragezaehler($database))
        ->erschoepft($zeileKnapp, \App\Indexer\Anfragezaehler::ZUGRIFF) === false);

$zaehlerGrenze->zaehle($grenzId, \App\Indexer\Anfragezaehler::ZUGRIFF);

$check('Der zweite füllt sie',
    (new \App\Indexer\Anfragezaehler($database))
        ->erschoepft($zeileKnapp, \App\Indexer\Anfragezaehler::ZUGRIFF) === true);
// Abfragen bleiben davon unberuehrt: zwei Grenzen, zwei Zaehler.
$check('Die Abfragen bleiben davon unberührt',
    (new \App\Indexer\Anfragezaehler($database))->stand($grenzId) === 0);

$database->execute('DELETE FROM indexer WHERE id = ?', [$grenzId]);

// --- Kennwörter für verschlüsselte Archive ---------------------------------
//
// Manche Releases liegen in einem kennwortgeschuetzten RAR. Das Kennwort ist
// dabei kein Geheimnis — es steht offen dabei, nur an wechselnden Stellen. Wer
// es nicht mitliefert, laedt sechzig Gigabyte und kann sie nicht oeffnen.
//
// Kein Kennwort durchzureichen und ein anderes Release zu suchen waere die
// teure Antwort: der Download war ja schon da.
echo "\n== Kennwörter für verschlüsselte Archive\n";

$nzbMitKennwort = '<?xml version="1.0"?><nzb xmlns="http://www.newzbin.com/DTD/2003/nzb">'
    . '<head><meta type="password">geheim123</meta><meta type="category">Movies</meta></head>'
    . '<file subject="x"/></nzb>';

// 1. Die NZB-Datei selbst. Das Format sieht dafuer ein Kopffeld vor, und das
//    ist die verlaesslichste Quelle: sie kommt vom Anbieter.
$check('Das Kennwort steht in der NZB',
    \App\Download\Kennwort::ausNzb($nzbMitKennwort) === 'geheim123');
$check('Eine NZB ohne Kopffeld liefert keins',
    \App\Download\Kennwort::ausNzb('<nzb><file subject="x"/></nzb>') === null);
// Kaputtes XML darf keinen Fehler werfen, sondern nur nichts liefern.
$check('Und kaputtes XML ebenfalls nicht',
    \App\Download\Kennwort::ausNzb('<nzb><head><meta') === null);

// 2. Der Releasename. So machen es SABnzbd und NZBGet seit jeher.
$check('Das Kennwort steht im Namen',
    \App\Download\Kennwort::ausName('Film.2024.German{{tollesPW}}') === 'tollesPW');
// Die Klammern gehoeren nicht in den Dateinamen — sonst steht das Kennwort
// spaeter im Regal.
$check('Der Name wird davon befreit',
    \App\Download\Kennwort::ohneKennwort('Film.2024.German{{tollesPW}}') === 'Film.2024.German');

// Nur das Kennwort, ohne Herkunft: so fragen die Pruefungen hier.
$kennwortAus = static fn (string $nzb, string $name, array $merkmale = []): ?string
    => \App\Download\Kennwort::findeMitQuelle($nzb, $name, $merkmale)['kennwort'] ?? null;

// 3. Das Merkmal des Indexers. «1» heisst dort nur «ist geschuetzt».
$check('Ein Merkmal «1» ist kein Kennwort',
    $kennwortAus('<nzb/>', 'Film.2024', ['password' => '1']) === null);
$check('Ein echtes Merkmal schon',
    $kennwortAus('<nzb/>', 'Film.2024', ['password' => 'abc']) === 'abc');

// Die Reihenfolge: die NZB gewinnt gegen den Namen.
$check('Die NZB gewinnt gegen den Namen',
    $kennwortAus($nzbMitKennwort, 'Film{{ausDemNamen}}') === 'geheim123');

// Die Liste als Rueckfall. Kommentare und Leerzeilen fliegen raus, Dubletten
// auch — sonst probiert Foyer dasselbe zweimal und haelt es fuer zwei Versuche.
$liste = \App\Download\Kennwort::liste("erstes\n# ein Kommentar\n  zweites  \n\nerstes\ndrittes");

$check('Die Liste wird aufgeräumt', $liste === ['erstes', 'zweites', 'drittes']);
$check('Das erste ist noch unbenutzt',
    \App\Download\Kennwort::naechstes($liste, []) === 'erstes');
$check('Danach kommt das nächste',
    \App\Download\Kennwort::naechstes($liste, ['erstes', 'zweites']) === 'drittes');
$check('Und irgendwann ist die Liste durch',
    \App\Download\Kennwort::naechstes($liste, $liste) === null);

// Und die Clients geben es weiter.
foreach (['NzbgetClient' => '*unpack:password', 'SabnzbdClient' => 'name=\\"password\\"'] as $klient => $spur) {
    $quelle = (string) file_get_contents(dirname(__DIR__) . '/src/Download/' . $klient . '.php');

    $check(sprintf('%s reicht das Kennwort durch', $klient), str_contains($quelle, $spur));
    $check(sprintf('%s nimmt die Klammern aus dem Dateinamen', $klient),
        str_contains($quelle, 'Kennwort::ohneKennwort'));
}

// Liegt im Ablageordner keine Videodatei, ist das Archiv meist verschluesselt.
// Dann ist die erste Frage: welches Kennwort ging mit — und woher kam es? «Aus
// der NZB» ist eine Angabe des Anbieters, «aus der Liste» ein Versuch auf gut
// Glueck.
$mitQuelle = \App\Download\Kennwort::findeMitQuelle($nzbMitKennwort, 'Film.2024');

// Der vierte Weg, den SABnzbd «x-dnzb-password» nennt: manche Indexer legen das
// Kennwort beim Abruf in die Kopfzeilen, nicht in die Datei. Foyers Antwort trug
// bis hierher nur Status, Rumpf und Inhaltstyp — ein Kennwort, das mitgeliefert
// wird und im Papierkorb landet, ist die aergerlichste Sorte fehlender Auskunft.
$mitKopfzeile = new \App\Core\HttpResponse(
    200, '<nzb/>', 'application/x-nzb', ['x-dnzb-password' => 'ausDerKopfzeile']
);

$ausKopf = \App\Download\Kennwort::findeMitQuelle('<nzb/>', 'Film', [], $mitKopfzeile);

$check('Das Kennwort kann aus der Kopfzeile kommen',
    $ausKopf !== null && $ausKopf['kennwort'] === 'ausDerKopfzeile'
    && $ausKopf['quelle'] === 'kopfzeile');
// HTTP-Kopfzeilen sind ohne Ruecksicht auf Gross- und Kleinschreibung zu lesen.
$check('Und wird unabhaengig von der Schreibweise gefunden',
    (new \App\Core\HttpResponse(200, '', '', ['x-dnzb-password' => 'x']))
        ->header('X-DNZB-Password') === 'x');
$check('Ohne Kopfzeile aendert sich nichts',
    \App\Download\Kennwort::findeMitQuelle('<nzb/>', 'Film', [],
        new \App\Core\HttpResponse(200, '<nzb/>', 'application/x-nzb')) === null);

$check('Das Kennwort kommt mit seiner Herkunft',
    $mitQuelle !== null && $mitQuelle['quelle'] === 'nzb',
    (string) ($mitQuelle['quelle'] ?? 'keins'));

$ausName = \App\Download\Kennwort::findeMitQuelle('<nzb/>', 'Film{{ausDemNamen}}');

$check('Aus dem Namen ebenso',
    $ausName !== null && $ausName['quelle'] === 'name' && $ausName['kennwort'] === 'ausDemNamen');
$check('Ohne Fund bleibt es leer',
    \App\Download\Kennwort::findeMitQuelle('<nzb/>', 'Film.2024') === null);

$check('Der Auftrag hält es fest',
    str_contains($greifText, "'unpack_password'    => \$benutzt === null"));
$check('Und die Warteschlange zeigt es',
    str_contains(\App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/queue.twig'),
        'entry.unpack_password'));
$check('Am Telefon ebenfalls',
    str_contains(\App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/handy/queue.twig'),
        'entry.unpack_password'));
$check('Und es steht auch da, wenn keines mitging',
    str_contains(\App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/queue.twig'),
        'Kein Kennwort übergeben'));
// Leer heisst «nicht vermerkt», nicht «keins»: Auftraege von vor dieser Fassung
// haben nichts stehen, und sie als «kein Kennwort» auszugeben waere gelogen.
$check('Ohne Vermerk bleibt die Zeile stumm',
    str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Web/Controller/QueueController.php'),
        "&& (\$eintrag['password_source'] ?? null) !== null"));

// Die Kennwortzeile gehoert nur zu Fehlern beim Entpacken. Bei Morrow stand
// sie neben «Zu viele Artikel fehlten» und fuehrte auf eine falsche Faehrte.
$kennwortFrage = new ReflectionMethod(\App\Web\Controller\QueueController::class, 'mitKennwortfrage');
$kennwortZeilen = $kennwortFrage->invoke(
    (new ReflectionClass(\App\Web\Controller\QueueController::class))->newInstanceWithoutConstructor(),
    [
        ['status' => 'failed',  'password_source' => 'nzb',   'status_message' => 'Zu viele Artikel fehlten beim Anbieter.'],
        ['status' => 'failed',  'password_source' => 'nzb',   'status_message' => 'Die Reparatur ist gescheitert.'],
        ['status' => 'failed',  'password_source' => 'nzb',   'status_message' => 'Das Entpacken ist gescheitert.'],
        ['status' => 'warning', 'password_source' => 'keins',
         'status_message' => 'Im Ablageordner liegt keine Videodatei. D:\\x: 3×rar — es wurde nicht entpackt'],
        ['status' => 'warning', 'password_source' => null,    'status_message' => 'Das Entpacken ist gescheitert.'],
        ['status' => 'queued',  'password_source' => 'nzb',   'status_message' => null],
    ]
);
$check('Fehlende Artikel: keine Kennwortzeile', $kennwortZeilen[0]['kennwort_frage'] === false);
$check('Gescheiterte Reparatur: keine Kennwortzeile', $kennwortZeilen[1]['kennwort_frage'] === false);
$check('Gescheitertes Entpacken: Kennwortzeile', $kennwortZeilen[2]['kennwort_frage'] === true);
$check('Nicht entpacktes Archiv: Kennwortzeile', $kennwortZeilen[3]['kennwort_frage'] === true);
$check('Ohne Vermerk auch dort nicht', $kennwortZeilen[4]['kennwort_frage'] === false);
$check('Laufende Auftraege nie', $kennwortZeilen[5]['kennwort_frage'] === false);
$check('Und «keins» wird als Aussage geschrieben',
    str_contains($greifText, "? 'keins' : \$benutzt['quelle']"));

// Und die Gegenprobe an echten NZB-Dateien deutscher Indexer: das Kennwort
// steht im Kopf, und zwar bei einem Dokument MIT Namensraum.
$echteNzb = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
    . '<nzb xmlns="http://www.newzbin.com/DTD/2003/nzb">' . "\n"
    . '<head>' . "\n"
    . ' <meta type="category">Movies - DE &gt; UHD</meta>' . "\n"
    . ' <meta type="categoryid">2145</meta>' . "\n"
    . ' <meta type="password">ThEBeStHoUsE2k20</meta>' . "\n"
    . '</head>' . "\n"
    . '<file poster="x" date="1" subject="y"><groups><group>alt.binaries.bloaf</group></groups>'
    . '<segments><segment bytes="1" number="1">a@b</segment></segments></file></nzb>';

$check('Ein echtes NZB mit Namensraum wird gelesen',
    \App\Download\Kennwort::ausNzb($echteNzb) === 'ThEBeStHoUsE2k20',
    (string) \App\Download\Kennwort::ausNzb($echteNzb));

$check('Auch wenn keines mitging',
    str_contains(\App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/queue.twig'),
        'Kein Kennwort übergeben'));

// Was schon dran war, steht am Auftrag: ohne dieses Gedaechtnis versuchte jeder
// Lauf wieder das erste.
$greifText = (string) file_get_contents(dirname(__DIR__) . '/src/Download/GrabService.php');

$check('Versuchte Kennwörter werden vermerkt',
    str_contains($greifText, "'tried_passwords'    => \$ausListe === null"));
$check('Und beim nächsten Mal gelesen',
    str_contains($greifText, 'SELECT tried_passwords FROM queue_item'));

// --- Warum es nicht weitergeht ---------------------------------------------
//
// «In Bearbeitung» sagte nur, DASS etwas fehlt. Warum, stand hoechstens im
// Protokoll auf der Debug-Stufe und war ein paar Stunden spaeter herausgerollt.
// Die Auskunft steht aber ohnehin fest, wenn der Lauf entscheidet — sie wurde
// nur weggeworfen.
echo "\n== Warum es nicht weitergeht\n";

$suchText = (string) file_get_contents(dirname(__DIR__) . '/src/Task/Handler/SearchWantedTask.php');

$check('Das Suchergebnis wird vermerkt', str_contains($suchText, "'last_search_found'  => \$gefunden"));
$check('Und der Grund dazu', str_contains($suchText, "'last_search_reason' =>"));
// Nach einem Zugriff ist der Grund hinfaellig: die Zeile zeigt dann den
// Fortschritt.
$check('Nach dem Holen wird er geleert',
    str_contains($suchText, 'markSearched($target, count($decisions), null)'));

$gruende = new ReflectionMethod(\App\Task\Handler\SearchWantedTask::class, 'gruende');
$leer = (new ReflectionClass(\App\Task\Handler\SearchWantedTask::class))->newInstanceWithoutConstructor();

$mach = static fn (string ...$quellen): \App\Decision\Decision => new \App\Decision\Decision(
    new \App\Decision\ReleaseCandidate(
        new \App\Indexer\ReleaseInfo(title: 'X', downloadUrl: 'd', guid: 'g', size: 1,
            publishedAt: new DateTimeImmutable(), indexerId: 1, indexerName: 'A'),
        (new \App\Parser\ReleaseParser())->parse('Film.2024.German.DL.1080p'),
        ['id' => 1, 'media_type' => 'movie'], [], [],
    ),
    array_map(static fn (string $q): \App\Decision\Rejection
        => new \App\Decision\Rejection($q, 'egal'), $quellen),
);

// Zwoelf Releases ergeben zwoelf Begruendungen, und die einzeln zu lesen hilft
// niemandem. Gezaehlt wird deshalb nach Grund.
$zusammen = $gruende->invoke($leer, [
    $mach('Sprache'), $mach('Sprache'), $mach('Sprache'),
    $mach('Qualität'), $mach('Qualität'),
    $mach('Größe'),
]);

$check('Die Gründe werden gezählt und geordnet', $zusammen === 'Sprache 3 · Qualität 2 · Größe',
    $zusammen);
$check('Ohne Ablehnungen bleibt die Zeile leer', $gruende->invoke($leer, []) === '');

// «Nichts gefunden» allein ist zu duenn. Es kann dreierlei heissen, und die
// drei brauchen verschiedene Antworten: am Indexer liegt es, es gibt das
// Release nicht, oder es kam etwas und passte nicht.
$satz = new ReflectionMethod(\App\Task\Handler\SearchWantedTask::class, 'auskunftssatz');

$setzen = static function (object $aufgabe, array $auskunft, int $roh) {
    foreach (['auskunft' => $auskunft, 'rohtreffer' => $roh] as $feld => $wert) {
        $eigenschaft = new ReflectionProperty(\App\Task\Handler\SearchWantedTask::class, $feld);
        $eigenschaft->setValue($aufgabe, $wert);
    }
};

$setzen($leer, [], 0);
$check('Ohne Antwort sagt es das', $satz->invoke($leer) === 'kein Indexer hat geantwortet');

$setzen($leer, ['Indexer A 0', 'Indexer B 0'], 0);
$check('Mit Antwort steht dabei, wer nichts hatte',
    $satz->invoke($leer) === 'nichts gefunden — Indexer A 0, Indexer B 0',
    $satz->invoke($leer));

// Kamen Beitraege und passte trotzdem keiner, liegt es am Titel oder an der
// Nummerierung — und nicht am Indexer.
$setzen($leer, ['Indexer A 24'], 24);
$check('Beiträge ohne Treffer werden unterschieden',
    $satz->invoke($leer) === '24 Beiträge, aber keiner passte — Indexer A 24',
    $satz->invoke($leer));

$suchQuelle = (string) file_get_contents(dirname(__DIR__) . '/src/Task/Handler/SearchWantedTask.php');

// Gefunden, aber nicht bekommen: genau der Fall, in dem die Liste vorher «204
// Treffer» sagte und sonst nichts — und man ratlos davorsass, weil ja
// offensichtlich etwas da war.
$check('Ein gescheiterter Zugriff nennt seinen Grund',
    str_contains($suchQuelle, "'gefunden, aber nicht geholt: '"));
$check('Und der Grund kommt vom Zugriff selbst',
    str_contains($suchQuelle, '$this->grabber->letzterGrund()'));

$greifQuelle2 = (string) file_get_contents(dirname(__DIR__) . '/src/Download/GrabService.php');

$check('Der Zugriff merkt sich, woran es lag',
    str_contains($greifQuelle2, 'private function scheitert(string $grund)'));
// Bei Erfolg darf kein alter Grund stehenbleiben.
$check('Und vergisst ihn beim nächsten Erfolg',
    str_contains($greifQuelle2, '$this->letzterGrund = null;'));

$check('Ein ausgesetzter Indexer steht in der Auskunft',
    str_contains($suchQuelle, "' ausgesetzt'"));
$check('Und einer, der gar nicht antwortet',
    str_contains($suchQuelle, "' antwortet nicht'"));

// Und die Ansicht zeigt es.
$vorlage = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/wanted.twig');

$check('Die Liste nennt den Grund', str_contains($vorlage, 'sub--grund'));

// Vier Faelle, nicht drei: «noch nie gesucht» ist einer davon und erzeugte
// vorher gar keinen Text. Am Telefon stand dann nur «Film», und man wusste
// nicht, ob Foyer gerade sucht, nichts gefunden hat oder den Eintrag schlicht
// noch nicht angefasst hat.
$check('«Noch nicht gesucht» steht auch da',
    str_contains($vorlage, 'noch nicht gesucht'));
$check('Am Telefon ebenfalls',
    str_contains(
        \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/handy/wanted.twig'),
        'noch nicht gesucht'
    ));
$check('Und «nichts gefunden», wenn es das war',
    str_contains($vorlage, 'nichts gefunden'));
// Laeuft ein Download, ist die Frage beantwortet — dann steht dort der
// Fortschritt und kein Grund.
// Laeuft ein Download, ist die Frage beantwortet — dann steht dort der
// Fortschritt und kein Grund.
$check('Beim laufenden Download steht kein Grund',
    str_contains($vorlage, '{% if unit.queued == 0 %}'));

// --- Eine Folge steht einmal in der Liste ----------------------------------
//
// Die Detailseite verknuepfte die Folgen mit der Warteschlange und filterte
// erst danach nach dem Zustand. Die Verknuepfung eines laengst importierten
// Auftrags blieb damit bestehen und vervielfachte die Zeile: eine Folge, die
// zweimal geholt wurde, stand zweimal da. Bei zehn Folgen waren es dreizehn
// Zeilen, und die Zaehlung im Kopf sagte trotzdem zehn.
echo "\n== Eine Folge steht einmal in der Liste\n";

$serieId = (int) $database->scalar("SELECT id FROM media_item WHERE media_type = 'series' LIMIT 1");
$folgeId = (int) $database->scalar(
    'SELECT u.id FROM media_unit u JOIN unit_file uf ON uf.unit_id = u.id WHERE u.item_id = ? LIMIT 1',
    [$serieId]
);

$klientId = (int) $database->scalar('SELECT id FROM download_client LIMIT 1');

if ($klientId === 0) {
    $klientId = $database->insert('download_client', ['name' => 'Test', 'implementation' => 'nzbget',
        'enabled' => 1, 'settings' => json_encode(['host' => '127.0.0.1', 'port' => 6789])]);
}

// Zwei alte Auftraege an derselben Folge: einer importiert, einer gescheitert.
foreach (['imported', 'failed'] as $nummer => $zustand) {
    $auftrag = $database->insert('queue_item', [
        'item_id' => $serieId, 'download_client_id' => $klientId,
        'download_id' => 'doppelzeile-' . $nummer, 'title' => 'Alt', 'quality_id' => 3,
        'size' => 1, 'size_left' => 0, 'status' => $zustand,
    ]);
    $database->execute('INSERT INTO queue_unit (queue_id, unit_id) VALUES (?, ?)', [$auftrag, $folgeId]);
}

$mitZustand = new ReflectionMethod(\App\Web\Controller\LibraryController::class, 'unitsWithState');

$ansicht = (new ReflectionClass(\App\Web\Controller\LibraryController::class))->newInstanceWithoutConstructor();
$feld    = new ReflectionProperty(\App\Web\Controller\AbstractController::class, 'database');
$feld->setValue($ansicht, $database);

$zeilen = $mitZustand->invoke($ansicht, $serieId);

// Verglichen wird ueber die Kennung, nicht ueber die Folgennummer: die
// wiederholt sich in jeder Staffel, und S01E01 neben S02E01 waere kein Fehler.
$kennungen = array_map(static fn (array $z): int => (int) $z['id'], $zeilen);

$check('Alte Aufträge vervielfachen die Zeile nicht',
    count($kennungen) === count(array_unique($kennungen)),
    sprintf('%d Zeilen, %d verschiedene Folgen', count($kennungen), count(array_unique($kennungen))));

// Und ein laufender Auftrag muss trotzdem ankommen — sonst waere der Fehler
// nur in die andere Richtung behoben.
$laufend = $database->insert('queue_item', [
    'item_id' => $serieId, 'download_client_id' => $klientId, 'download_id' => 'laeuft-jetzt',
    'title' => 'Laufend', 'quality_id' => 3, 'size' => 100, 'size_left' => 40,
    'status' => 'downloading',
]);
$database->execute('INSERT INTO queue_unit (queue_id, unit_id) VALUES (?, ?)', [$laufend, $folgeId]);

$zeilen = $mitZustand->invoke($ansicht, $serieId);
$folge  = null;

foreach ($zeilen as $zeile) {
    if ((int) $zeile['id'] === $folgeId) {
        $folge = $zeile;
        break;
    }
}

$check('Der laufende Auftrag steht an der Folge', (int) ($folge['queue_id'] ?? 0) === $laufend);
$check('Und weiterhin nur eine Zeile',
    count(array_filter($zeilen, static fn (array $z): bool => (int) $z['id'] === $folgeId)) === 1);

$database->execute('DELETE FROM queue_item WHERE download_id LIKE ? OR download_id = ?',
    ['doppelzeile-%', 'laeuft-jetzt']);

// --- Ein stehender Client ist kein langsamer -------------------------------
//
// Ein pausierter Download-Client sieht von aussen aus wie ein langsamer: die
// Warteschlange steht voll da und nichts bewegt sich. Der Unterschied ist aber
// wesentlich, denn Warten hilft im einen Fall und im anderen nie.
//
// Besonders tueckisch ist NZBGets «ParPauseQueue»: waehrend einer Reparatur
// haelt es die ganze Warteschlange an. Haengt die Reparatur — etwa weil ein
// Release unvollstaendig ist und nie zu retten war —, warten alle anderen
// Downloads mit, ohne dass irgendwo ein Fehler steht.
echo "\n== Ein stehender Client ist kein langsamer\n";

final class PausierterNzbget implements \App\Core\HttpClientInterface
{
    public function __construct(private readonly bool $pausiert, private readonly bool $quota = false)
    {
    }

    public function postJson(string $u, array $p, array $h = []): \App\Core\HttpResponse
    {
        $ergebnis = $p['method'] === 'status'
            ? ['DownloadPaused' => $this->pausiert, 'PostPaused' => false,
               'QuotaReached' => $this->quota, 'DownloadRate' => 0,
               'RemainingSizeMB' => 4200, 'FreeDiskSpaceMB' => 900000]
            : [];

        return new \App\Core\HttpResponse(200, json_encode(['result' => $ergebnis]), 'application/json');
    }

    public function get(string $u, array $q = [], array $h = []): \App\Core\HttpResponse
    {
        return new \App\Core\HttpResponse(200, '{}', 'application/json');
    }

    public function postForm(string $u, array $q, array|string $f, array $h = []): \App\Core\HttpResponse
    {
        return new \App\Core\HttpResponse(405, '', 'text/plain');
    }
}

$einstellungen = ['host' => '127.0.0.1', 'port' => 6789];

$stehend = (new \App\Download\NzbgetClient(new PausierterNzbget(true), $einstellungen))->zustand();

$check('Ein angehaltener Client sagt es', $stehend['pausiert'] === true);
$check('Und nennt den Grund', $stehend['grund'] === 'der Download ist angehalten', (string) $stehend['grund']);

$laufend = (new \App\Download\NzbgetClient(new PausierterNzbget(false), $einstellungen))->zustand();

$check('Ein laufender ebenso', $laufend['pausiert'] === false);
$check('Und die offene Menge kommt mit', $laufend['offen_mb'] === 4200);

// Das Kontingent hat Vorrang vor «angehalten»: es ist der praezisere Grund.
$erschoepft = (new \App\Download\NzbgetClient(new PausierterNzbget(true, true), $einstellungen))->zustand();

$check('Ein aufgebrauchtes Kontingent wird zuerst genannt',
    $erschoepft['grund'] === 'das Kontingent ist aufgebraucht', (string) $erschoepft['grund']);

// Gemeldet wird der Wechsel, nicht jede Minute derselbe Satz — dieselbe Regel
// wie beim unerreichbaren Client.
$abgleichText = (string) file_get_contents(
    dirname(__DIR__) . '/src/Task/Handler/CheckDownloadsTask.php'
);

$check('Der Stillstand wird geprüft', str_contains($abgleichText, 'function stillstandPruefen'));
$check('Aber nur gemeldet, wenn etwas wartet', str_contains($abgleichText, '$offen === 0 || $vermerkt'));
$check('Und die Entwarnung kommt auch', str_contains($abgleichText, 'lädt wieder'));

// Fortgesetzt wird von Hand: wer anhaelt, tut das meist mit Absicht.
$warteschlangeText = (string) file_get_contents(
    dirname(__DIR__) . '/src/Web/Controller/QueueController.php'
);

$check('Es gibt einen Weg zum Fortsetzen',
    str_contains($warteschlangeText, 'function clientFortsetzen'));

// NZBGet merkt sich den Pausenzustand ueber einen Neustart hinweg: wer es
// einmal angehalten hat, findet es beim naechsten Start angehalten wieder — und
// jeder neue Auftrag legt sich stumm dazu. Von aussen sieht das aus, als taete
// Foyer nichts.
// Ein einzeln pausierter Auftrag ist etwas anderes als ein pausierter Client:
// der kann laufen und trotzdem einen einzelnen Auftrag angehalten haben. Von
// aussen sieht beides gleich aus — nichts bewegt sich —, aber der globale
// Schalter hilft dem angehaltenen Auftrag nicht.
$check('Ein einzeln angehaltener Auftrag wird fortgesetzt',
    str_contains($abgleichText, "\$item->status === 'paused'")
    && str_contains($abgleichText, '$client->auftragFortsetzen($item->downloadId)'));
$check('NZBGet bekommt dafür GroupResume',
    str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Download/NzbgetClient.php'),
        "'GroupResume'"));

$check('Ein stehender Client wird selbsttätig fortgesetzt',
    str_contains($abgleichText, "setting('auto_resume_client', '1')")
    && str_contains($abgleichText, '$client->fortsetzen()'));
// Und schon beim Uebergeben, nicht erst beim naechsten Abgleich: eine Minute
// ist eine Minute zu viel, wenn es vorher feststand.
$check('Auch schon bei der Übergabe',
    str_contains($greifQuelle, 'für die Übergabe fortgesetzt'));

// Ein kaputtes Release ist im Usenet der Normalfall, kein Ausnahmefall.
$check('Nach einem Fehlschlag wird sofort weitergesucht',
    str_contains($abgleichText, '->gescheitert(')
    && preg_match('/function ersatzSuchen.*?push\(\s*\x27SearchWanted\x27/s', $abschlussText) === 1);
$check('Und die Seite zeigt den Stillstand',
    str_contains(\App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/queue.twig'), 'stillstand.grund'));

// --- Die Sprache steht in der Datei, nicht im Namen ------------------------
//
// Vor dem Download hat Foyer nur einen Namen. «MULTi» galt als Treffer fuer
// jede geforderte Sprache — mit der Begruendung, ein Multi-Release enthalte in
// aller Regel auch die gesuchte. In aller Regel stimmt das. Wenn nicht, liegen
// sechzig Gigabyte im Regal, die niemand anschauen kann, und es faellt erst
// beim Abspielen auf.
echo "\n== Die Sprache steht in der Datei\n";

$database->execute("UPDATE quality_profile SET languages = 'de', language_required = 1");

$eintragId = (int) $database->scalar('SELECT id FROM media_item LIMIT 1');
$sprachtest = new \App\Library\Sprachpruefung($database);

// ffprobe schreibt die dreibuchstabigen Kuerzel, und es gibt zwei Formen:
// «ger» aus dem Englischen, «deu» aus der Sprache selbst. Fehlt eine davon,
// erkennt Foyer die eigene Tonspur nicht wieder.
foreach (['deu,eng', 'ger', 'deu'] as $sprachen) {
    $check(
        sprintf('«%s» gilt als Deutsch', $sprachen),
        $sprachtest->beanstandung(
            ['media_source' => 'ffprobe', 'languages' => $sprachen],
            $eintragId
        ) === null
    );
}

$befund = $sprachtest->beanstandung(
    ['media_source' => 'ffprobe', 'languages' => 'eng,fra,spa'],
    $eintragId
);

$check('Eine Datei ohne Deutsch wird beanstandet', $befund !== null);
$check('Und der Satz nennt beides',
    $befund !== null
    && str_contains(\App\Library\Sprachpruefung::satz($befund), 'verlangt Deutsch')
    && str_contains(\App\Library\Sprachpruefung::satz($befund), 'Englisch'),
    $befund === null ? '' : \App\Library\Sprachpruefung::satz($befund));

// Nichtwissen ist kein Grund, eine vorhandene Datei wegzuwerfen.
$check('Ohne gelesene Tonspur wird nichts beanstandet',
    $sprachtest->beanstandung(['media_source' => 'ffprobe', 'languages' => ''], $eintragId) === null);
$check('Und aus dem Namen Geratenes ebensowenig',
    $sprachtest->beanstandung(['media_source' => 'name', 'languages' => 'eng'], $eintragId) === null);

$database->execute('UPDATE quality_profile SET language_required = 0');

$check('Ohne Sprachforderung gilt gar nichts',
    $sprachtest->beanstandung(['media_source' => 'ffprobe', 'languages' => 'eng'], $eintragId) === null);

$database->execute("UPDATE quality_profile SET languages = 'de', language_required = 1");

// Der Import handelt danach: Papierkorb statt Muelleimer, Release sperren,
// weitersuchen — dieselbe Behandlung wie bei einem kaputten Download, denn es
// ist derselbe Fall: geladen und unbrauchbar.
$importText = (string) file_get_contents(dirname(__DIR__) . '/src/Task/Handler/ProcessImportsTask.php');

// Gelesen wird vor dem Verschieben, solange noch nichts angefasst ist.
$check('Der Import prüft die Sprache, bevor er etwas bewegt',
    strpos($importText, '$this->sprachlichUnbrauchbar($item, $medien)')
    < strpos($importText, '$this->mover->moveIntoLibrary($file->path, $target)'));
$check('Beanstandetes geht in den Papierkorb',
    str_contains($importText, '$this->mover->discard($file->path)')
    && str_contains($importText, '$this->mover->discard($moved)'));
$check('Das Release wird gesperrt',
    str_contains($importText, '$this->sprachfehler ?? $this->letzterGrund')
    && preg_match('/function unbrauchbar\(.*?\$this->sperren\(/s', $abschlussText) === 1);

// «multi» rettet nur, was sonst gar nichts sagt.
//
// Steht im Namen eine KONKRETE Sprache daneben, gilt die: «multi.truefrench»
// ist französisch mit Originalton, nicht deutsch mit Beiwerk. Wer eine Sprache
// nennt, nennt die, auf die es ankommt.
$namensfaelle = [
    ['aufbruch.2015.multi.truefrench.2160p.uhd.bluray.x265-werkbankuhd', false],
    ['Film.2024.MULTi.VFF.1080p.BluRay', false],
    ['Film.2024.MULTi.German.DL.1080p.BluRay', true],
    ['Film.2024.MULTi.1080p.BluRay', true],
    ['Film.2024.German.DL.2160p.UHD.BluRay', true],
    ['Film.2024.ENGLISH.1080p.BluRay', false],
];

foreach ($namensfaelle as [$name, $erwartet]) {
    $erkannt = \App\Parser\Sprache::ausNamen($name)['sprachen'];

    $check(
        sprintf('%s wird %s', substr($name, 0, 44), $erwartet ? 'genommen' : 'abgelehnt'),
        \App\Parser\Sprache::passt($erkannt, ['de']) === $erwartet,
        implode('|', $erkannt)
    );
}

// Die franzoesischen Kennungen der Szene gehoeren dazu: sie stehen oft statt
// «french» im Namen.
foreach (['TRUEFRENCH', 'VOSTFR', 'VFF', 'VFQ', 'SUBFRENCH'] as $kennung) {
    $check(
        sprintf('«%s» gilt als Französisch', $kennung),
        in_array('fr', \App\Parser\Sprache::ausNamen('Film.2024.' . $kennung . '.1080p')['sprachen'], true)
    );
}

// Und «MULTi» laesst sich am Profil abschalten.
$check('MULTi zählt als Treffer', \App\Parser\Sprache::passt(['multi'], ['de'], true));
$check('Abgeschaltet aber nicht', \App\Parser\Sprache::passt(['multi'], ['de'], false) === false);
$check('Eine ausdrückliche Angabe zählt weiterhin',
    \App\Parser\Sprache::passt(['de'], ['de'], false));

// --- «Keine Videodatei» ist zu dünn ----------------------------------------
//
// Der Ordner kann leer sein, er kann noch unentpackte Archive enthalten, oder
// ein Erweiterungsskript hat aufgeraeumt. Drei verschiedene Ursachen, drei
// verschiedene Handgriffe — und ohne den Pfad muss man erst suchen, wo man
// ueberhaupt nachsehen soll.
echo "\n== «Keine Videodatei» ist zu dünn\n";

$wasLiegtDa = new ReflectionMethod(\App\Task\Handler\ProcessImportsTask::class, 'wasLiegtDa');

$importObjekt = (new ReflectionClass(\App\Task\Handler\ProcessImportsTask::class))
    ->newInstanceWithoutConstructor();

$basis = sys_get_temp_dir() . '/foyer-ablage-' . getmypid();

$anlegen = static function (string $name, array $dateien) use ($basis): string {
    $ordner = $basis . '/' . $name;
    @mkdir($ordner, 0777, true);

    foreach (glob($ordner . '/*') ?: [] as $alt) {
        @unlink($alt);
    }

    foreach ($dateien as $datei) {
        file_put_contents($ordner . '/' . $datei, 'x');
    }

    return $ordner;
};

$check('Ein leerer Ordner sagt das',
    $wasLiegtDa->invoke($importObjekt, $anlegen('leer', [])) === 'der Ordner ist leer');

// Der haeufigste Fall verdient einen Hinweis, keine Raterei: liegen noch
// Archive da, wurde nicht entpackt — und die Frage ist nicht «wo ist der Film»,
// sondern «warum hat der Client nicht ausgepackt».
$mitArchiven = $wasLiegtDa->invoke(
    $importObjekt,
    $anlegen('archive', ['a.part01.rar', 'a.part02.rar', 'a.nfo'])
);

$check('Unentpackte Archive werden benannt',
    str_contains($mitArchiven, '2×rar') && str_contains($mitArchiven, 'es wurde nicht entpackt'),
    $mitArchiven);

$check('Ein fehlender Ordner ebenso',
    $wasLiegtDa->invoke($importObjekt, $basis . '/gibtsnicht') === 'der Ordner existiert nicht');

// Und die Meldung selbst nennt den Pfad.
$check('Die Meldung nennt den Ordner',
    str_contains($importText, "'Im Ablageordner liegt keine Videodatei. %s: %s'"));

array_map('unlink', glob($basis . '/*/*') ?: []);
array_map('rmdir', glob($basis . '/*') ?: []);
@rmdir($basis);

// --- Ein fehlender Ablageordner kommt nicht wieder -------------------------
//
// NZBGet raeumt ihn selbst weg, wenn die Gesundheit eines Downloads unter den
// kritischen Wert faellt und «HealthCheck» auf «Delete» steht: der Auftrag
// wandert in den Verlauf, die Dateien werden geloescht. Foyer stand danach vor
// einem leeren Pfad und schrieb jede Minute denselben Hinweis an dieselbe
// Zeile.
//
// Ein Hinweis ist aber das Falsche: hier wartet nichts mehr.
echo "\n== Ein fehlender Ablageordner kommt nicht wieder\n";

$importQuelle = (string) file_get_contents(dirname(__DIR__) . '/src/Task/Handler/ProcessImportsTask.php');

$check('Der fehlende Ordner wirft eine eigene Ausnahme',
    str_contains($importQuelle, 'throw new EndgueltigGescheitert('));
$check('Sie wird vor dem allgemeinen Fall gefangen',
    strpos($importQuelle, 'catch (EndgueltigGescheitert') < strpos($importQuelle, 'catch (\Throwable $error)'));
$check('Der Auftrag gilt dann als gescheitert',
    preg_match('/EndgueltigGescheitert.*?abschluss->unbrauchbar\(/s', $importQuelle) === 1
    && preg_match("/function unbrauchbar\(.*?'failed'/s", $abschlussText) === 1);
$check('Das Release wird gesperrt',
    preg_match('/function unbrauchbar\(.*?\$this->sperren\(/s', $abschlussText) === 1);
$check('Und Ersatz gesucht',
    preg_match('/function unbrauchbar\(.*?\$this->ersatzSuchen\(/s', $abschlussText) === 1);

// Was nicht am Release liegt, wird ein Hinweis mit Ursache: eine Datei in
// Benutzung, ein Laufwerk kurz weg, ein unbekannter Fehler. Wann es
// weitergeht, haengt an der Ursache (hindernis_test.php).
$check('Andere Fehler bleiben ein Hinweis, mit Ursache',
    preg_match('/catch \(\\\\Throwable \$error\).*?hindernisVermerken\(/s', $importQuelle) === 1
    && str_contains($importQuelle, "SET status = 'warning', status_message = ?, import_versuch_am = NOW(),"));

// Und die Sperrliste laesst sich endlich einsehen und leeren.
$systemQuelle = (string) file_get_contents(dirname(__DIR__) . '/src/Web/Controller/SystemController.php');

$check('Die Sperrliste ist sichtbar', str_contains($systemQuelle, "FROM blocklist b"));
$check('Und lässt sich leeren', str_contains($systemQuelle, 'function sperrlisteLeeren'));

// --- Was der Client liegengelassen hat -------------------------------------
//
// NZBGet entpackt die oberste Ebene. Steckt darin ein weiteres Archiv — und
// bei manchen Releases stecken drei ineinander —, bleibt es liegen, und der
// Auftrag gilt trotzdem als erfolgreich. Im Ordner liegt dann eine Kette von
// Unterordnern und ganz unten ein «.r00»:
//
//   complete\filme\INSURG~1.X26\E49662~1\E49662~1\E49662~1\INSURG~1.X26\...r00
//
// Foyer meldete «keine Videodatei» — richtig beobachtet, falsch geschlossen:
// die Datei ist da, sie ist nur noch verpackt.
echo "\n== Was der Client liegengelassen hat\n";

$doppel = sys_get_temp_dir() . '/foyer-unrar-' . getmypid();

// Ein unrar-Doppel: es packt aus, was in einer Begleitdatei steht.
file_put_contents($doppel, <<<'SKRIPT'
#!/bin/bash
archiv=""; ziel=""
for a in "$@"; do
  case "$a" in
    x|-o+|-y|-p-|-p*) ;;
    *) if [ -z "$archiv" ]; then archiv="$a"; else ziel="$a"; fi ;;
  esac
done
[ -f "$archiv.inhalt" ] || exit 10
while read -r n; do
  mkdir -p "$ziel$(dirname "$n")" 2>/dev/null
  if [[ "$n" == *.rar || "$n" == *.r00 ]]; then
    : > "$ziel$n"
    [ -f "$archiv.inhalt.$(basename "$n")" ] && cp "$archiv.inhalt.$(basename "$n")" "$ziel$n.inhalt"
  else
    head -c 2048 /dev/urandom > "$ziel$n"
  fi
done < "$archiv.inhalt"
exit 0
SKRIPT);
chmod($doppel, 0755);

$fall = sys_get_temp_dir() . '/foyer-verschachtelt-' . getmypid();
$tief = $fall . '/INSURG~1.X26/E49662~1/E49662~1';
@mkdir($tief, 0777, true);

$innen = 'aufbruch.2015.multi.truefrench.2160p.uhd.bluray.x265-werkbankuhd.r00';

file_put_contents($tief . '/innen.rar.inhalt', "INSURG~1.X26/$innen\n");
file_put_contents($tief . '/innen.rar.inhalt.' . $innen, "der.film.2160p.mkv\n");
file_put_contents($tief . '/innen.rar', '');

$scanner   = new \App\Library\FileScanner();
$entpacker = new \App\Library\Entpacker($doppel, new \App\Core\Logger($database, 'probe', false));

$check('Vorher findet der Scan nichts', $scanner->videoFiles($fall) === []);
$check('Der Entpacker ist bereit', $entpacker->bereit());

$runden = $entpacker->auspacken($fall);

// Zwei Ebenen: das «.rar» enthaelt ein «.r00», und darin liegt der Film.
$check('Beide Ebenen werden ausgepackt', $runden === 2, (string) $runden);
$check('Danach liegt der Film frei', count($scanner->videoFiles($fall)) === 1);

// Ohne unrar wird nichts versucht und nichts versprochen.
$ohne = new \App\Library\Entpacker('', new \App\Core\Logger($database, 'probe', false));

$check('Ohne unrar passiert nichts', $ohne->bereit() === false && $ohne->auspacken($fall) === 0);

// Kennwort und Pfad gehen unveraendert an unrar. Bis 0.8.18 lief der Aufruf
// als Befehlszeile durch die Shell, mit escapeshellarg(): unter Windows
// ersetzt die Funktion «%», «!» und «"» durch Leerzeichen, ein Kennwort mit
// einem dieser Zeichen passte dort nie. Das Doppel schreibt mit, was ankommt.
$mitschrift = sys_get_temp_dir() . '/foyer-unrar-args-' . getmypid();
$lauscher   = sys_get_temp_dir() . '/foyer-unrar-lauscher-' . getmypid();

// Ohne Kennwort scheitert es (Ausgangscode 11, «falsches Kennwort»), damit
// der Versuch mit Kennwort ueberhaupt stattfindet.
file_put_contents($lauscher, "#!/bin/bash\nfor a in \"\$@\"; do [ \"\$a\" = '-p-' ] && exit 11; done\n"
    . "printf '%s\\n' \"\$@\" > " . escapeshellarg($mitschrift) . "\nexit 0\n");
chmod($lauscher, 0755);

$sonder = sys_get_temp_dir() . '/foyer-sonder-' . getmypid() . '/Hallo Welt! 100% «Duell»';
@mkdir($sonder, 0777, true);
file_put_contents($sonder . '/film.rar', '');

$kennwort = 'Ab!c%PATH%d"e \'f $HOME `x`';

(new \App\Library\Entpacker($lauscher, new \App\Core\Logger($database, 'probe', false)))
    ->auspacken(dirname($sonder), [$kennwort]);

$angekommen = is_file($mitschrift) ? explode("\n", rtrim((string) file_get_contents($mitschrift), "\n")) : [];

$check('unrar bekommt das Kennwort Zeichen für Zeichen', ($angekommen[3] ?? '') === '-p' . $kennwort,
    $angekommen[3] ?? 'nichts');
$check('Und den Pfad mit Ausrufezeichen und Prozent', ($angekommen[4] ?? '') === $sonder . '/film.rar',
    $angekommen[4] ?? 'nichts');
$check('Das Ziel ist der Ordner des Archivs', ($angekommen[5] ?? '') === $sonder . '/');
$check('Ohne Rückfragen: x, -o+, -y', array_slice($angekommen, 0, 3) === ['x', '-o+', '-y']);

@unlink($mitschrift);
@unlink($lauscher);

// Und der Import greift darauf zurueck, bevor er aufgibt.
$importText2 = (string) file_get_contents(dirname(__DIR__) . '/src/Task/Handler/ProcessImportsTask.php');

$check('Der Import packt nach, bevor er aufgibt',
    strpos($importText2, '$this->entpacker()->auspacken(')
    < strpos($importText2, 'Im Ablageordner liegt keine Videodatei.'));

@unlink($doppel);
exec('rm -rf ' . escapeshellarg($fall));

// --- Ereignisarten, die es wirklich gibt -----------------------------------
//
// Zweimal hintereinander stand «imported» im Code, wo die Spalte
// «download_folder_imported» kennt. Der erste Fall fiel beim Bauen auf, der
// zweite erst, als die Sperrliste leer blieb, obwohl Dateien weggeraeumt
// wurden — ein Tippfehler, der genau so lange unbemerkt bleibt, bis jemand
// nachsieht.
//
// Deshalb wird hier nicht die Schreibweise geprueft, sondern die Wahrheit: was
// steht im Schema?
echo "\n== Ereignisarten, die es wirklich gibt\n";

$spalte = (string) $database->scalar(
    "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'history' AND COLUMN_NAME = 'event_type'"
);

preg_match_all("/'([^']+)'/", $spalte, $treffer);
$erlaubt = $treffer[1] ?? [];

$check('Das Schema kennt Ereignisarten', count($erlaubt) > 0, implode(', ', $erlaubt));

// Jede Ereignisart, die im Code in einer Abfrage steht, muss es auch geben.
$dateien = array_merge(
    glob(dirname(__DIR__) . '/src/Task/Handler/*.php') ?: [],
    glob(dirname(__DIR__) . '/src/Web/Controller/*.php') ?: []
);

$unbekannt = [];

foreach ($dateien as $datei) {
    $inhalt = (string) file_get_contents($datei);

    if (preg_match_all("/event_type\s*(?:=|IN)\s*\(?\s*((?:'[a-z_]+'\s*,?\s*)+)/i", $inhalt, $stellen) === 0) {
        continue;
    }

    foreach ($stellen[1] as $liste) {
        preg_match_all("/'([a-z_]+)'/", $liste, $arten);

        foreach ($arten[1] as $art) {
            if (!in_array($art, $erlaubt, true)) {
                $unbekannt[] = basename($datei) . ': ' . $art;
            }
        }
    }
}

$check('Keine erfundene Ereignisart im Code', $unbekannt === [], implode(' | ', $unbekannt));

// «Alles suchen» meint alles. Mit der Obergrenze kamen bei 131 offenen
// Eintraegen nur die neuesten dran, und in NZBGet landete nichts.
final class KleineGrenzeSearchWantedTask extends \App\Task\Handler\SearchWantedTask
{
    protected const MAX_SEARCHES = 2;

    /** @return list<array<string, mixed>> */
    public function ziele(array $body): array
    {
        return $this->missingTargets($body);
    }
}

$grenzprobe = new KleineGrenzeSearchWantedTask($database, $config, new \App\Core\Logger($database, 'probe', false));
$database->execute('UPDATE media_unit SET last_search = NULL');
$alleOffenen = count($grenzprobe->ziele(['alle' => true]));

$check('Der Zeitplan fragt höchstens so viele, wie die Grenze erlaubt', count($grenzprobe->ziele([])) === 2);
$check('«Alles suchen» fragt alle offenen', $alleOffenen > 2, "$alleOffenen offen");

$database->execute('UPDATE media_unit SET last_search = NOW()');
$check('Auch was gerade erst gesucht wurde, der Zeitplan dagegen wartet',
    count($grenzprobe->ziele(['alle' => true])) === $alleOffenen && $grenzprobe->ziele([]) === []);
$database->execute('UPDATE media_unit SET last_search = NULL');

// Absagen beim NZB-Abruf. Bisher galt nur 429 als Absage; ein 403 fuehrte zu
// 37 vergeblichen Versuchen, ein Fehlerdokument mit HTTP 200 ging an NZBGet.
$nzbProbe = static function (int $status, string $inhalt): string {
    try {
        \App\Download\NzbAbruf::pruefe(new \App\Core\HttpResponse($status, $inhalt, 'application/xml'));

        return 'ok';
    } catch (\Throwable $e) {
        return (new ReflectionClass($e))->getShortName();
    }
};
$check('NZB-Abruf mit 403: der Indexer verweigert', $nzbProbe(403, 'Forbidden') === 'IndexerAbgelehnt');
$check('Fehlerdokument 501 mit HTTP 200: Kontingent',
    $nzbProbe(200, '<?xml version="1.0"?><error code="501" description="Download limit reached"/>') === 'IndexerUeberlastet');
$check('Fehlerdokument 100: Zugang', $nzbProbe(200, '<error code="100" description="Invalid API key"/>') === 'IndexerAbgelehnt');
$check('429 bleibt Überlastung', $nzbProbe(429, '') === 'IndexerUeberlastet');
$check('Eine echte NZB geht durch',
    $nzbProbe(200, '<?xml version="1.0"?><nzb xmlns="http://www.newzbin.com/DTD/2003/nzb"><file/></nzb>') === 'ok');
$check('Anderer Fehler bleibt ein Fehler', $nzbProbe(500, '') === 'RuntimeException');

// Obergrenze aus caps: nicht mehr verlangen, als der Indexer hergibt.
$limitProbe = static function (int $max) use ($database): string {
    $http = new class($max) extends \App\Testing\NurGetHttp {
        public string $limit = '';

        public function __construct(private int $max)
        {
        }

        public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
        {
            if (($query['t'] ?? '') === 'caps') {
                $grenze = $this->max > 0 ? '<limits max="' . $this->max . '" default="100"/>' : '';

                return new \App\Core\HttpResponse(200, '<?xml version="1.0"?><caps>' . $grenze
                    . '<searching><search available="yes"/></searching><categories/></caps>', 'application/xml');
            }
            $this->limit = (string) ($query['limit'] ?? '');

            return \App\Testing\NewznabRss::feed();
        }
    };
    (new \App\Indexer\NewznabClient($http, new \App\Core\Logger($database, 'probe', false)))
        ->fetchRss(['id' => 9000 + $max, 'name' => 'Probe', 'settings' => ['url' => 'https://probe.test', 'api_key' => 'x']], 200);

    return $http->limit;
};
$check('Meldet der Indexer 100 als Obergrenze, fragt Foyer 100 an', $limitProbe(100) === '100');
$check('Ohne Angabe bleibt es bei der Anfrage', $limitProbe(0) === '200');

// Zeitplan: nie Gesuchtes zuerst, dann was am laengsten wartet. Die drei
// Probanden sind die aeltesten nach Ausstrahlung, frueher also die letzten.
$database->execute('UPDATE media_unit SET last_search = NULL');
$offene = array_map('intval', array_column($grenzprobe->ziele(['alle' => true]), 'unit_id'));
[$nie, $lange, $kurz] = array_slice($offene, -3);
$database->execute('UPDATE media_unit SET last_search = NOW()');
$database->execute('UPDATE media_unit SET last_search = NULL WHERE id = ?', [$nie]);
$database->execute('UPDATE media_unit SET last_search = NOW() - INTERVAL 3 DAY WHERE id = ?', [$lange]);
$database->execute('UPDATE media_unit SET last_search = NOW() - INTERVAL 10 HOUR WHERE id = ?', [$kurz]);
$reihe = array_map('intval', array_column($grenzprobe->ziele([]), 'unit_id'));
$check('Nie Gesuchtes kommt zuerst dran, auch wenn es alt ist', ($reihe[0] ?? 0) === $nie);
$check('Danach, was am längsten wartet', ($reihe[1] ?? 0) === $lange, implode(',', $reihe));
$database->execute('UPDATE media_unit SET last_search = NULL');


// --- Zweiter Suchweg, RSS nach Kategorien, Jahr (0.8.46) --------------------

/** Ein Indexer, der sich die Fragen merkt und nur auf den gewünschten Weg antwortet. */
final class WegIndexer implements HttpClientInterface
{
    /** @var list<array<string, mixed>> */
    public array $fragen = [];
    private FakeUsenetHttp $rest;

    /** @param list<string|array{string, array<string, string|int>}> $titel was er auf eine passende Frage nennt, mit Merkmalen */
    public function __construct(
        private readonly \Closure $passt,
        private readonly array $titel,
        private readonly string $caps = '<category id="2000"><subcat id="2040"/></category><category id="2100"/><category id="5000"/><category id="7000"/>',
    ) {
        $this->rest = new FakeUsenetHttp();
    }

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        if (!str_contains($url, 'weg.test/api')) {
            return str_contains($url, 'weg.test')
                ? new HttpResponse(200, '<?xml version="1.0"?><nzb xmlns="http://www.newzbin.com/DTD/2003/nzb"><file/></nzb>', 'application/x-nzb')
                : $this->rest->get($url, $query, $headers);
        }
        if (($query['t'] ?? '') === 'caps') {
            return new HttpResponse(200, '<?xml version="1.0"?><caps><searching/><categories>' . $this->caps . '</categories></caps>', 'application/xml');
        }

        $this->fragen[] = $query;

        return \App\Testing\NewznabRss::feed(!($this->passt)($query) ? '' : implode('', array_map(
            static function (string|array $t): string {
                [$name, $merkmale] = is_array($t) ? $t : [$t, []];

                return \App\Testing\NewznabRss::eintrag(
                    $name, 'weg-' . $name, 'https://weg.test/nzb/' . md5($name), 9_000_000_000, $merkmale, '-3 hours');
            },
            $this->titel
        )));
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        return $this->rest->postForm($url, $query, $fields, $headers);
    }

    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        return $this->rest->postJson($url, $payload, $headers);
    }
}

$wegId = $database->insert('indexer', ['name' => 'Wegprobe', 'implementation' => 'newznab', 'priority' => 50,
    'settings' => json_encode(['url' => 'https://weg.test', 'api_key' => 'x'])]);
$wegZeile = ['id' => $wegId, 'name' => 'Wegprobe', 'settings' => ['url' => 'https://weg.test', 'api_key' => 'x']];
$frage = static function (\Closure $passt, \Closure $aufruf, array $dazu = [], string ...$caps) use ($database, $wegZeile): array {
    @unlink(dirname(__DIR__) . '/var/cache/caps-' . $wegZeile['id'] . '.json');
    $http   = new WegIndexer($passt, ['Irgendwas.2024.German.1080p.WEB.x264-GRP'], ...$caps);
    $client = (new \App\Indexer\NewznabClient($http, new \App\Core\Logger($database, 'probe', false)))
        ->mitZaehler(new \App\Indexer\Anfragezaehler($database));

    return [count($aufruf($client, $dazu + $wegZeile)), $http->fragen];
};
$film = static fn ($c, $i): array => $c->searchMovie($i, 'Löwenzähmen leicht gemacht', 2025, 987654, null);

[$treffer, $fragen] = $frage(static fn (array $q): bool => isset($q['q']), $film);
$check('Kennt der Indexer die Kennung nicht, fragt Foyer nach Titel und Jahr',
    $treffer === 1 && count($fragen) === 2 && isset($fragen[0]['tmdbid']) && !isset($fragen[1]['tmdbid'])
    && $fragen[1]['q'] === 'Loewenzaehmen leicht gemacht 2025' && $fragen[1]['cat'] === $fragen[0]['cat'],
    (string) ($fragen[1]['q'] ?? '—'));
[$treffer, $fragen] = $frage(static fn (array $q): bool => isset($q['tmdbid']), $film);
$check('Findet er es über die Kennung, bleibt es bei einer Frage', $treffer === 1 && count($fragen) === 1);
[$treffer, $fragen] = $frage(static fn (array $q): bool => isset($q['q']),
    static fn ($c, $i): array => $c->searchEpisode($i, 'Rangers - A Yarrowfield Story', 4711, 1, 5));
$check('Bei Serien ebenso, mit Staffel und Folge und ohne Striche', $treffer === 1 && count($fragen) === 2
    && !isset($fragen[1]['tvdbid']) && $fragen[1]['q'] === 'Rangers A Yarrowfield Story'
    && $fragen[1]['season'] === 1 && $fragen[1]['ep'] === 5, (string) ($fragen[1]['q'] ?? '—'));
$database->execute('DELETE FROM indexer_usage WHERE indexer_id = ?', [$wegId]);
[, $fragen] = $frage(static fn (): bool => false, $film, ['api_limit' => 1]);
$check('Ist das Kontingent damit erschöpft, fragt Foyer kein zweites Mal', count($fragen) === 1);

$rss = static fn ($c, $i): array => $c->fetchRss($i, 200);
[$treffer, $fragen] = $frage(static fn (): bool => true, $rss);
$check('RSS fragt nur nach Filmen und Serien, so wie der Indexer sie einteilt', $treffer === 1 && count($fragen) === 1
    && $fragen[0]['cat'] === '2000,2040,2100,5000' && $fragen[0]['limit'] === 200, (string) ($fragen[0]['cat'] ?? '—'));
[$treffer, $fragen] = $frage(static fn (): bool => true, $rss, [], '');
$check('Nennt er keine Kategorien, wird nicht geraten, sondern wie bisher alles geholt',
    $treffer === 1 && count($fragen) === 1 && !isset($fragen[0]['cat']));
[$treffer, $fragen] = $frage(static fn (array $q): bool => !isset($q['cat']), $rss);
$check('Liefert der Indexer so nichts, wie bisher ohne Kategorien', $treffer === 1 && count($fragen) === 2);

// Die Uhr fuer den eigenen RSS-Takt stellt nur ein RSS-Abruf.
$fabrik = new \App\Indexer\IndexerFactory($database);
$uhr    = static function (?int $takt, bool $rss) use ($database, $fabrik, $wegId): bool {
    $database->execute("UPDATE indexer SET rss_interval_minutes = ?, last_rss_sync = '2026-01-01 00:00:00',
        disabled_till = NOW() WHERE id = ?", [$takt, $wegId]);
    $fabrik->markSuccess($wegId, $rss);
    $zeile = $database->one('SELECT last_rss_sync, disabled_till FROM indexer WHERE id = ?', [$wegId]);

    return $zeile['disabled_till'] === null && $zeile['last_rss_sync'] !== '2026-01-01 00:00:00';
};
$check('Eine Suche verschiebt den nächsten RSS-Abruf nicht', !$uhr(120, false));
$check('Der RSS-Abruf selbst stellt die Uhr', $uhr(120, true));
$check('Ohne eigenen Takt zeigt «zuletzt» weiter jeden Kontakt', $uhr(null, false));

// Das Jahr, am ganzen Lauf: «Restless Echo» von 2002 ist nicht der von 2026.
$zurueck = $database->all('SELECT id, monitored FROM media_item');
$database->execute('UPDATE media_item SET monitored = 0');
$database->execute('UPDATE indexer SET enable_rss = 0, enable_auto_search = 0 WHERE id <> ?', [$wegId]);
$database->execute('UPDATE indexer SET rss_interval_minutes = NULL, disabled_till = NULL WHERE id = ?', [$wegId]);
$gleich = $database->insert('media_item', ['media_type' => 'movie', 'title' => 'Restless Echo', 'sort_title' => 'restless echo',
    'clean_title' => 'restlessecho', 'year' => 2026, 'tmdb_id' => 990026, 'monitored' => 1, 'last_info_sync' => date('Y-m-d H:i:s'),
    'quality_profile_id' => (int) $database->scalar("SELECT id FROM quality_profile WHERE name LIKE 'HD%' ORDER BY id LIMIT 1")]);
$database->insert('media_unit', ['item_id' => $gleich, 'monitored' => 1]);
$lauf = static function (string $klasse, array $titel, array $body = []) use ($database, $config, $gleich): array {
    $database->execute('DELETE FROM queue_item WHERE item_id = ?', [$gleich]);
    $database->execute('DELETE FROM history WHERE item_id = ?', [$gleich]);
    $http = new WegIndexer(static fn (array $q): bool => !isset($q['tmdbid']), $titel);
    $task = new $klasse($database, $config, new \App\Core\Logger($database, 'probe', false));
    $task->weg = $http;
    $id = $database->insert('command', ['name' => 'Probe', 'status' => 'started']);
    $task->run($body, new TaskProgress($database, $id));
    $database->execute('DELETE FROM command WHERE id = ?', [$id]);

    return array_column($database->all('SELECT title FROM queue_item WHERE item_id = ?', [$gleich]), 'title');
};
final class WegRss extends RssSyncTask
{
    public ?HttpClientInterface $weg = null;

    protected function httpClient(): HttpClientInterface
    {
        return $this->weg;
    }
}
class WegSuche extends SearchWantedTask
{
    public ?HttpClientInterface $weg = null;

    protected function httpClient(): HttpClientInterface
    {
        return $this->weg;
    }
}
$alt = 'Restless.Echo.2002.German.DL.1080p.BluRay.x264-GRP';
$neu = 'Restless.Echo.2026.German.DL.1080p.WEB-DL.x264-GRP';
$check('RSS holt nicht den gleichnamigen Film von 2002', $lauf(WegRss::class, [$alt]) === []);
$check('Den richtigen schon, auch wenn beide im Abruf stehen', $lauf(WegRss::class, [$alt, $neu]) === [$neu]);
$check('Die automatische Suche ebenso', $lauf(WegSuche::class, [$alt], ['item_id' => $gleich]) === []
    && $lauf(WegSuche::class, [$alt, $neu], ['item_id' => $gleich]) === [$neu]);
$database->execute('DELETE FROM queue_item WHERE item_id = ?', [$gleich]);
$vonHand = (new \App\Indexer\ReleaseSuche($database, $config,
    new WegIndexer(static fn (array $q): bool => !isset($q['tmdbid']), [$alt])))->suche($gleich, null, '');
$check('Die Suche von Hand zeigt ihn weiter zur Auswahl', array_column($vonHand['treffer'], 'titel') === [$alt]
    && !str_contains(implode(' ', $vonHand['treffer'][0]['gruende'] ?? []), '2002'));

$regeln = new \App\Decision\Specifications($database, $config);
$urteil = static function (string $name, array $eintrag, ?int $tmdb = null) use ($regeln): bool {
    return $regeln->jahrStimmt(new \App\Decision\ReleaseCandidate(
        release: new \App\Indexer\ReleaseInfo($name, '', '', 0, null, 0, '', tmdbId: $tmdb),
        parsed: (new \App\Parser\ReleaseParser())->parse($name), item: $eintrag, units: [], profile: [],
    )) === null;
};
$f = ['media_type' => 'movie', 'year' => 2026, 'tmdb_id' => 990026];
$check('Ein Jahr Abstand ist erlaubt, zwei nicht',
    $urteil('Restless.Echo.2025.German.1080p.WEB-GRP', $f) && !$urteil('Restless.Echo.2024.German.1080p.WEB-GRP', $f));
$check('Ohne Jahr im Namen oder am Eintrag wird nichts abgelehnt',
    $urteil('Restless.Echo.German.1080p.WEB-GRP', $f) && $urteil($alt, ['year' => null] + $f));
$check('Dieselbe TMDB-Nummer geht vor', $urteil($alt, $f, 990026) && !$urteil($alt, $f, 1576));
$check('Bei Serien zählt das Jahr nicht',
    $urteil('Damm.2024.S01E01.German.1080p.WEB-GRP', ['media_type' => 'series', 'year' => 2017, 'tmdb_id' => 1]));

$database->execute('DELETE FROM media_item WHERE id = ?', [$gleich]);

// --- Derselbe Film unter leicht anderem Namen (0.8.48) ----------------------
// «Stormy Night - Eine eisige Überraschung» heisst bei den Releasegruppen
// «Stormy.Night.2.Eine.eisige.Ueberraschung». Die Suche verwarf sie alle.
$nacht = $database->insert('media_item', ['media_type' => 'movie', 'title' => 'Sandnacht - Eine tödliche Düne',
    'sort_title' => 'sandnacht', 'clean_title' => 'sandnachteinetoedlicheduene', 'year' => 2026, 'tmdb_id' => 880002,
    'imdb_id' => 'tt8800020', 'monitored' => 1, 'last_info_sync' => date('Y-m-d H:i:s'),
    'quality_profile_id' => (int) $database->scalar("SELECT id FROM quality_profile WHERE name LIKE 'HD%' ORDER BY id LIMIT 1")]);
$database->insert('media_unit', ['item_id' => $nacht, 'monitored' => 1]);
$nebentitel = static function (string ...$namen) use ($database, $nacht): void {
    $database->execute('DELETE FROM media_alias WHERE item_id = ?', [$nacht]);
    foreach ($namen as $n) {
        $database->insert('media_alias', ['item_id' => $nacht, 'title' => $n, 'source' => 'metadata',
            'clean_title' => (new \App\Parser\ReleaseParser())->normaliseForMatching($n)]);
    }
};
$leeren = static function () use ($database, $nacht): void {
    $database->execute('DELETE FROM queue_item WHERE item_id = ?', [$nacht]);
    $database->execute('DELETE FROM history WHERE item_id = ?', [$nacht]);
    $database->execute('DELETE FROM pending_release');
};
$start = static function (string $klasse, array $titel, array $body = []) use ($database, $config): string {
    $task = new $klasse($database, $config, new \App\Core\Logger($database, 'probe', false));
    $task->weg = new WegIndexer(static fn (): bool => true, $titel);
    $id = $database->insert('command', ['name' => 'Probe', 'status' => 'started']);
    $task->run($body, new TaskProgress($database, $id));
    $meldung = (string) $database->scalar('SELECT message FROM command WHERE id = ?', [$id]);
    $database->execute('DELETE FROM command WHERE id = ?', [$id]);

    return $meldung;
};
/** Was RSS und gezielte Suche holen: [RSS, Suche], je true oder false. */
$holt = static function (string $name, array $merkmale) use ($database, $nacht, $leeren, $start): array {
    $antwort = [];
    foreach ([[WegRss::class, []], [WegSuche::class, ['item_id' => $nacht]]] as [$klasse, $body]) {
        $leeren();
        $start($klasse, [[$name, $merkmale]], $body);
        $antwort[] = (int) $database->scalar('SELECT COUNT(*) FROM queue_item WHERE item_id = ?', [$nacht]) === 1;
    }
    $leeren();

    return $antwort;
};
$zwei = 'Sandnacht.2.Eine.toedliche.Duene.2026.German.DL.1080p.WEB-DL.x264-GRP';
$tmdb = ['tmdbid' => 880002];
$check('Mit derselben TMDB-Nummer darf die «2» dazukommen, bei RSS und Suche', $holt($zwei, $tmdb) === [true, true]);
$check('Mit der IMDb-Nummer ebenso', $holt($zwei, ['imdb' => '8800020']) === [true, true]);
$check('Auch ohne den Untertitel', $holt('Sandnacht.2.2026.German.DL.1080p.WEB-DL.x264-GRP', $tmdb) === [true, true]);
$check('Ohne Nummer bleibt es beim Namen', $holt($zwei, []) === [false, false]);
$check('Eine andere Nummer hilft nicht', $holt($zwei, ['tmdbid' => 880003]) === [false, false]);
$check('Das Jahr muss genau stimmen', $holt(str_replace('2026', '2025', $zwei), $tmdb) === [false, false]
    && $holt(str_replace('.2026', '', $zwei), $tmdb) === [false, false]);
$check('Fremde Wörter gehören zu etwas anderem',
    $holt('Sandnacht.2.The.Making.Of.2026.German.DL.1080p.WEB-DL.x264-GRP', $tmdb) === [false, false]);
$check('Ein anderer Anfang auch', $holt('Eine.toedliche.Duene.2026.German.DL.1080p.WEB-DL.x264-GRP', $tmdb) === [false, false]);
$nebentitel('Sandnacht II');
$check('«II» und «2» sind dieselbe Nummer', $holt($zwei, $tmdb) === [true, true]);
$check('Aber Teil 3 ist nicht Teil 2', $holt(str_replace('.2.', '.3.', $zwei), $tmdb) === [false, false]);
$nebentitel();

$leeren();
$start(WegSuche::class, [['Sandnacht.2.Eine.toedliche.Duene.2026.German.MIC.Dubbed.1080p.TS.x264-GRP', $tmdb]], ['item_id' => $nacht]);
$grund = (string) $database->scalar('SELECT last_search_reason FROM media_unit WHERE item_id = ?', [$nacht]);
$check('Ein Kinomitschnitt wird erkannt und an der Qualität abgelehnt', $grund === 'Qualität', $grund);

// Zurueckgehalten: beim Freigeben wird neu zugeordnet, und die Nummer muss noch da sein.
$verzug = $database->all('SELECT id, usenet_delay, bypass_if_highest_quality FROM delay_profile');
$database->execute('UPDATE delay_profile SET usenet_delay = 600, bypass_if_highest_quality = 0');
$leeren();
$start(WegRss::class, [[$zwei, $tmdb]]);
$wartet = (int) $database->scalar('SELECT COUNT(*) FROM pending_release WHERE item_id = ?', [$nacht]);
$database->execute('UPDATE pending_release SET release_at = NOW() - INTERVAL 1 MINUTE');
final class WegFreigabe extends \App\Task\Handler\ReleasePendingTask
{
    public ?HttpClientInterface $weg = null;

    protected function httpClient(): HttpClientInterface
    {
        return $this->weg;
    }
}
$start(WegFreigabe::class, []);
$check('Zurückgehalten und nach der Wartezeit geholt', $wartet === 1
    && (int) $database->scalar('SELECT COUNT(*) FROM queue_item WHERE item_id = ?', [$nacht]) === 1);
foreach ($verzug as $zeile) {
    $database->update('delay_profile', ['usenet_delay' => (int) $zeile['usenet_delay'],
        'bypass_if_highest_quality' => (int) $zeile['bypass_if_highest_quality']], 'id = ?', [(int) $zeile['id']]);
}

// Von Hand: die Seite «Releases» zeigt es, und Holen findet den Eintrag wieder.
$leeren();
$liste = static fn (array $titel): array => (new \App\Indexer\ReleaseSuche($database, $config,
    new WegIndexer(static fn (): bool => true, $titel)))->suche($nacht);
$befund = $liste([[$zwei, $tmdb], 'Etwas.Anderes.2026.German.1080p.WEB.x264-GRP']);
$check('Die Seite «Releases» zeigt es samt Nummer und zählt, was nicht passt',
    array_column($befund['treffer'], 'tmdb_id', 'titel') === [$zwei => 880002] && $befund['verworfen'] === 1);
$check('Passt gar nichts, bleibt die Zahl', ($leer2 = $liste([$zwei, 'Etwas.Anderes.2026.German.1080p.WEB.x264-GRP']))['treffer'] === []
    && $leer2['verworfen'] === 2);
$vonHandHolen = static function (array $dazu) use ($database, $config, $nacht, $zwei, $wegId): string {
    $id = $database->insert('command', ['name' => 'GrabRelease', 'status' => 'started']);
    try {
        (new VonHandGeholt($database, $config, new Logger($database, 'GrabRelease', false)))->run(['item_id' => $nacht, 'unit_id' => null,
            'titel' => $zwei, 'download' => 'https://indexer.test/nzb/nacht', 'guid' => 'nacht', 'indexer' => $wegId, ...$dazu],
            new TaskProgress($database, $id));
    } catch (\RuntimeException $fehler) {
        return $fehler->getMessage();
    }

    return 'geholt';
};
$check('Holen ohne Nummer scheitert weiter am Namen', str_contains($vonHandHolen([]), 'keinem Eintrag zuordnen'));
$check('Mit der Nummer aus der Trefferliste nicht mehr', $vonHandHolen(['tmdb_id' => 880002, 'imdb_id' => null]) === 'geholt'
    && (int) $database->scalar('SELECT COUNT(*) FROM queue_item WHERE item_id = ?', [$nacht]) === 1);
$leeren();
$database->execute('DELETE FROM media_item WHERE id = ?', [$nacht]);

$database->execute('DELETE FROM indexer WHERE id = ?', [$wegId]);
$database->execute('UPDATE indexer SET enable_rss = 1, enable_auto_search = 1');
foreach ($zurueck as $zeile) {
    $database->update('media_item', ['monitored' => (int) $zeile['monitored']], 'id = ?', [(int) $zeile['id']]);
}
