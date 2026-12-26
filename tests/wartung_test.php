<?php

declare(strict_types=1);

/**
 * Prueft die drei Wartungsaufgaben: Aufraeumen, Zustandspruefung, Sicherung.
 *
 * Sie loeschen Daten und fassen das Dateisystem an, also sind sie genau die
 * Sorte Aufgabe, die man nicht ungeprueft nachts laufen lassen moechte.
 *
 * Aufruf: php tests/wartung_test.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Task\Handler\BackupDatabaseTask;
use App\Task\Handler\CheckHealthTask;
use App\Task\Handler\HousekeepingTask;
use App\Task\TaskProgress;

$settings = require __DIR__ . '/../config/config.php';
$database = new Database($settings['db']);
$config   = new Config($database, __DIR__ . '/../config/config.php');
$logger   = new Logger($database, 'test', false);

$bestanden = 0;
$gescheitert = 0;

function pruefe(string $was, mixed $ist, mixed $soll): void
{
    global $bestanden, $gescheitert;

    if ($ist === $soll) {
        printf("  %-56s ok\n", $was);
        $bestanden++;

        return;
    }

    printf("  %-56s FEHLGESCHLAGEN (erwartet %s, war %s)\n", $was,
        var_export($soll, true), var_export($ist, true));
    $gescheitert++;
}

function starte(object $aufgabe, Database $db, string $name): void
{
    $id = $db->insert('command', ['name' => $name, 'status' => 'started']);
    $aufgabe->run([], new TaskProgress($db, $id));
    $db->update('command', ['status' => 'completed', 'ended_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
}

// --- 1  Aufraeumen ---------------------------------------------------------

echo "\n== 1  Aufräumen\n";

// Ausgangszustand herstellen, damit der Lauf wiederholbar ist.
$database->execute('DELETE FROM app_log');
$database->execute('DELETE FROM history');
$database->execute('DELETE FROM app_session');
$database->execute('DELETE FROM health_check');
$database->execute("DELETE FROM root_folder WHERE path = '/gibt/es/nicht'");
$database->execute("DELETE FROM media_file WHERE relative_path = 'verwaist.mkv'");

for ($i = 0; $i < 50; $i++) {
    $database->execute(
        'INSERT INTO app_log (level, channel, message, logged_at) VALUES (?, ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY))',
        ['debug', 'test', "alte Debugzeile $i", 10]
    );
}

for ($i = 0; $i < 20; $i++) {
    $database->execute(
        'INSERT INTO app_log (level, channel, message, logged_at) VALUES (?, ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY))',
        ['info', 'test', "alte Infozeile $i", 60]
    );
}

for ($i = 0; $i < 15; $i++) {
    $database->execute(
        'INSERT INTO app_log (level, channel, message, logged_at) VALUES (?, ?, ?, NOW())',
        ['info', 'test', "frische Zeile $i"]
    );
}

$database->execute(
    'INSERT INTO app_log (level, channel, message, logged_at) VALUES (?, ?, ?, DATE_SUB(NOW(), INTERVAL 1 DAY))',
    ['debug', 'test', 'junge Debugzeile']
);

$database->execute(
    'INSERT INTO history (event_type, source_title, occurred_at) VALUES (?, ?, DATE_SUB(NOW(), INTERVAL 400 DAY))',
    ['grabbed', 'Uralt.Release-GRP']
);
$database->execute(
    'INSERT INTO history (event_type, source_title, occurred_at) VALUES (?, ?, NOW())',
    ['grabbed', 'Frisches.Release-GRP']
);

$database->execute(
    'INSERT INTO app_session (token, user_id, expires_at) VALUES (?, ?, DATE_SUB(NOW(), INTERVAL 1 DAY))',
    [str_repeat('a', 64), (int) $database->scalar('SELECT id FROM app_user LIMIT 1')]
);
$database->execute(
    'INSERT INTO app_session (token, user_id, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 7 DAY))',
    [str_repeat('b', 64), (int) $database->scalar('SELECT id FROM app_user LIMIT 1')]
);

// Eine verwaiste Datei: angelegt, aber nie verknüpft.
$verwaist = $database->insert('media_file', [
    'item_id'       => (int) $database->scalar('SELECT id FROM media_item LIMIT 1'),
    'relative_path' => 'verwaist.mkv',
    'size'          => 123,
    'quality_id'    => 15,
    'added_at'      => date('Y-m-d H:i:s', time() - 3 * 86400),
]);

// Ein Papierkorb mit einem alten und einem frischen Tagesordner.
$korb = sys_get_temp_dir() . '/foyer-papierkorb-test';
@mkdir($korb . '/2020-01-01', 0o775, true);
@mkdir($korb . '/' . date('Y-m-d'), 0o775, true);
file_put_contents($korb . '/2020-01-01/alt.mkv', 'x');
file_put_contents($korb . '/' . date('Y-m-d') . '/neu.mkv', 'x');
touch($korb . '/2020-01-01', time() - 40 * 86400);

$config->saveSetting('recycle_bin_path', $korb);
$config->saveSetting('recycle_bin_days', '7');

starte(new HousekeepingTask($database, $config, $logger), $database, 'Housekeeping');

pruefe('Alte Debugzeilen entfernt',
    (int) $database->scalar("SELECT COUNT(*) FROM app_log WHERE message LIKE 'alte Debugzeile%'"), 0);
pruefe('Junge Debugzeile bleibt',
    (int) $database->scalar("SELECT COUNT(*) FROM app_log WHERE message = 'junge Debugzeile'"), 1);
pruefe('Alte Infozeilen entfernt',
    (int) $database->scalar("SELECT COUNT(*) FROM app_log WHERE message LIKE 'alte Infozeile%'"), 0);
pruefe('Frische Zeilen bleiben',
    (int) $database->scalar("SELECT COUNT(*) FROM app_log WHERE message LIKE 'frische Zeile%'"), 15);
pruefe('Uralter Verlauf entfernt',
    (int) $database->scalar("SELECT COUNT(*) FROM history WHERE source_title = 'Uralt.Release-GRP'"), 0);
pruefe('Frischer Verlauf bleibt',
    (int) $database->scalar("SELECT COUNT(*) FROM history WHERE source_title = 'Frisches.Release-GRP'"), 1);
pruefe('Abgelaufene Sitzung entfernt',
    (int) $database->scalar('SELECT COUNT(*) FROM app_session WHERE token = ?', [str_repeat('a', 64)]), 0);
pruefe('Gültige Sitzung bleibt',
    (int) $database->scalar('SELECT COUNT(*) FROM app_session WHERE token = ?', [str_repeat('b', 64)]), 1);
pruefe('Verwaiste Datei entfernt',
    (int) $database->scalar('SELECT COUNT(*) FROM media_file WHERE id = ?', [$verwaist]), 0);
pruefe('Alter Papierkorbordner geleert', is_dir($korb . '/2020-01-01'), false);
pruefe('Frischer Papierkorbordner bleibt', is_file($korb . '/' . date('Y-m-d') . '/neu.mkv'), true);

// Verknüpfte Dateien darf es nicht angerührt haben.
pruefe('Verknüpfte Dateien unangetastet',
    (int) $database->scalar('SELECT COUNT(*) FROM media_file f WHERE NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.file_id = f.id) AND f.added_at < DATE_SUB(NOW(), INTERVAL 1 DAY)'), 0);

// Zweiter Lauf auf aufgeräumtem Stand darf nicht scheitern.
starte(new HousekeepingTask($database, $config, $logger), $database, 'Housekeeping');
pruefe('Zweiter Lauf läuft durch',
    (int) $database->scalar("SELECT COUNT(*) FROM app_log WHERE message LIKE 'frische Zeile%'"), 15);

// --- 2  Zustandspruefung ---------------------------------------------------

echo "\n== 2  Zustandsprüfung\n";

starte(new CheckHealthTask($database, $config, $logger), $database, 'CheckHealth');

$befunde = $database->all('SELECT * FROM health_check');
pruefe('Es gibt einen Befund', count($befunde) > 0, true);

// Ein kaputter Wurzelordner muss auffallen.
$database->insert('root_folder', ['path' => '/gibt/es/nicht', 'media_type' => 'both']);
starte(new CheckHealthTask($database, $config, $logger), $database, 'CheckHealth');

pruefe('Unerreichbarer Wurzelordner wird gemeldet',
    (int) $database->scalar("SELECT COUNT(*) FROM health_check WHERE level = 'error' AND source LIKE 'root_folder%'"), 1);

$database->execute('DELETE FROM root_folder WHERE path = ?', ['/gibt/es/nicht']);

starte(new CheckHealthTask($database, $config, $logger), $database, 'CheckHealth');
pruefe('Behobener Befund verschwindet wieder',
    (int) $database->scalar("SELECT COUNT(*) FROM health_check WHERE source LIKE 'root_folder%'"), 0);
pruefe('Aktueller Schemastand wird nicht gemeldet',
    (int) $database->scalar("SELECT COUNT(*) FROM health_check WHERE source = 'schema'"), 0);

// --- 2b  Einstellungen: Zwischenspeicher ----------------------------------

echo "\n== 2b  Einstellungen\n";

// Wer speichert, bevor er liest, muss danach trotzdem alles lesen koennen.
// Ohne diese Reihenfolge entstand ein Zwischenspeicher mit einem einzigen
// Eintrag, und jede weitere Abfrage lieferte den Vorgabewert.
$frisch = new Config($database, __DIR__ . '/../config/config.php');
$frisch->saveSetting('recycle_bin_days', '7');

pruefe('Nach dem Speichern ist der TMDB-Schlüssel noch da',
    $frisch->setting('tmdb_api_key') !== null && $frisch->setting('tmdb_api_key') !== '', true);
pruefe('Nach dem Speichern stimmt der Schemastand',
    $frisch->settingInt('schema_version'), \App\Core\Version::SCHEMA);
pruefe('Der geschriebene Wert selbst stimmt auch',
    $frisch->setting('recycle_bin_days'), '7');

// --- 3  Sicherung ----------------------------------------------------------

echo "\n== 3  Sicherung\n";

$sicherungen = dirname(__DIR__) . '/var/backup';
array_map('unlink', glob($sicherungen . '/*.sql') ?: []);

starte(new BackupDatabaseTask($database, $config, $logger), $database, 'BackupDatabase');

$dateien = glob($sicherungen . '/*.sql') ?: [];
pruefe('Eine Sicherung liegt vor', count($dateien), 1);

$inhalt = file_get_contents($dateien[0] ?? '/dev/null');
pruefe('Sicherung enthält Tabellen', str_contains((string) $inhalt, 'CREATE TABLE'), true);
pruefe('Sicherung enthält Daten', str_contains((string) $inhalt, 'INSERT INTO'), true);
pruefe('Sicherung enthält die Benutzer', str_contains((string) $inhalt, 'app_user'), true);
pruefe('Sicherung ist nicht leer', filesize($dateien[0]) > 5000, true);

// Aufraeumen
$config->saveSetting('recycle_bin_path', '');
array_map('unlink', glob($korb . '/*/*') ?: []);
array_map('rmdir', glob($korb . '/*') ?: []);
@rmdir($korb);

