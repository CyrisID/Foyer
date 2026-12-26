<?php

declare(strict_types=1);

/**
 * Prueft Downloadabgleich und Import, ohne Usenet-Zugang.
 *
 * Vorbedingung: eingerichtete Datenbank mit Bestand, Metadaten und einer
 * gefuellten Warteschlange (siehe acquisition_test.php).
 * Aufruf:  php tests\import_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/doubles/FakeNewznabHttp.php';
require __DIR__ . '/doubles/FakeUsenetHttp.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpClientInterface;
use App\Core\Logger;
use App\Task\Handler\CheckDownloadsTask;
use App\Task\Handler\ProcessImportsTask;
use App\Task\Handler\ScanLibraryTask;
use App\Task\TaskProgress;
use App\Testing\FakeUsenetHttp;

$root = dirname(__DIR__);
$settings = require $root . '/config/config.php';
date_default_timezone_set($settings['app']['timezone'] ?? 'Europe/Berlin');

$database = new Database($settings['db']);
$config   = new Config($database, $root . '/config/config.php');

final class TestableCheckDownloadsTask extends CheckDownloadsTask
{
    public FakeUsenetHttp $fake;

    protected function httpClient(): HttpClientInterface
    {
        return $this->fake ??= new FakeUsenetHttp();
    }

    /** Erzeugt das Doppel vorab, damit der Test es vor dem Lauf befuellen kann. */
    public function httpClientForTest(): FakeUsenetHttp
    {
        return $this->httpClient();
    }
}

final class TestableProcessImportsTask extends ProcessImportsTask
{
    public FakeUsenetHttp $fake;

    protected function httpClient(): HttpClientInterface
    {
        return $this->fake ??= new FakeUsenetHttp();
    }
}

$check = static function (string $label, bool $ok, string $detail = ''): void {
    printf("  %-58s %s%s\n", $label, $ok ? 'ok' : 'FEHLGESCHLAGEN', $detail === '' ? '' : "  ($detail)");
};

// --- Ablageordner des Download-Clients nachbauen ---------------------------

$dropDir = '/tmp/downloads';
exec('rm -rf ' . escapeshellarg($dropDir));

$queue = $database->all('SELECT * FROM queue_item ORDER BY id');

if ($queue === []) {
    exit("Die Warteschlange ist leer. Erst tests\\acquisition_test.php ausführen.\n");
}

echo str_repeat('=', 78) . "\nABLAGEORDNER VORBEREITEN\n" . str_repeat('=', 78) . "\n";

foreach ($queue as $entry) {
    $folder = $dropDir . '/' . preg_replace('/[^A-Za-z0-9._-]/', '.', (string) $entry['title']);
    mkdir($folder, 0o775, true);

    // Ein Staffelpaket enthaelt viele Dateien, ein Einzelrelease eine.
    if (str_contains((string) $entry['title'], 'S01.COMPLETE')) {
        for ($episode = 1; $episode <= 10; $episode++) {
            file_put_contents(
                sprintf('%s/Damm.S01E%02d.GERMAN.2160p.NF.WEBRip.x265-GRUPPE.mkv', $folder, $episode),
                str_repeat("\0", 2_000_000)
            );
        }

        // Beiwerk, das nicht importiert werden darf.
        mkdir("$folder/Sample", 0o775, true);
        file_put_contents("$folder/Sample/sample.mkv", str_repeat("\0", 50_000));
        file_put_contents("$folder/Damm.S01-trailer.mkv", str_repeat("\0", 40_000));
    } else {
        file_put_contents(
            $folder . '/' . $entry['title'] . '.mkv',
            str_repeat("\0", 2_000_000)
        );
    }

    $database->update('queue_item', ['output_path' => $folder], 'id = ?', [$entry['id']]);
    printf("  %-52s -> %s\n", substr((string) $entry['title'], 0, 51), basename($folder));
}

// --- Downloadabgleich ------------------------------------------------------

echo "\n" . str_repeat('=', 78) . "\nDOWNLOADABGLEICH\n" . str_repeat('=', 78) . "\n";

