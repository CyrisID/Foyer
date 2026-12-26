<?php

declare(strict_types=1);

/**
 * Eintraege aus «In Bearbeitung» und der Bibliothek entfernen.
 *
 * Der Anlass: Titel, die es beim Indexer schlicht nicht gibt, standen fuer
 * immer in «In Bearbeitung» und liessen sich nicht loswerden.
 *
 * Aufruf: php tests/loeschen_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Database;

$bestanden = 0;
$gescheitert = 0;

function pruefe(string $was, mixed $ist, mixed $soll): void
{
    global $bestanden, $gescheitert;

    if ($ist === $soll) {
        printf("  %-58s ok\n", $was);
        $bestanden++;

        return;
    }

    printf("  %-58s FEHLGESCHLAGEN (erwartet %s, war %s)\n", $was,
        var_export($soll, true), var_export($ist, true));
    $gescheitert++;
}

$wurzel   = dirname(__DIR__);
$settings = require $wurzel . '/config/config.php';
date_default_timezone_set('Europe/Berlin');
$db = new Database($settings['db']);

$profil = (int) $db->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');

// --- 1  Ein Film, der nie ankam ---------------------------------------------

echo "\n== 1  Ein Film, den es nicht gibt\n";

$filmId = $db->insert('media_item', [
    'media_type' => 'movie', 'title' => 'Gibtsnicht', 'sort_title' => 'gibtsnicht',
    'clean_title' => 'gibtsnicht', 'year' => 2031, 'quality_profile_id' => $profil,
    'monitored' => 1,
]);
$filmUnit = $db->insert('media_unit', ['item_id' => $filmId, 'monitored' => 1, 'air_date' => '2031-01-01']);
$db->insert('media_alias', ['item_id' => $filmId, 'title' => 'Gibts nicht', 'clean_title' => 'gibtsnicht']);
$db->insert('history', ['item_id' => $filmId, 'event_type' => 'grabbed', 'source_title' => 'Egal']);
$client = (int) ($db->scalar('SELECT id FROM download_client ORDER BY id LIMIT 1')
    ?? $db->insert('download_client', [
        'name' => 'Loeschtest', 'implementation' => 'sabnzbd', 'priority' => 9,
        'settings' => json_encode(['host' => 'x', 'port' => 1, 'api_key' => 'x']),
    ]));

$db->insert('queue_item', [
    'item_id' => $filmId, 'download_client_id' => $client,
    'title' => 'Gibtsnicht.2031-GRP', 'status' => 'downloading',
    'download_id' => 'x1', 'quality_id' => 15, 'quality_revision' => 1,
]);

$fehlt = static fn (int $unit): bool => (int) $GLOBALS['db']->scalar(
    'SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id
      WHERE u.id = ? AND u.monitored = 1 AND i.monitored = 1
        AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)', [$unit]
) > 0;
$GLOBALS['db'] = $db;

pruefe('Der Film steht in «In Bearbeitung»', $fehlt($filmUnit), true);

// Was der Controller tut.
$db->execute("DELETE FROM queue_item WHERE item_id = ? AND status NOT IN ('imported')", [$filmId]);
$db->execute('DELETE FROM history WHERE item_id = ?', [$filmId]);
$db->execute('DELETE FROM media_item WHERE id = ?', [$filmId]);

pruefe('Nach dem Löschen ist der Eintrag weg',
    $db->scalar('SELECT id FROM media_item WHERE id = ?', [$filmId]), null);
pruefe('Und damit auch aus «In Bearbeitung»', $fehlt($filmUnit), false);
pruefe('Die Folge ist mitgegangen',
    $db->scalar('SELECT id FROM media_unit WHERE id = ?', [$filmUnit]), null);
pruefe('Der Alias auch',
    (int) $db->scalar('SELECT COUNT(*) FROM media_alias WHERE item_id = ?', [$filmId]), 0);
// Ohne dieses Aufräumen stünde ein Auftrag ohne Ziel in der Warteschlange und
// scheiterte später beim Import mit einer Meldung, die niemand zuordnen kann.
pruefe('Kein Auftrag ohne Ziel bleibt zurück',
    (int) $db->scalar("SELECT COUNT(*) FROM queue_item WHERE title = 'Gibtsnicht.2031-GRP'"), 0);
pruefe('Und kein Verlaufseintrag',
    (int) $db->scalar('SELECT COUNT(*) FROM history WHERE item_id = ?', [$filmId]), 0);

// --- 2  Eine einzelne Folge aufgeben ----------------------------------------

echo "\n== 2  Eine Folge aufgeben, die Serie behalten\n";

$serieId = $db->insert('media_item', [
    'media_type' => 'series', 'title' => 'Testserie', 'sort_title' => 'testserie',
    'clean_title' => 'testserie', 'quality_profile_id' => $profil, 'monitored' => 1,
]);
$staffel = $db->insert('media_group', ['item_id' => $serieId, 'number' => 1, 'monitored' => 1]);
$e1 = $db->insert('media_unit', ['item_id' => $serieId, 'group_id' => $staffel, 'number' => 1,
    'monitored' => 1, 'air_date' => '2020-01-01']);
$e2 = $db->insert('media_unit', ['item_id' => $serieId, 'group_id' => $staffel, 'number' => 2,
    'monitored' => 1, 'air_date' => '2020-01-08']);

pruefe('Beide Folgen fehlen', $fehlt($e1) && $fehlt($e2), true);

$db->execute('UPDATE media_unit SET monitored = 0 WHERE id = ?', [$e1]);

pruefe('Die aufgegebene Folge ist weg', $fehlt($e1), false);
pruefe('Die andere steht noch da', $fehlt($e2), true);
pruefe('Die Serie ist unangetastet',
    $db->scalar('SELECT id FROM media_item WHERE id = ?', [$serieId]) !== null, true);

// --- 3  Eine Serie mit Dateien löschen --------------------------------------

echo "\n== 3  Eine Serie mit vorhandenen Dateien\n";

$ordner = sys_get_temp_dir() . '/loeschtest/Testserie';
@mkdir($ordner . '/Season 01', 0o775, true);
file_put_contents($ordner . '/Season 01/Testserie.S01E02.mkv', 'inhalt');

$db->execute('UPDATE media_item SET path = ? WHERE id = ?', [$ordner, $serieId]);
$dateiId = $db->insert('media_file', [
    'item_id' => $serieId, 'relative_path' => 'Season 01/Testserie.S01E02.mkv',
    'size' => 6, 'quality_id' => 15, 'quality_revision' => 1,
]);
$db->insert('unit_file', ['unit_id' => $e2, 'file_id' => $dateiId]);

pruefe('Die Datei liegt da', is_file($ordner . '/Season 01/Testserie.S01E02.mkv'), true);

// Ohne «mit Dateien» bleibt sie liegen — und der nächste Scan liest sie wieder
// ein. Genau davor muss die Oberfläche warnen.
$dateien = $db->all('SELECT relative_path FROM media_file WHERE item_id = ?', [$serieId]);
pruefe('Foyer weiss von der Datei', count($dateien), 1);

foreach ($dateien as $d) {
    @unlink($ordner . '/' . $d['relative_path']);
}

$lauf = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($ordner, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);

foreach ($lauf as $eintrag) {
    if ($eintrag->isDir()) {
        @rmdir($eintrag->getPathname());
    }
}

@rmdir($ordner);
$db->execute('DELETE FROM media_item WHERE id = ?', [$serieId]);

pruefe('Die Datei ist von der Platte weg', is_file($ordner . '/Season 01/Testserie.S01E02.mkv'), false);
pruefe('Der leere Ordner auch', is_dir($ordner), false);
pruefe('Der Eintrag ist weg',
    $db->scalar('SELECT id FROM media_item WHERE id = ?', [$serieId]), null);
pruefe('Die Dateizeile ist mitgegangen',
    $db->scalar('SELECT id FROM media_file WHERE id = ?', [$dateiId]), null);
pruefe('Und die Verknüpfung',
    (int) $db->scalar('SELECT COUNT(*) FROM unit_file WHERE file_id = ?', [$dateiId]), 0);
pruefe('Keine Folge blieb übrig',
    (int) $db->scalar('SELECT COUNT(*) FROM media_unit WHERE item_id = ?', [$serieId]), 0);
pruefe('Keine Staffel blieb übrig',
    (int) $db->scalar('SELECT COUNT(*) FROM media_group WHERE item_id = ?', [$serieId]), 0);

exec('rm -rf ' . escapeshellarg(sys_get_temp_dir() . '/loeschtest'));

echo "\n";
printf("%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);

exit($gescheitert === 0 ? 0 : 1);