// --- Registry und Uebersicht muessen deckungsgleich sein --------------------

echo "\n== Aufgabenverzeichnis\n";

// Jede Aufgabe braucht einen Eintrag in der Uebersicht, sonst faellt sie auf
// der Systemseite stillschweigend heraus. Genau so war «Medienangaben
// auffrischen» monatelang unsichtbar: die Seite las scheduled_task, und ohne
// Zeitplan stand die Aufgabe dort nicht.
$ohneEintrag = array_values(array_diff(
    array_keys(\App\Task\Registry::TASKS),
    array_keys(\App\Task\Registry::UEBERSICHT)
));
pruefe('Jede Aufgabe steht in der Übersicht', $ohneEintrag, []);

$erfunden = array_values(array_diff(
    array_keys(\App\Task\Registry::UEBERSICHT),
    array_keys(\App\Task\Registry::TASKS)
));
pruefe('Und die Übersicht erfindet keine', $erfunden, []);

$schiefeGruppe = [];
$ohneNamen     = [];

foreach (\App\Task\Registry::UEBERSICHT as $name => [$titel, $gruppe]) {
    if ($gruppe !== null && !isset(\App\Task\Registry::GRUPPEN[$gruppe])) {
        $schiefeGruppe[] = $name;
    }

    if (trim($titel) === '') {
        $ohneNamen[] = $name;
    }
}