$database->execute("UPDATE queue_item SET status = 'queued', size_left = size, output_path = NULL");

$checkId = $database->insert('command', ['name' => 'CheckDownloads', 'status' => 'started']);
$checker = new TestableCheckDownloadsTask($database, $config, new Logger($database, 'CheckDownloads', false));

// Erster Durchgang: alle Auftraege laufen noch, einer davon halb fertig.
$fresh = $database->all('SELECT * FROM queue_item ORDER BY id');

$checker->httpClientForTest();

foreach ($fresh as $position => $entry) {
    $folder = $dropDir . '/' . preg_replace('/[^A-Za-z0-9._-]/', '.', (string) $entry['title']);

    if ($position === 0) {
        // Einer laeuft noch.
        $checker->fake->reportDownloading(
            (string) $entry['download_id'], (string) $entry['title'],
            (int) $entry['size'], (int) ($entry['size'] / 2)
        );
    } elseif ($position === 1) {
        // Einer ist fehlgeschlagen.
        $checker->fake->reportFailed(
            (string) $entry['download_id'], (string) $entry['title'], 'Zu wenig Blöcke zur Reparatur'
        );
    } else {
        $checker->fake->reportCompleted(
            (string) $entry['download_id'], (string) $entry['title'], (int) $entry['size'], $folder
        );
    }
}

$checker->run([], new TaskProgress($database, $checkId));

echo "\nBILANZ: " . $database->scalar('SELECT message FROM command WHERE id = ?', [$checkId]) . "\n";

$check(
    'Laufender Auftrag zeigt Fortschritt',
    (int) $database->scalar("SELECT COUNT(*) FROM queue_item WHERE status = 'downloading' AND size_left > 0") === 1
);
$check(
    'Fertige Aufträge wurden erkannt',
    (int) $database->scalar("SELECT COUNT(*) FROM queue_item WHERE status = 'completed'") === count($queue) - 2,
    (string) $database->scalar("SELECT COUNT(*) FROM queue_item WHERE status = 'completed'")
);
$check(
    'Ablageordner wurde übernommen',
    (int) $database->scalar("SELECT COUNT(*) FROM queue_item WHERE output_path IS NOT NULL") > 0
);
$check(
    'Fehlgeschlagener Auftrag wurde erkannt',
    (int) $database->scalar("SELECT COUNT(*) FROM queue_item WHERE status = 'failed'") === 1
);
$check(
    'Fehlgeschlagenes Release steht auf der Sperrliste',
    (int) $database->scalar("SELECT COUNT(*) FROM blocklist WHERE message LIKE '%Blöcke%'") === 1
);
$check(
    'Fehlschlag steht im Verlauf',
    (int) $database->scalar("SELECT COUNT(*) FROM history WHERE event_type = 'download_failed'") > 0
);
$check(
    'Import wurde selbsttätig angestoßen',
    (int) $database->scalar("SELECT COUNT(*) FROM command WHERE name = 'ProcessImports' AND trigger_source = 'system'") > 0
);

// --- Import ----------------------------------------------------------------

echo "\n" . str_repeat('=', 78) . "\nIMPORT\n" . str_repeat('=', 78) . "\n";

$filesBefore = (int) $database->scalar('SELECT COUNT(*) FROM media_file');

$importId = $database->insert('command', ['name' => 'ProcessImports', 'status' => 'started']);
// Mit Papierkorb wie im Betrieb: Videodateien, die ein Import nicht uebernimmt,
// wandern dorthin, statt mit dem Ablageordner verloren zu gehen. Ohne Papierkorb
// bliebe ein solcher Ordner stehen.
exec('rm -rf /tmp/papierkorb-import');
$config->saveSetting('recycle_bin_path', '/tmp/papierkorb-import');
$importer = new TestableProcessImportsTask($database, $config, new Logger($database, 'ProcessImports', true));
$importer->run([], new TaskProgress($database, $importId));

echo "\nBILANZ: " . $database->scalar('SELECT message FROM command WHERE id = ?', [$importId]) . "\n";

