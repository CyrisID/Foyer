<?php

declare(strict_types=1);

/**
 * Eine sprachlich untaugliche Datei darf ihren Ersatz nicht blockieren.
 *
 * Ein Film liegt als WEBDL-2160p mit franzoesischer und englischer Tonspur da.
 * Das Profil verlangt Deutsch, also ist die Datei nicht anzusehen — sie zaehlte
 * aber als Versorgung. Eine deutsche Fassung derselben Qualitaet war damit kein
 * Aufstieg, und der Import brach mit «vorhandene Fassung ist nicht schlechter»
 * ab. Eine schlechtere deutsche Fassung erst recht.
 *
 * Die Sackgasse loeste sich nicht von selbst: die Sprachpruefung laeuft nur
 * auf Knopfdruck, und bis jemand sie anstiess, prallte jedes deutsche Release
 * an der vorhandenen Datei ab.
 *
 * Drei Faelle, und die beiden letzten sind die wichtigeren: eine Regel, die
 * nur den Erfolgsfall trifft, raeumt frueher oder later etwas weg, das jemand
 * behalten wollte.
 *
 * Voraussetzung: eingerichtete Instanz, ffmpeg und ffprobe erreichbar.
 *
 * Aufruf: php tests/sprachtausch_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Task\Handler\ProcessImportsTask;
use App\Task\TaskProgress;

$bestanden   = 0;
$gescheitert = 0;

function pruefe(string $was, mixed $ist, mixed $soll, string $hinweis = ''): void
{
    global $bestanden, $gescheitert;

    if ($ist === $soll) {
        printf("  %-58s ok%s\n", $was, $hinweis === '' ? '' : '  (' . $hinweis . ')');
        $bestanden++;

        return;
    }

    printf("  %-58s FEHLGESCHLAGEN (erwartet %s, war %s)\n", $was,
        var_export($soll, true), var_export($ist, true));
    $gescheitert++;
}

$wurzelVerzeichnis = dirname(__DIR__);
$settings = require $wurzelVerzeichnis . '/config/config.php';
date_default_timezone_set('Europe/Berlin');

$db  = new Database($settings['db']);
$cfg = new Config($db, $wurzelVerzeichnis . '/config/config.php');
$log = new Logger($db, 'sprachtausch', false);

$ffmpeg = trim((string) shell_exec('command -v ffmpeg 2>/dev/null'));

if ($ffmpeg === '') {
    echo "  ffmpeg nicht gefunden — dieser Test braucht echte Videodateien.\n";
    exit(1);
}

/** Legt eine Videodatei mit den gewuenschten Tonspursprachen an. */
function video(string $pfad, int $hoehe, array $sprachen): void
{
    @mkdir(dirname($pfad), 0o775, true);

    $breite = (int) round($hoehe * 16 / 9);
    $breite -= $breite % 2;

    $eingaben = ['-f lavfi -i "testsrc=size=' . $breite . 'x' . $hoehe . ':rate=2:duration=1"'];
    $karten   = ['-map 0:v'];
    $meta     = [];

    foreach (array_values($sprachen) as $n => $sprache) {
        $eingaben[] = '-f lavfi -i "sine=frequency=440:duration=1"';
        $karten[]   = '-map ' . ($n + 1) . ':a';
        $meta[]     = '-metadata:s:a:' . $n . ' language=' . $sprache;
    }

    exec(sprintf(
        'ffmpeg -y -loglevel error %s %s %s -c:v libx264 -preset ultrafast -crf 40 '
        . '-pix_fmt yuv420p -c:a aac -shortest %s',
        implode(' ', $eingaben), implode(' ', $karten), implode(' ', $meta),
        escapeshellarg($pfad)
    ));
}

$profil = (int) $db->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');
$db->execute("UPDATE quality_profile SET language_required = 1, languages = 'de' WHERE id = ?", [$profil]);

$wurzelId   = (int) $db->scalar("SELECT id FROM root_folder WHERE media_type IN ('movie','both') LIMIT 1");
$wurzelPfad = (string) $db->scalar('SELECT path FROM root_folder WHERE id = ?', [$wurzelId]);
$clientId   = $db->insert('download_client', ['name' => 'Testclient',
    'implementation' => 'nzbget', 'enabled' => 1, 'settings' => '{}']);