pruefe('Alle Gruppen gibt es', $schiefeGruppe, []);
pruefe('Alle Aufgaben haben einen Klarnamen', $ohneNamen, []);

// Was Parameter braucht, gehoert nicht in die Uebersicht: ein Knopf dafuer
// fuehrte ins Leere.
$sichtbar = [];

foreach (\App\Task\Registry::uebersicht() as $gruppe) {
    $sichtbar = [...$sichtbar, ...$gruppe['aufgaben']];
}

pruefe('GrabRelease wird nicht angeboten', in_array('GrabRelease', $sichtbar, true), false);
pruefe('Alle übrigen schon', count($sichtbar), count(\App\Task\Registry::TASKS) - 1);
// --- Sicherungen wachsen nicht unbegrenzt -----------------------------------

echo "\n== Alte Sicherungen\n";

// Bis 0.46 raeumte var/backup niemand auf: weder das Aufraeumen noch der
// Updater loeschten dort je etwas. Jedes eingespielte Paket legt zwei Dateien
// ab, der Zeitplan eine weitere je Woche.
$ordner = dirname(__DIR__) . '/var/backup';
@mkdir($ordner, 0o777, true);

foreach (glob($ordner . '/pruef-*') ?: [] as $alt) {
    @unlink($alt);
}