echo "\nNEU ABGELEGTE DATEIEN\n" . str_repeat('-', 78) . "\n";

foreach ($database->all(
    'SELECT i.title, f.relative_path, q.title AS quality
       FROM media_file f
       JOIN media_item i ON i.id = f.item_id
       JOIN quality_definition q ON q.quality_id = f.quality_id
      WHERE f.original_path IS NOT NULL
   ORDER BY i.title, f.relative_path'
) as $row) {
    printf("  %-20s %-46s %s\n", substr((string) $row['title'], 0, 19), substr((string) $row['relative_path'], 0, 45), $row['quality']);
}

echo "\nPRUEFUNGEN\n" . str_repeat('-', 78) . "\n";

$filesAfter = (int) $database->scalar('SELECT COUNT(*) FROM media_file');
$check('Dateien wurden importiert', $filesAfter > $filesBefore, "$filesBefore -> $filesAfter");

$check(
    'Staffelpaket ergab zehn einzelne Dateien',
    (int) $database->scalar(
        "SELECT COUNT(*) FROM media_file f JOIN media_item i ON i.id = f.item_id
          WHERE i.title = 'Damm' AND f.original_path IS NOT NULL"
    ) === 10
);
$check(
    'Vorschau und Trailer wurden nicht importiert',
    (int) $database->scalar("SELECT COUNT(*) FROM media_file WHERE relative_path LIKE '%ample%' OR relative_path LIKE '%trailer%'") === 0
);
$check(
    'Umbenennung nach Vorlage',
    (int) $database->scalar("SELECT COUNT(*) FROM media_file WHERE relative_path LIKE '%S01E01%' AND relative_path LIKE '%Damm - %'") > 0,
    (string) $database->scalar("SELECT relative_path FROM media_file WHERE relative_path LIKE '%Damm - S01E01%' LIMIT 1")
);
$check(
    'Staffelordner wurde angelegt',
    (int) $database->scalar("SELECT COUNT(*) FROM media_file WHERE relative_path LIKE 'Staffel %'") > 0
);

$upgraded = $database->one(
    "SELECT f.relative_path, q.title AS quality FROM media_file f
       JOIN media_item i ON i.id = f.item_id
       JOIN quality_definition q ON q.quality_id = f.quality_id
       JOIN unit_file uf ON uf.file_id = f.id
       JOIN media_unit u ON u.id = uf.unit_id
       JOIN media_group g ON g.id = u.group_id
      WHERE i.title = 'The Exilant' AND g.number = 5 AND u.number = 2"
);
$check(
    'Aufwertung hat die alte Datei ersetzt',
    $upgraded !== null && $upgraded['quality'] === 'WEBDL-2160p',
    $upgraded['quality'] ?? 'keine Datei'
);
$check(
    'Nur eine Datei je Folge nach der Aufwertung',
    (int) $database->scalar(
        "SELECT COUNT(*) FROM (SELECT unit_id FROM unit_file GROUP BY unit_id HAVING COUNT(*) > 1) x"
    ) === 0
);

$check(
    'Aufträge stehen als importiert',
    (int) $database->scalar("SELECT COUNT(*) FROM queue_item WHERE status = 'imported'") > 0
);
$check(
    'Import steht im Verlauf',
    (int) $database->scalar("SELECT COUNT(*) FROM history WHERE event_type = 'download_folder_imported'") > 0
);

// Geraeumt wird nur, was importiert wurde. Der noch laufende und der
// fehlgeschlagene Auftrag behalten ihren Ordner.
$leftovers = glob($dropDir . '/*') ?: [];
$check(
    'Nicht übernommene Folgen liegen im Papierkorb statt im Nichts',
    count(glob('/tmp/papierkorb-import/*/*.mkv') ?: []) > 0
);
$check(
    'Nur importierte Ablageordner wurden geräumt',
    count($leftovers) === 2,
    count($leftovers) . ' Reste: laufend und fehlgeschlagen'
);