/**
 * Baut einen Eintrag mit vorhandener Datei und einem fertigen Download und
 * laesst den Import darueber laufen.
 *
 * @return array{importiert:int, dateien:list<array<string,mixed>>}
 */
$durchlauf = function (
    string $marke,
    array $alteSprachen,
    int $alteHoehe,
    int $alteQualitaet,
    array $neueSprachen,
    int $neueHoehe,
    int $neueQualitaet,
) use ($db, $cfg, $log, $profil, $wurzelId, $wurzelPfad, $clientId): array {
    $ordner = $wurzelPfad . '/' . $marke . ' (2026)';
    $itemId = $db->insert('media_item', ['media_type' => 'movie', 'title' => $marke . ' (2026)',
        'sort_title' => strtolower($marke), 'clean_title' => strtolower($marke), 'year' => 2026,
        'root_folder_id' => $wurzelId, 'quality_profile_id' => $profil, 'monitored' => 1,
        'path' => $ordner]);
    $unitId = $db->insert('media_unit', ['item_id' => $itemId, 'monitored' => 1]);

    $alt = $ordner . '/' . $marke . ' (2026) [vorhanden].mkv';
    video($alt, $alteHoehe, $alteSprachen);

    $dateiId = $db->insert('media_file', ['item_id' => $itemId,
        'relative_path' => basename($alt), 'size' => 9_000_000_000,
        'quality_id' => $alteQualitaet, 'quality_revision' => 1, 'media_source' => 'ffprobe',
        'languages' => implode(',', $alteSprachen), 'scene_name' => $marke . ' (2026) [vorhanden]',
        // Wie ScanLibrary und der Import es schreiben: was ffprobe gemessen
        // hat. Ohne diese Angabe kann keine Pruefung auf die Aufloesung
        // zurueckgreifen.
        'media_info' => json_encode(['breite' => (int) round($alteHoehe * 16 / 9),
            'hoehe' => $alteHoehe, 'codec' => 'hevc', 'laufzeit' => 5880])]);
    $db->insert('unit_file', ['unit_id' => $unitId, 'file_id' => $dateiId]);

    $ablage = sys_get_temp_dir() . '/sprachtausch/' . $marke;
    exec('rm -rf ' . escapeshellarg($ablage));
    video($ablage . '/' . strtolower($marke) . '.neu.mkv', $neueHoehe, $neueSprachen);

    $qid = $db->insert('queue_item', ['item_id' => $itemId, 'download_client_id' => $clientId,
        'download_id' => 'q-' . $marke, 'title' => $marke . '.2026.Release-GRP',
        'quality_id' => $neueQualitaet, 'quality_revision' => 1,
        'size' => 4_000_000_000, 'size_left' => 0, 'status' => 'completed',
        'output_path' => $ablage]);
    $db->execute('INSERT IGNORE INTO queue_unit (queue_id, unit_id) VALUES (?, ?)', [$qid, $unitId]);

    $cid = $db->insert('command', ['name' => 'ProcessImports', 'status' => 'started']);
    (new ProcessImportsTask($db, $cfg, $log))->run([], new TaskProgress($db, $cid));

    return [
        'meldung' => (string) $db->scalar('SELECT message FROM command WHERE id = ?', [$cid]),
        'dateien' => $db->all('SELECT relative_path, quality_id, languages FROM media_file
                                WHERE item_id = ? ORDER BY id', [$itemId]),
        'alt_da'  => is_file($alt),
    ];
};

// Qualitaetskennungen: 14 = WEBDL-1080p, 19 = WEBDL-2160p.
echo "\n== Deutsch ersetzt Fremdsprachiges, auch wenn es schlechter ist\n";

$fall = $durchlauf('Tauschfall', ['fra', 'eng'], 2160, 19, ['deu'], 1080, 14);

pruefe('Die deutsche Fassung wird übernommen', count($fall['dateien']), 1);
pruefe('Und sie ist es, die im Regal steht',
    (string) ($fall['dateien'][0]['languages'] ?? ''), 'de');
pruefe('Die fremdsprachige ist von der Platte verschwunden', $fall['alt_da'], false);
pruefe('Obwohl sie die höhere Qualität hatte',
    (int) ($fall['dateien'][0]['quality_id'] ?? 0), 14, '1080p ersetzt 2160p');

echo "\n== Aber nur dann\n";

// Ist die vorhandene Fassung in Ordnung, gilt weiter die Qualitaetsregel.
$behalten = $durchlauf('Behaltfall', ['deu', 'eng'], 2160, 19, ['deu'], 1080, 14);

pruefe('Eine brauchbare Fassung wird nicht verdrängt',
    count($behalten['dateien']), 1);
pruefe('Es bleibt die bessere', (int) ($behalten['dateien'][0]['quality_id'] ?? 0), 19);
pruefe('Und sie liegt noch da', $behalten['alt_da'], true);

// Und eine zweite unbrauchbare ersetzt die erste nicht: sonst waere die
// Bibliothek am Ende leer, und gewonnen waere nichts.
$nutzlos = $durchlauf('Nutzlosfall', ['fra', 'eng'], 2160, 19, ['fra'], 1080, 14);

pruefe('Fremdsprachiges ersetzt Fremdsprachiges nicht',
    count($nutzlos['dateien']), 1);
pruefe('Die vorhandene bleibt unangetastet', $nutzlos['alt_da'], true);
pruefe('Und der Auftrag meldet, dass nichts zugeordnet wurde',
    str_contains($nutzlos['meldung'], '1 ohne Zuordnung'), true);

echo "\n== Eine Aufwertung darf nichts vernichten\n";

// Eine vorhandene deutsche Fassung wurde für eine bessere fremdsprachige
// gelöscht, und die fiel danach durch die Sprachprobe. Übrig blieb nichts.
//
// Die Ursache war die Reihenfolge: verschieben, Altdatei wegräumen, ffprobe,
// Sprache prüfen. Zwischen Schritt zwei und vier lag das ganze Risiko.
$rettung = $durchlauf('Rettungsfall', ['deu'], 1080, 15, ['fra', 'eng'], 2160, 19);

pruefe('Die fremdsprachige Aufwertung wird nicht übernommen',
    count($rettung['dateien']), 1);
pruefe('Die vorhandene deutsche Fassung ist noch da', $rettung['alt_da'], true);
// Der Testaufbau schreibt die Sprachen so, wie sie hineingegeben wurden —
// «deu», nicht «de». Entscheidend ist, dass die Zeile unangetastet blieb.
pruefe('Und steht unverändert in der Datenbank',
    (string) ($rettung['dateien'][0]['languages'] ?? ''), 'deu');
pruefe('Ihre Qualität wurde nicht angetastet',
    (int) ($rettung['dateien'][0]['quality_id'] ?? 0), 15);

// Gegenprobe: eine brauchbare Aufwertung muss weiterhin durchkommen, sonst
// ist die Reparatur teurer als der Fehler.
$echte = $durchlauf('Aufwertungsfall', ['deu'], 1080, 15, ['deu'], 2160, 19);

pruefe('Eine deutsche Aufwertung ersetzt weiterhin',
    (int) ($echte['dateien'][0]['quality_id'] ?? 0), 19);
pruefe('Und die alte Datei ist dann weg', $echte['alt_da'], false);

echo "\n== Ohne Qualitätsangabe im Namen zählt, was ffprobe gemessen hat\n";

// Die Qualitaetsstufe kommt aus dem Namen. Nach einem Import heisst die Datei
// «Titel 2025.mkv» und traegt keinen — `quality_id` bleibt auf null, und
// null ist schlechter als alles. Jedes Release galt damit als Aufwertung,
// auch ein 1080p-WEB gegen ein gemessenes 4K-Remux.
$ohneAngabe = $durchlauf('Ohneangabe', ['deu'], 2160, 0, ['deu'], 1080, 14);

pruefe('Ein 1080p-Release ersetzt keine gemessene 2160p-Datei',
    count($ohneAngabe['dateien']), 1);
pruefe('Die vorhandene Datei liegt noch da', $ohneAngabe['alt_da'], true);
pruefe('Und sie hat weiterhin keine Qualitätsangabe',
    (int) ($ohneAngabe['dateien'][0]['quality_id'] ?? -1), 0);

// Gegenprobe: bei gleicher Aufloesung greift wieder die normale Regel.
$gleich = $durchlauf('Gleichauf', ['deu'], 1080, 0, ['deu'], 1080, 14);

pruefe('Bei gleicher Auflösung entscheidet weiter die Qualitätsstufe',
    (int) ($gleich['dateien'][0]['quality_id'] ?? 0), 14, 'übernommen');

// --- «Sprachen prüfen» findet die Datei dort, wo sie liegt -----------------
//
// Bis 0.8.10 setzte die Aufgabe den Pfad aus dem Wurzelordner und dem
// relativen Pfad zusammen — der steht aber relativ zum Ordner des Eintrags.
// Die Datei war dort nie, discard() meldete «schon weg», die Zeilen
// verschwanden, die Datei blieb im Regal, das Release kam auf die Sperrliste,
// und der naechste Scan las sie wieder ein.
echo "\n== Sprachen prüfen räumt die richtige Datei weg\n";

$pruefOrdner = sys_get_temp_dir() . '/sprachtausch/regal/Probefilm (2020)';
$pruefDatei  = 'Probefilm.2020.1080p.BluRay.x264-GRP.mkv';
video($pruefOrdner . '/' . $pruefDatei, 360, ['eng']);

$cfg->saveSetting('recycle_bin_path', sys_get_temp_dir() . '/sprachtausch/papierkorb');
$db->execute("UPDATE quality_profile SET languages = 'de', language_required = 1 WHERE id = 1");

$anlegen = static function (string $titel, string $ordner, string $datei) use ($db): int {
    $eintrag = $db->insert('media_item', [
        'media_type' => 'movie', 'title' => $titel, 'sort_title' => strtolower($titel),
        'clean_title' => strtolower($titel), 'year' => 2020, 'path' => $ordner,
        'quality_profile_id' => 1, 'monitored' => 1,
    ]);
    $einheit = $db->insert('media_unit', ['item_id' => $eintrag, 'monitored' => 1]);
    $dateiId = $db->insert('media_file', [
        'item_id' => $eintrag, 'relative_path' => $datei, 'size' => 1000, 'quality_id' => 7,
        'media_source' => 'ffprobe', 'languages' => 'eng', 'scene_name' => 'Probefilm.2020.1080p.BluRay.x264-GRP',
    ]);
    $db->insert('unit_file', ['unit_id' => $einheit, 'file_id' => $dateiId]);

    return $eintrag;
};

$probe  = $anlegen('Probefilm', $pruefOrdner, $pruefDatei);
$geist  = $anlegen('Geisterfilm', sys_get_temp_dir() . '/sprachtausch/regal/Gibt es nicht (2020)', 'Geist.2020.1080p.mkv');
$db->execute('DELETE FROM command');

$auftrag = $db->insert('command', ['name' => 'CheckLanguages', 'status' => 'started']);
(new \App\Task\Handler\CheckLanguagesTask($db, $cfg, $log))->run([], new TaskProgress($db, $auftrag));

pruefe('Die beanstandete Datei ist aus dem Regal', is_file($pruefOrdner . '/' . $pruefDatei), false);
pruefe('Und liegt im Papierkorb', count(glob(sys_get_temp_dir() . '/sprachtausch/papierkorb/*/' . $pruefDatei) ?: []), 1);
pruefe('Ihre Zeile ist fort',
    (int) $db->scalar('SELECT COUNT(*) FROM media_file WHERE item_id = ?', [$probe]), 0);
pruefe('Das Release steht auf der Sperrliste',
    (int) $db->scalar('SELECT COUNT(*) FROM blocklist WHERE item_id = ?', [$probe]), 1);
pruefe('Und es wird neu gesucht',
    (int) $db->scalar("SELECT COUNT(*) FROM command WHERE name = 'SearchWanted' AND JSON_EXTRACT(body, '$.item_id') = ?", [$probe]), 1);

// Liegt die Datei nicht da, ist das Sache des Scans: nichts sperren, nichts
// austragen, nicht suchen.
pruefe('Eine Datei, die nicht da ist, bleibt eingetragen',
    (int) $db->scalar('SELECT COUNT(*) FROM media_file WHERE item_id = ?', [$geist]), 1);
pruefe('Und ihr Release wird nicht gesperrt',
    (int) $db->scalar('SELECT COUNT(*) FROM blocklist WHERE item_id = ?', [$geist]), 0);
pruefe('Die Meldung nennt beides',
    str_contains((string) $db->scalar('SELECT message FROM command WHERE id = ?', [$auftrag]), '1 beanstandete nicht auf der Platte gefunden'), true);

exec('rm -rf ' . escapeshellarg(sys_get_temp_dir() . '/sprachtausch'));

echo "\n";
printf("%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);

exit($gescheitert === 0 ? 0 : 1);