// Acht Programmstaende und acht Sicherungen, jeweils zunehmend aelter.
for ($i = 1; $i <= 8; $i++) {
    foreach (['programm-0.' . $i . '.0.zip', 'schema-13.sql'] as $art) {
        $datei = sprintf('%s/pruef-%02d_%s', $ordner, $i, $art);
        file_put_contents($datei, 'x');
        touch($datei, time() - $i * 12 * 86400);
    }
}

$auftrag = $database->insert('command', ['name' => 'Housekeeping', 'status' => 'started']);
(new \App\Task\Handler\HousekeepingTask($database, $config,
    new \App\Core\Logger($database, 'test', false)))
    ->run([], new \App\Task\TaskProgress($database, $auftrag));

$staende = glob($ordner . '/pruef-*programm-*.zip') ?: [];
$dumps   = glob($ordner . '/pruef-*.sql') ?: [];

// Programmstaende zaehlen, nicht altern: der Rueckweg zur vorigen Fassung ist
// der einzige, den man je geht.
pruefe('Nur die fünf jüngsten Programmstände bleiben', count($staende), 5);

// Sicherungen altern: von den acht angelegten liegen zwei innerhalb der Frist
// von dreissig Tagen (zwoelf und vierundzwanzig Tage alt), die uebrigen
// darueber. Genau diese beiden muessen bleiben.
//
// Die Untergrenze von drei laesst sich hier nicht abzaehlen, weil sie ueber
// alle Sicherungen im Ordner geht — auch die echte, die der Aufbau angelegt
// hat. Sie ist im naechsten Test abgedeckt.
pruefe('Alte Sicherungen verschwinden', count($dumps), 2, implode(', ',
    array_map(static fn (string $d): string => basename($d), $dumps)));

// Der eigentliche Zweck der Untergrenze: nach einer laengeren Pause sind alle
// Sicherungen aelter als die Frist — dann darf trotzdem nicht der Ordner
// leerlaufen.
foreach (glob($ordner . '/pruef-*') ?: [] as $weg) {
    @unlink($weg);
}

for ($i = 1; $i <= 5; $i++) {
    $datei = sprintf('%s/pruef-alt-%02d_schema-13.sql', $ordner, $i);
    file_put_contents($datei, 'x');
    touch($datei, time() - (200 + $i) * 86400);
}

$auftrag = $database->insert('command', ['name' => 'Housekeeping', 'status' => 'started']);
(new \App\Task\Handler\HousekeepingTask($database, $config,
    new \App\Core\Logger($database, 'test', false)))
    ->run([], new \App\Task\TaskProgress($database, $auftrag));

pruefe('Auch wenn alle über der Frist liegen, bleibt etwas übrig',
    count(glob($ordner . '/pruef-alt-*') ?: []) > 0, true);

// Der jüngste Stand muss auf jeden Fall überleben.
pruefe('Der jüngste Programmstand ist noch da',
    in_array($ordner . '/pruef-01_programm-0.1.0.zip', $staende, true), true);

foreach (glob($ordner . '/pruef-*') ?: [] as $weg) {
    @unlink($weg);
}

// --- Abgelegte Abrufe ------------------------------------------------------
// Jede besuchte Darstellerseite legt ihre Filmografie ab, Vorschau und Reihe
// ebenso. Was ueber seine Frist hinaus liegt, liest niemand mehr.
echo "\n== Abgelegte Abrufe\n";

$ablage = dirname(__DIR__) . '/var/cache';
@mkdir($ablage, 0o777, true);
$abrufe = [
    'person-990001.json' => 20, 'film-990001.json' => 20, 'reihe-990001.json' => 20,
    'person-990002.json' => 2,  'caps-990001.json' => 20,
];