// --- Kreislauf: Scan darf nichts doppeln -----------------------------------

echo "\n" . str_repeat('=', 78) . "\nKREISLAUF: ERNEUTER ORDNER-SCAN\n" . str_repeat('=', 78) . "\n";

$before = [
    'items' => (int) $database->scalar('SELECT COUNT(*) FROM media_item'),
    'files' => (int) $database->scalar('SELECT COUNT(*) FROM media_file'),
    'links' => (int) $database->scalar('SELECT COUNT(*) FROM unit_file'),
];

$scanId = $database->insert('command', ['name' => 'ScanLibrary', 'status' => 'started']);
(new ScanLibraryTask($database, $config, new Logger($database, 'ScanLibrary', false)))
    ->run([], new TaskProgress($database, $scanId));

echo $database->scalar('SELECT message FROM command WHERE id = ?', [$scanId]) . "\n\n";

$after = [
    'items' => (int) $database->scalar('SELECT COUNT(*) FROM media_item'),
    'files' => (int) $database->scalar('SELECT COUNT(*) FROM media_file'),
    'links' => (int) $database->scalar('SELECT COUNT(*) FROM unit_file'),
];

echo 'vorher:  ' . json_encode($before) . "\n";
echo 'nachher: ' . json_encode($after) . "\n";
$check('Scan erkennt die eigenen Dateien wieder', $before === $after);

// --- Sample neben dem Film (Marlena, UHD) ------------------------------------
// Ein UHD-Sample ist groesser als 200 MB und rutschte deshalb durch. Alphabetisch
// kam «…-sample.mkv» vor «….mkv»: das Sample wurde der Film, der echte Film galt
// danach als «nicht besser» und ging mit dem Ablageordner endgueltig verloren.
echo "\n== Sample neben dem Film\n";

$gross = static function (string $datei, int $mb): void {
    copy('/tmp/muster/2160p.mkv', $datei);
    $h = fopen($datei, 'r+');
    ftruncate($h, $mb * 1024 * 1024);          // sparsam: belegt keinen Platz
    fclose($h);
};
exec('rm -rf /tmp/downloads-probe /tmp/papierkorb-probe');
$marlena = '/tmp/downloads-probe/Marlena.1996.German.DL.2160p.UHD.BluRay.x265-WERKBANK';
mkdir($marlena, 0o775, true);
$gross($marlena . '/marlena.1996.german.dl.2160p.uhd.bluray.x265-werkbank.mkv', 1600);
$gross($marlena . '/marlena.1996.german.dl.2160p.uhd.bluray.x265-werkbank-sample.mkv', 300);
$gefunden = array_map(static fn ($f) => $f->filename, (new \App\Library\FileScanner())->videoFiles($marlena));
$check('Scanner: das 300-MB-Sample neben dem Film fällt heraus',
    $gefunden === ['marlena.1996.german.dl.2160p.uhd.bluray.x265-werkbank.mkv'], implode(', ', $gefunden));

mkdir('/tmp/downloads-probe/Sample (2023)', 0o775, true);
$gross('/tmp/downloads-probe/Sample (2023)/Sample.2023.1080p.WEB-DL.mkv', 300);
$check('Ein Film, der «Sample» heißt, bleibt',
    count((new \App\Library\FileScanner())->videoFiles('/tmp/downloads-probe/Sample (2023)')) === 1);

// Zwei Videodateien fuer denselben Film: die groessere muss gewinnen, auch wenn
// sie alphabetisch hinten steht; die kleinere kommt in den Papierkorb statt ins Nichts.
$config->saveSetting('recycle_bin_path', '/tmp/papierkorb-probe');
$zweiDateien = '/tmp/downloads-probe/Zwei.Dateien.2160p';
mkdir($zweiDateien, 0o775, true);
$gross($zweiDateien . '/film.2160p.a.mkv', 300);
$gross($zweiDateien . '/film.2160p.b.mkv', 1600);
file_put_contents($zweiDateien . '/film.nfo', 'nfo');