foreach ($abrufe as $name => $tage) {
    file_put_contents("$ablage/$name", '{}');
    touch("$ablage/$name", time() - $tage * 86400);
}

$auftrag = $database->insert('command', ['name' => 'Housekeeping', 'status' => 'started']);
(new \App\Task\Handler\HousekeepingTask($database, $config,
    new \App\Core\Logger($database, 'test', false)))
    ->run([], new \App\Task\TaskProgress($database, $auftrag));

pruefe('Alte Darsteller, Filme und Reihen verschwinden',
    [is_file("$ablage/person-990001.json"), is_file("$ablage/film-990001.json"), is_file("$ablage/reihe-990001.json")],
    [false, false, false]);
pruefe('Was noch gilt, bleibt', is_file("$ablage/person-990002.json"), true);
pruefe('Andere Ablagen fasst das nicht an', is_file("$ablage/caps-990001.json"), true);

foreach (array_keys($abrufe) as $name) {
    @unlink("$ablage/$name");
}


// --- Beim Client abgeben ---------------------------------------------------
// Der Eintrag war Foyers einzige Verbindung zum Ordner in «complete». Verschwand
// er (Entfernen, Aufraeumen nach zwei Tagen) oder scheiterte der Download, blieb
// beim Client alles liegen, und niemand kannte es mehr.
echo "\n== Beim Client abgeben\n";

final class MerkenderClientHttp implements \App\Core\HttpClientInterface
{
    /** @var list<string> */
    public array $gesehen = [];
    public bool $kaputt   = false;

    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        if ($this->kaputt) {
            throw new \RuntimeException('Verbindung fehlgeschlagen');
        }
        $this->gesehen[] = sprintf('SAB %s %s %s del_files=%s', $query['mode'] ?? '', $query['name'] ?? '',
            $query['value'] ?? '', $query['del_files'] ?? '');

        return new \App\Core\HttpResponse(200, '{"status":true}', 'application/json');
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): \App\Core\HttpResponse
    {
        return new \App\Core\HttpResponse(405, '', 'text/plain');
    }

    public function postJson(string $url, array $payload, array $headers = []): \App\Core\HttpResponse
    {
        if ($this->kaputt) {
            throw new \RuntimeException('Verbindung fehlgeschlagen');
        }
        $this->gesehen[] = 'RPC ' . ($payload['method'] ?? '') . ' ' . json_encode($payload['params'] ?? []);

        return new \App\Core\HttpResponse(200, '{"result":true}', 'application/json');
    }
}

class MerkendesAufraeumen extends HousekeepingTask
{
    public static ?MerkenderClientHttp $http = null;

    protected function httpClient(): \App\Core\HttpClientInterface
    {
        return self::$http ??= new MerkenderClientHttp();
    }
}

$database->execute('DELETE FROM queue_item');
$database->execute('DELETE FROM download_client');
$nzbget = $database->insert('download_client', [
    'name' => 'NZBGet', 'implementation' => 'nzbget', 'priority' => 1,
    'remove_completed' => 1, 'remove_failed' => 0,
    'settings' => json_encode(['host' => 'nzbget.test', 'port' => 6789, 'username' => 'u', 'password' => 'p']),
]);
$sab = $database->insert('download_client', [
    'name' => 'SABnzbd', 'implementation' => 'sabnzbd', 'priority' => 2,
    'remove_completed' => 0, 'remove_failed' => 1,
    'settings' => json_encode(['host' => 'sab.test', 'port' => 8080, 'api_key' => 'x']),
]);

$merker    = new MerkenderClientHttp();
$abmeldung = new \App\Download\Abmeldung($database, $merker, $logger);

pruefe('NZBGet bekommt den Auftrag samt Daten zurück',
    $abmeldung->loeschen(['download_client_id' => $nzbget, 'download_id' => '4711', 'title' => 'A']), true);
pruefe('Aus der Warteschlange und aus dem Verlauf',
    $merker->gesehen, ['RPC editqueue ["GroupFinalDelete",0,"",[4711]]', 'RPC editqueue ["HistoryFinalDelete",0,"",[4711]]']);

$merker->gesehen = [];
pruefe('Ohne den Schalter am Client geschieht nichts',
    $abmeldung->loeschen(['download_client_id' => $nzbget, 'download_id' => '4711'], 'remove_failed'), false);
pruefe('Auch keine Anfrage', $merker->gesehen, []);

pruefe('SABnzbd mit Schalter',
    $abmeldung->loeschen(['download_client_id' => $sab, 'download_id' => 'SAB_1'], 'remove_failed'), true);
pruefe('Löscht samt Dateien', in_array('SAB queue delete SAB_1 del_files=1', $merker->gesehen, true), true);

pruefe('Ohne Client kein Versuch', $abmeldung->loeschen(['download_client_id' => 999, 'download_id' => '1']), false);

$merker->kaputt = true;
pruefe('Ist der Client weg, gibt es keine Ausnahme, nur ein Nein',
    $abmeldung->loeschen(['download_client_id' => $nzbget, 'download_id' => '4711']), false);

// Das Aufraeumen nach zwei Tagen gibt vorher ab.
$eintragId = (int) $database->scalar('SELECT id FROM media_item ORDER BY id LIMIT 1');
$alt       = date('Y-m-d H:i:s', strtotime('-5 days'));
foreach ([
    ['NZBGet', $nzbget, '5001', 'warning', $alt],
    ['NZBGet', $nzbget, '5002', 'failed', $alt],
    ['SABnzbd', $sab, 'SAB_9', 'failed', $alt],
    ['SABnzbd', $sab, 'SAB_JUNG', 'failed', date('Y-m-d H:i:s')],
] as [$name, $client, $kennung, $status, $wann]) {
    $database->insert('queue_item', ['item_id' => $eintragId, 'download_client_id' => $client,
        'download_id' => $kennung, 'title' => "$name $kennung", 'status' => $status, 'added_at' => $wann,
        'quality_id' => 0]);
}

MerkendesAufraeumen::$http = new MerkenderClientHttp();
starte(new MerkendesAufraeumen($database, $config, $logger), $database, 'Housekeeping');
$gesehen = implode("\n", MerkendesAufraeumen::$http->gesehen);

pruefe('Fertig, aber nicht übernommen: NZBGet räumt ihn (fertige entfernen)',
    str_contains($gesehen, 'HistoryFinalDelete",0,"",[5001]'), true);
pruefe('Gescheitert bei NZBGet ohne Schalter: bleibt', str_contains($gesehen, '5002'), false);
pruefe('Gescheitert bei SABnzbd mit Schalter: wird gelöscht',
    str_contains($gesehen, 'SAB history delete SAB_9 del_files=1'), true);
pruefe('Ein junger Eintrag bleibt unberührt', str_contains($gesehen, 'SAB_JUNG'), false);
pruefe('Die alten Einträge sind danach weg',
    (int) $database->scalar("SELECT COUNT(*) FROM queue_item WHERE download_id IN ('5001', '5002', 'SAB_9')"), 0);
pruefe('Der junge steht noch', (int) $database->scalar("SELECT COUNT(*) FROM queue_item WHERE download_id = 'SAB_JUNG'"), 1);

$database->execute('DELETE FROM queue_item');
$database->execute('DELETE FROM download_client');

// --- 0.8.12: Protokoll, Zwischenspeicher, Gesundheit, Kleinigkeiten ----------
echo "\n== Protokoll mit kaputtem UTF-8\n";

// Ein Dateiname aus fremder Codierung liess das INSERT im strengen Modus
// scheitern; die Zeile verschwand stumm, auch auf der Stufe error.
$vorher = (int) $database->scalar('SELECT COALESCE(MAX(id), 0) FROM app_log');
(new Logger($database, 'test', false))->error("Datei Gr\xFC\xDFe.mkv fehlt", ['pfad' => "D:\\Gr\xFC\xDFe"]);
$zeile = $database->one('SELECT message, context FROM app_log WHERE id > ? ORDER BY id DESC LIMIT 1', [$vorher]);
pruefe('Die Zeile kommt trotzdem an', $zeile !== null, true);
pruefe('Mit ersetzten Zeichen statt verloren', str_starts_with((string) ($zeile['message'] ?? ''), 'Datei Gr'), true);
pruefe('Auch der Zusatz ist gültiges JSON', is_array(json_decode((string) ($zeile['context'] ?? ''), true)), true);
$database->execute('DELETE FROM app_log WHERE id > ?', [$vorher]);

echo "\n== Der Schemanachzug lässt die Bilder stehen\n";