$filmId   = (int) $database->scalar("SELECT id FROM media_item WHERE media_type = 'movie' ORDER BY id LIMIT 1");
$database->execute('DELETE uf FROM unit_file uf JOIN media_unit u ON u.id = uf.unit_id WHERE u.item_id = ?', [$filmId]);
$klient   = $database->insert('download_client', ['name' => 'Probe', 'implementation' => 'sabnzbd', 'priority' => 9,
    'remove_completed' => 1, 'remove_failed' => 1,
    'settings' => json_encode(['host' => 'sab.test', 'port' => 8080, 'api_key' => 'x'])]);
$auftrag  = $database->insert('queue_item', ['item_id' => $filmId, 'download_client_id' => $klient,
    'download_id' => 'probe-zwei', 'title' => 'Zwei.Dateien.2160p', 'status' => 'completed',
    'output_path' => $zweiDateien, 'quality_id' => 0]);
$probeImport = new TestableProcessImportsTask($database, $config, new Logger($database, 'ProcessImports', false));
$probeImport->run([], new TaskProgress($database, $database->insert('command', ['name' => 'ProcessImports', 'status' => 'started'])));

$groesse = (int) $database->scalar(
    'SELECT MAX(f.size) FROM media_file f JOIN unit_file uf ON uf.file_id = f.id JOIN media_unit u ON u.id = uf.unit_id WHERE u.item_id = ?',
    [$filmId]
);
$check('Übernommen wird die größte Datei, nicht die alphabetisch erste', $groesse === 1600 * 1024 * 1024,
    round($groesse / 1048576) . ' MB');
$check('Die andere liegt im Papierkorb', is_file('/tmp/papierkorb-probe/' . date('Y-m-d') . '/film.2160p.a.mkv'));
$check('Der Ablageordner ist geräumt', !is_dir($zweiDateien));

// Ohne Papierkorb wird nichts endgueltig geloescht: der Ordner bleibt stehen.
$config->saveSetting('recycle_bin_path', '');
$ohneKorb = '/tmp/downloads-probe/Ohne.Korb';
mkdir($ohneKorb, 0o775, true);
$gross($ohneKorb . '/rest.mkv', 20);
(new \App\Library\FileMover($config, new Logger($database, 'probe', false)))->removeDownloadFolder($ohneKorb);
$check('Ohne Papierkorb bleibt ein Ordner mit Videodateien stehen', is_file($ohneKorb . '/rest.mkv'));
exec('rm -rf /tmp/downloads-probe /tmp/papierkorb-probe');

// --- Von Hand geloeschte Datei blockiert den Import nicht --------------------
// Marlena, zweiter Teil: das Sample war im Explorer geloescht, stand aber noch in
// der Datenbank. Der echte Film galt dagegen als «nicht besser» und blieb liegen.
echo "\n== Gelöschte Datei im Weg\n";
$config->saveSetting('recycle_bin_path', '/tmp/papierkorb-probe');
$alt = $database->one(
    'SELECT f.id, f.relative_path, i.path FROM media_file f JOIN media_item i ON i.id = f.item_id
       JOIN unit_file uf ON uf.file_id = f.id WHERE f.item_id = ? ORDER BY f.id DESC LIMIT 1',
    [$filmId]
);
@unlink($alt['path'] . '/' . $alt['relative_path']);
$nochmal = '/tmp/downloads-probe/Nochmal.2160p';
mkdir($nochmal . '/Sample', 0o775, true);
$gross($nochmal . '/film.2160p.c.mkv', 1600);
$gross($nochmal . '/Sample/film.2160p.c-sample.mkv', 300);
$check('Scanner: Sample im Unterordner «Sample» fällt heraus',
    array_map(static fn ($f) => $f->filename, (new \App\Library\FileScanner())->videoFiles($nochmal)) === ['film.2160p.c.mkv']);
$database->insert('queue_item', ['item_id' => $filmId, 'download_client_id' => $klient,
    'download_id' => 'probe-nochmal', 'title' => 'Nochmal.2160p', 'status' => 'completed',
    'output_path' => $nochmal, 'quality_id' => 0]);
$probeImport->run([], new TaskProgress($database, $database->insert('command', ['name' => 'ProcessImports', 'status' => 'started'])));
$check('Der Film wird übernommen, obwohl die gelöschte Datei noch eingetragen war',
    (string) $database->scalar("SELECT status FROM queue_item WHERE download_id = 'probe-nochmal'") === 'imported');
$check('Der Eintrag der gelöschten Datei ist weg',
    (int) $database->scalar('SELECT COUNT(*) FROM media_file WHERE id = ?', [(int) $alt['id']]) === 0);
exec('rm -rf /tmp/downloads-probe /tmp/papierkorb-probe');

// --- Ueberfluessig: nichts besser, trotzdem aufgeraeumt ------------------------
// Bisher blieb ein solcher Auftrag als Hinweis stehen, samt Ordner in complete
// und Eintrag beim Client. Jetzt ist er erledigt, der Release gesperrt, und was
// nicht uebernommen wurde, liegt im Papierkorb.
echo "\n== Überflüssiger Download\n";
$config->saveSetting('recycle_bin_path', '/tmp/papierkorb-probe');
$gleich = '/tmp/downloads-probe/Gleich.2160p';
mkdir($gleich, 0o775, true);
$gross($gleich . '/film.2160p.d.mkv', 1600);
$database->insert('queue_item', ['item_id' => $filmId, 'download_client_id' => $klient,
    'download_id' => 'probe-gleich', 'title' => 'Gleich.2160p', 'status' => 'completed',
    'output_path' => $gleich, 'quality_id' => 0]);
$probeImport->run([], new TaskProgress($database, $database->insert('command', ['name' => 'ProcessImports', 'status' => 'started'])));
$zeile = $database->one("SELECT status, status_message FROM queue_item WHERE download_id = 'probe-gleich'");
$check('Überflüssig: erledigt statt Hinweis', $zeile['status'] === 'imported'
    && str_starts_with((string) $zeile['status_message'], 'Übersprungen'), (string) $zeile['status_message']);
$check('Überflüssig: Ordner geräumt, die Datei liegt im Papierkorb',
    !is_dir($gleich) && is_file('/tmp/papierkorb-probe/' . date('Y-m-d') . '/film.2160p.d.mkv'));
$check('Überflüssig: Release gesperrt, damit er nicht wiederkommt',
    (int) $database->scalar("SELECT COUNT(*) FROM blocklist WHERE source_title = 'Gleich.2160p'") === 1);

// --- Drei Tage ohne Fortschritt --------------------------------------------------
echo "\n== Drei Tage ohne Fortschritt\n";
$vorVierTagen = date('Y-m-d H:i:s', time() - 4 * 86400);
$gb = 1024 ** 3;   // der Client meldet in MB; kleinere Zahlen wuerden zu null
foreach ([['probe-haengt', 'Haengt.2160p-GRP', 5 * $gb], ['probe-laeuft', 'Laeuft.2160p-GRP', 6 * $gb],
          ['probe-wartet', 'Wartet.2160p-GRP', 10 * $gb]] as [$id, $titel, $rest]) {
    $database->insert('queue_item', ['item_id' => $filmId, 'download_client_id' => $klient, 'download_id' => $id,
        'title' => $titel, 'status' => 'downloading', 'size' => 10 * $gb, 'size_left' => $rest, 'quality_id' => 0,
        'fortschritt_am' => $vorVierTagen]);
}
$database->execute("DELETE FROM command WHERE name = 'SearchWanted'");
$wache = new TestableCheckDownloadsTask($database, $config, new Logger($database, 'CheckDownloads', false));
$wache->httpClientForTest()->reportDownloading('probe-haengt', 'Haengt.2160p-GRP', 10 * $gb, 5 * $gb);   // steht
$wache->httpClientForTest()->reportDownloading('probe-laeuft', 'Laeuft.2160p-GRP', 10 * $gb, 4 * $gb);   // kam voran
$wache->httpClientForTest()->reportQueued('probe-wartet', 'Wartet.2160p-GRP', 10 * $gb);                // wartet nur
$wache->run([], new TaskProgress($database, $database->insert('command', ['name' => 'CheckDownloads', 'status' => 'started'])));
$haengt = $database->one("SELECT status, status_message FROM queue_item WHERE download_id = 'probe-haengt'");
$laeuft = $database->one("SELECT status, fortschritt_am FROM queue_item WHERE download_id = 'probe-laeuft'");
$check('Drei Tage ohne Fortschritt: abgebrochen', $haengt['status'] === 'failed'
    && str_contains((string) $haengt['status_message'], 'Tagen'), (string) $haengt['status_message']);