$wurzel = sys_get_temp_dir() . '/foyer-cachetest';
@mkdir($wurzel . '/var/cache/bilder/ab', 0o775, true);
@mkdir($wurzel . '/var/cache/twig/cd', 0o775, true);
file_put_contents($wurzel . '/var/cache/bilder/ab/bild.jpg', 'x');
file_put_contents($wurzel . '/var/cache/twig/cd/vorlage.php', 'x');
file_put_contents($wurzel . '/var/cache/film-1.json', '{}');
\App\Setup\Updater::cacheLeeren($wurzel);
pruefe('Übersetzte Vorlagen sind weg', is_file($wurzel . '/var/cache/twig/cd/vorlage.php'), false);
pruefe('Abgelegte Abrufe auch', is_file($wurzel . '/var/cache/film-1.json'), false);
pruefe('Die Bilder bleiben', is_file($wurzel . '/var/cache/bilder/ab/bild.jpg'), true);
exec('rm -rf ' . escapeshellarg($wurzel));

echo "\n== Gesundheit: Hinweise und Zugriffe im richtigen Zeitfenster\n";

$profil  = (int) $database->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');
$probe   = $database->insert('media_item', ['media_type' => 'movie', 'title' => 'Gesundprobe',
    'sort_title' => 'gesundprobe', 'clean_title' => 'gesundprobe', 'quality_profile_id' => $profil, 'monitored' => 1]);
$database->insert('media_unit', ['item_id' => $probe, 'monitored' => 1]);
$klient  = $database->insert('download_client', ['name' => 'Gesundprobe', 'implementation' => 'nzbget',
    'enabled' => 0, 'priority' => 9, 'settings' => '{}']);
$befunde = static function () use ($database, $config, $logger): array {
    $id = $database->insert('command', ['name' => 'CheckHealth', 'status' => 'started']);
    (new CheckHealthTask($database, $config, $logger))->run([], new TaskProgress($database, $id));

    return array_column($database->all('SELECT source, message FROM health_check'), 'message', 'source');
};

// Festgefahren ist ein Download, der laedt und nicht vorankommt. Bis 0.8.12
// zaehlte hier ein Hinweis nach einem Tag, ohne Ursache; wartende Importe
// stehen jetzt sofort da, mit Ursache und Ort (hindernis_test.php).
$database->insert('queue_item', ['item_id' => $probe, 'download_client_id' => $klient, 'download_id' => 'g1',
    'title' => 'Gesund.Probe.Frisch', 'status' => 'downloading', 'quality_id' => 0,
    'fortschritt_am' => date('Y-m-d H:i:s')]);