$check('… Release gesperrt', (int) $database->scalar("SELECT COUNT(*) FROM blocklist WHERE source_title = 'Haengt.2160p-GRP'") === 1);
$check('… und es wird sofort Ersatz gesucht',
    (int) $database->scalar("SELECT COUNT(*) FROM command WHERE name = 'SearchWanted' AND status = 'queued'") > 0);
$check('Wer vorankommt, bleibt, und die Uhr beginnt neu', $laeuft['status'] === 'downloading'
    && strtotime((string) $laeuft['fortschritt_am']) > time() - 600);
$check('Wer in der Warteschlange wartet, wird nie abgebrochen',
    (string) $database->scalar("SELECT status FROM queue_item WHERE download_id = 'probe-wartet'") !== 'failed');
exec('rm -rf /tmp/downloads-probe /tmp/papierkorb-probe');

// --- Nach «falsche Sprache» muss die Ersatzsuche die Folge wieder nehmen -------
// Der gescheiterte Auftrag bleibt sichtbar, samt Verknuepfung zur Folge. Die
// Suche nach Fehlendem schloss jede verknuepfte Folge aus, auch bei einem
// gescheiterten Auftrag.
echo "\n== Ersatzsuche nach gescheitertem Auftrag\n";
$folge = $database->one(
    "SELECT u.id, u.item_id FROM media_unit u JOIN media_item i ON i.id = u.item_id
      WHERE i.media_type = 'series' AND u.monitored = 1 AND i.monitored = 1 AND i.last_info_sync IS NOT NULL
        AND (u.air_date IS NULL OR u.air_date <= CURDATE())
        AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)
        AND NOT EXISTS (SELECT 1 FROM queue_unit qu WHERE qu.unit_id = u.id)
      ORDER BY u.id LIMIT 1"
);
$suche = new \App\Task\Handler\SearchWantedTask($database, $config, new Logger($database, 'SearchWanted', false));
$ziele = new ReflectionMethod($suche, 'missingTargets');
$gesucht = static fn (): bool => in_array((int) $folge['id'],
    array_map(static fn (array $z): int => (int) $z['unit_id'], $ziele->invoke($suche, ['item_id' => (int) $folge['item_id']])), true);
$check('Ausgangslage: die fehlende Folge ist ein Suchziel', $gesucht());
$auftragId = $database->insert('queue_item', ['item_id' => (int) $folge['item_id'], 'download_client_id' => $klient,
    'download_id' => 'probe-sprache', 'title' => 'Folge.Falsche.Sprache', 'status' => 'failed',
    'status_message' => 'Import: falsche Sprache: verlangt Deutsch, die Datei hat Englisch', 'quality_id' => 0]);
$database->insert('queue_unit', ['queue_id' => $auftragId, 'unit_id' => (int) $folge['id']]);
$check('Nach gescheitertem Auftrag bleibt sie ein Suchziel', $gesucht());
$database->execute("UPDATE queue_item SET status = 'downloading' WHERE id = ?", [$auftragId]);
$check('Solange ein Auftrag läuft, nicht', !$gesucht());


// --- Ohne offene Aufträge genügt die Zustandsfrage --------------------------
//
// Steht zu einem Client nichts an, holte der Abgleich trotzdem jede Minute
// Warteschlange und Verlauf (bei NZBGet ohne Begrenzung) — produktiv in drei
// von vier Läufen für nichts. Jetzt fragt er nur, ob der Client erreichbar ist
// und ob er steht.
echo "\n== Ohne offene Aufträge genügt die Zustandsfrage\n";
$database->execute("DELETE FROM queue_item WHERE status <> 'imported'");
$clients = (int) $database->scalar('SELECT COUNT(*) FROM download_client WHERE enabled = 1');
$ruhig = new TestableCheckDownloadsTask($database, $config, new Logger($database, 'CheckDownloads', false));
$ruhig->httpClientForTest()->calls = [];
$ruhig->run([], new TaskProgress($database, $database->insert('command', ['name' => 'CheckDownloads', 'status' => 'started'])));
$abrufe = count(array_filter($ruhig->fake->calls, static fn (string $c): bool => str_contains($c, 'sab.test')));
$check('Je Client nur eine Anfrage', $abrufe === $clients, "$abrufe Anfragen bei $clients Clients");
$check('Und kein Ausfall gemeldet',
    (int) $database->scalar("SELECT COUNT(*) FROM config WHERE name LIKE 'client_stoerung_%'") === 0);


// --- Ein Importhindernis wartet auf seine Ursache, nicht auf die Uhr --------
//
// Bis 0.8.11 legte der Abgleich einen gescheiterten Import jede Minute wieder
// vor, 0.8.12 eine halbe Stunde spaeter, gleich woran es lag. Jetzt traegt der
// Auftrag die Ursache: liegt sie an der Umgebung, wird jede Minute nachgesehen,
// ob sie behoben ist; sonst nach 1, 2, 4, 8 und dann alle 15 Minuten.
// Ausfuehrlich in hindernis_test.php; hier nur das Zusammenspiel mit dem
// Abgleich.
echo "\n== Ein Importhindernis wartet auf seine Ursache, nicht auf die Uhr\n";
$warnOrdner = '/tmp/downloads-probe/Warnprobe';
@mkdir($warnOrdner, 0o775, true);
file_put_contents($warnOrdner . '/warnprobe.2160p.mkv', 'x');
$warnung = $database->insert('queue_item', ['item_id' => $filmId, 'download_client_id' => $klient,
    'download_id' => 'probe-warn', 'title' => 'Warnprobe.2160p', 'status' => 'warning',
    'status_message' => 'Der Zielordner fehlt.', 'output_path' => $warnOrdner,
    'quality_id' => 0, 'hindernis' => 'ziel', 'hindernis_pfad' => '/tmp/gibt-es-nicht-warnprobe']);
$database->execute('UPDATE queue_item SET wieder_ab = NOW() + INTERVAL 1 MINUTE WHERE id = ?', [$warnung]);
$abgleichen = static function () use ($database, $config, $warnOrdner): string {
    $lauf = new TestableCheckDownloadsTask($database, $config, new Logger($database, 'CheckDownloads', false));
    $lauf->httpClientForTest()->reportCompleted('probe-warn', 'Warnprobe.2160p', 1, $warnOrdner);
    $lauf->run([], new TaskProgress($database, $database->insert('command', ['name' => 'CheckDownloads', 'status' => 'started'])));

    return (string) $database->scalar("SELECT status FROM queue_item WHERE download_id = 'probe-warn'");
};
$check('Vor dem nächsten Versuch bleibt er ein Hinweis', $abgleichen() === 'warning');
$database->execute('UPDATE queue_item SET wieder_ab = NOW() - INTERVAL 1 MINUTE WHERE id = ?', [$warnung]);
$check('Auch danach, solange der Zielordner fehlt, obwohl der Client «fertig» meldet', $abgleichen() === 'warning');
$database->execute('UPDATE queue_item SET hindernis_pfad = ? WHERE id = ?', ['/tmp/downloads-probe', $warnung]);
$check('Ist er da, kommt der Auftrag sofort dran', $abgleichen() === 'completed');
$database->execute("DELETE FROM queue_item WHERE download_id = 'probe-warn'");
exec('rm -rf ' . escapeshellarg($warnOrdner));