pruefe('Ein Download mit frischem Fortschritt gilt nicht als festgefahren', isset($befunde()['queue']), false);
$database->execute("UPDATE queue_item SET fortschritt_am = NOW() - INTERVAL 3 HOUR WHERE download_id = 'g1'");
$meldung = $befunde()['queue'] ?? '';
pruefe('Einer ohne Fortschritt seit drei Stunden schon', $meldung !== '', true);
pruefe('Ohne die Behauptung «seit über einer Woche»', str_contains($meldung, 'Woche'), false);
$database->execute("UPDATE queue_item SET status = 'warning', hindernis = 'quelle', hindernis_pfad = '/mnt/weg'
    WHERE download_id = 'g1'");
pruefe('Ein wartender Import steht sofort da, mit Ort', str_contains($befunde()['import_quelle'] ?? '', '/mnt/weg'), true);
$database->execute("DELETE FROM queue_item WHERE download_id = 'g1'");

// Ein Zugriff von vorgestern, dessen gescheiterter Auftrag die Wartung schon
// weggeräumt hat, ist kein «geholt, aber in keiner Warteschlange».
$database->insert('history', ['item_id' => $probe, 'event_type' => 'grabbed', 'source_title' => 'Gesund.Probe.Alt',
    'occurred_at' => date('Y-m-d H:i:s', time() - 50 * 3600)]);
pruefe('Ein Zugriff von vorgestern bleibt still', isset($befunde()['zugriff_ohne_auftrag']), false);
$database->insert('history', ['item_id' => $probe, 'event_type' => 'grabbed', 'source_title' => 'Gesund.Probe.Neu',
    'occurred_at' => date('Y-m-d H:i:s', time() - 3600)]);
pruefe('Einer von vor einer Stunde wird gemeldet', isset($befunde()['zugriff_ohne_auftrag']), true);
$database->execute('DELETE FROM history WHERE item_id = ?', [$probe]);
$database->execute('DELETE FROM media_item WHERE id = ?', [$probe]);
$database->execute('DELETE FROM download_client WHERE id = ?', [$klient]);

echo "\n== Kleinigkeiten\n";

// Die Sicherheitsseite meldete unter IIS «über HTTPS verbunden», obwohl HTTPS
// auf «off» stand.
$sicherheit = new ReflectionMethod(\App\Web\Controller\SettingsController::class, 'sicherheitFoyer');
$ohneAufbau = (new ReflectionClass(\App\Web\Controller\SettingsController::class))->newInstanceWithoutConstructor();
$_SERVER['HTTPS'] = 'off';
$_SERVER['SERVER_PORT'] = 80;
pruefe('HTTPS=off gilt als unverschlüsselt', $sicherheit->invoke($ohneAufbau)[0]['stufe'] ?? null, 'warn');
$_SERVER['HTTPS'] = 'on';
pruefe('HTTPS=on als verschlüsselt', $sicherheit->invoke($ohneAufbau)[0]['stufe'] ?? null, 'ok');
unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT']);

// Ein Client ohne Host und Port: eine Adresse, die sauber scheitert, statt
// einer Warnung bei jedem Abgleich.
$warnungen = [];
set_error_handler(static function (int $nr, string $text) use (&$warnungen): bool {
    $warnungen[] = $text;

    return true;
});
$adresse = (new ReflectionMethod(\App\Download\NzbgetClient::class, 'url'))
    ->invoke(new \App\Download\NzbgetClient(new \App\Core\HttpClient(1), []));
restore_error_handler();
pruefe('NZBGet ohne Angaben: eine Vorgabe', $adresse, 'http://localhost:6789/jsonrpc');
pruefe('Ohne Warnung', $warnungen, []);

// ffprobe: der Pfad aus den Einstellungen, sonst der aus config.php, den der
// Installer einträgt. Bisher las nur «Medienangaben auffrischen» den zweiten,
// und auch das nur, solange die Einstellung nie gespeichert worden war.
$vorherFfprobe = $config->setting('ffprobe_path');
$config->saveSetting('ffprobe_path', '');
$ausDatei = (string) $config->get('paths.ffprobe', '');
pruefe('Leere Einstellung: der Pfad aus config.php',
    \App\Media\Ffprobe::nachEinstellung('/tmp', $config)->kandidaten()[0] ?? null, $ausDatei !== '' ? $ausDatei : null);
$config->saveSetting('ffprobe_path', '/opt/probe/ffprobe');
pruefe('Eingetragen: der Pfad aus den Einstellungen',
    \App\Media\Ffprobe::nachEinstellung('/tmp', $config)->kandidaten()[0] ?? null, '/opt/probe/ffprobe');
$vorherFfprobe === null ? $config->loeschen('ffprobe_path') : $config->saveSetting('ffprobe_path', $vorherFfprobe);
$importQuelle = (string) file_get_contents(__DIR__ . '/../src/Task/Handler/ProcessImportsTask.php')
    . (string) file_get_contents(__DIR__ . '/../src/Task/Handler/ScanLibraryTask.php');
pruefe('Import und Scan suchen an denselben Orten', substr_count($importQuelle, 'Ffprobe::nachEinstellung('), 2);

// Eine Fehlermeldung mit Umlauten wird nach Zeichen gekürzt; nach Bytes
// zerschnitten scheiterte das UPDATE, und der Auftrag blieb auf «started».
$auftrag = $database->insert('command', ['name' => 'Kuerzprobe', 'status' => 'started']);
(new \App\Task\CommandQueue($database))->fail($auftrag, new RuntimeException(str_repeat('ä', 600)));
pruefe('Ein langer Fehler mit Umlauten wird festgehalten',
    $database->one('SELECT status, CHAR_LENGTH(message) AS laenge FROM command WHERE id = ?', [$auftrag]),
    ['status' => 'failed', 'laenge' => 500]);
$database->execute('DELETE FROM command WHERE id = ?', [$auftrag]);
$auftrag = $database->insert('command', ['name' => 'Kuerzprobe', 'status' => 'started']);
(new \App\Task\CommandQueue($database))->fail($auftrag, new RuntimeException("Datei Gr\xFC\xDFe.mkv fehlt"));
pruefe('Auch einer mit fremd codiertem Dateinamen',
    (string) $database->scalar('SELECT status FROM command WHERE id = ?', [$auftrag]), 'failed');
$database->execute('DELETE FROM command WHERE id = ?', [$auftrag]);

printf("\n%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);
exit($gescheitert > 0 ? 1 : 0);
