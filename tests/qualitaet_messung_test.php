<?php

declare(strict_types=1);

/**
 * Die Qualitaetsstufe aus den Messwerten.
 *
 * Sonst kommt sie nur aus dem Namen. Traegt eine Datei keinen — nach einem
 * Import heisst sie «Titel 2025.mkv» —, blieb `quality_id` auf null, und
 * null ist schlechter als alles: jedes Release galt als Aufwertung, auch ein
 * 1080p-WEB gegen ein gemessenes 4K-Remux.
 *
 * Aufruf: php tests/qualitaet_messung_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Database;
use App\Media\QualitaetAusMessung;

$bestanden = 0;
$gescheitert = 0;

function pruefe(string $was, mixed $ist, mixed $soll): void
{
    global $bestanden, $gescheitert;
    if ($ist === $soll) { printf("  %-58s ok\n", $was); $bestanden++; return; }
    printf("  %-58s FEHLGESCHLAGEN (erwartet %s, war %s)\n", $was,
        var_export($soll, true), var_export($ist, true));
    $gescheitert++;
}

$settings = require dirname(__DIR__) . '/config/config.php';
date_default_timezone_set('Europe/Berlin');
$db = new Database($settings['db']);
$ableitung = new QualitaetAusMessung($db);

$stufe = function (array $angaben, string $quelle = 'ffprobe') use ($db, $ableitung): string {
    $id = $ableitung->fuer(['media_source' => $quelle, 'media_info' => json_encode($angaben)]);

    return $id === 0 ? 'Unbekannt'
        : (string) $db->scalar('SELECT title FROM quality_definition WHERE quality_id = ?', [$id]);
};

$ton = static fn (string ...$codecs): array
    => array_map(static fn ($c) => ['codec' => $c, 'sprache' => 'de'], $codecs);

echo "\n== Verlustfreier Ton und hohe Bitrate heißen Scheibe\n";

// Ein grosses Remux: HEVC, HDR10, DTS-HD MA und TrueHD Atmos.
pruefe('Ein 4K-Remux wird als Remux-2160p erkannt',
    $stufe(['breite' => 3840, 'hoehe' => 2160, 'bitrate' => 80_000_000,
            'tonspuren' => $ton('dts', 'truehd', 'ac3')]), 'Remux-2160p');
pruefe('Ein 1080p-Remux ebenso',
    $stufe(['breite' => 1920, 'hoehe' => 1080, 'bitrate' => 28_000_000,
            'tonspuren' => $ton('truehd')]), 'Remux-1080p');

echo "\n== Ohne diese Anzeichen bleibt es ein Streamrelease\n";

pruefe('2160p mit 18 Mbit/s und EAC3',
    $stufe(['breite' => 3840, 'hoehe' => 2160, 'bitrate' => 18_000_000,
            'tonspuren' => $ton('eac3')]), 'WEBDL-2160p');
pruefe('1080p mit 6 Mbit/s und AAC',
    $stufe(['breite' => 1920, 'hoehe' => 1080, 'bitrate' => 6_000_000,
            'tonspuren' => $ton('aac')]), 'WEBDL-1080p');
pruefe('Dazwischen: von der Scheibe neu kodiert',
    $stufe(['breite' => 3840, 'hoehe' => 2160, 'bitrate' => 32_000_000,
            'tonspuren' => $ton('ac3')]), 'Bluray-2160p');

echo "\n== Die Breite entscheidet, nicht die Höhe\n";

// Ein Kinofilm im Breitbild misst 1920x800. Nach der Hoehe waere das 720p,
// und die Datei liesse sich von einem 1080p-Release ueberschreiben.
pruefe('1920x800 ist 1080p, nicht 720p',
    $stufe(['breite' => 1920, 'hoehe' => 800, 'bitrate' => 25_000_000,
            'tonspuren' => $ton('dts-hd')]), 'Remux-1080p');
pruefe('3840x1600 ist 2160p',
    $stufe(['breite' => 3840, 'hoehe' => 1600, 'bitrate' => 60_000_000,
            'tonspuren' => $ton('truehd')]), 'Remux-2160p');

echo "\n== Geraten wird nur aus echten Messwerten\n";

pruefe('Ohne Auflösung keine Stufe',
    $stufe(['breite' => 0, 'hoehe' => 0, 'bitrate' => 0, 'tonspuren' => []]), 'Unbekannt');
pruefe('Aus dem Namen Geratenes zählt nicht',
    $stufe(['breite' => 3840, 'hoehe' => 2160, 'bitrate' => 88_864_000,
            'tonspuren' => $ton('truehd')], 'name'), 'Unbekannt');

// Scheibenabzuege sind kein Messergebnis: BR-DISK bezeichnet einen ganzen
// Ordner, Raw-HD einen Mitschnitt. Einer einzelnen Datei sieht man das nicht
// an, also darf die Ableitung dort nie landen.
foreach (['BR-DISK', 'Raw-HD'] as $sonderfall) {
    $getroffen = false;

    foreach ([[3840, 2160, 90_000_000], [1920, 1080, 30_000_000], [1280, 720, 15_000_000]] as [$b, $h, $r]) {
        if ($stufe(['breite' => $b, 'hoehe' => $h, 'bitrate' => $r,
                    'tonspuren' => $ton('truehd')]) === $sonderfall) {
            $getroffen = true;
        }
    }

    pruefe('Die Ableitung landet nie auf ' . $sonderfall, $getroffen, false);
}

echo "\n== Der Scan nimmt die Messung, wenn der Name nichts sagt\n";

// Bis 0.8.12 nahm der Scan dann WEBDL mit der gemessenen Aufloesung an. Damit
// stand eine Stufe fest, und die Ableitung kam nie mehr zum Zug: ein Remux mit
// TrueHD galt als WEBDL, und jedes Bluray-Release als Aufwertung.
$config  = new \App\Core\Config($db, dirname(__DIR__) . '/config/config.php');
$scan    = new \App\Task\Handler\ScanLibraryTask($db, $config, new \App\Core\Logger($db, 'ScanLibrary', false));
$berichtige = new ReflectionMethod($scan, 'berichtige');
$remux   = new \App\Media\MediaInfo(1920, 1080, 'h264', 7200, [['codec' => 'truehd', 'sprache' => 'de']], [], 28_000_000);
$titel   = static fn (?\App\Parser\ParsedQuality $q): string => $q === null ? 'keine'
    : (string) $db->scalar('SELECT title FROM quality_definition WHERE quality_id = ?', [$q->qualityId]);

pruefe('Ohne Angabe im Namen: aus Ton und Bitrate', $titel($berichtige->invoke($scan, null, $remux, 'Film.mkv')), 'Remux-1080p');
pruefe('Mit Angabe im Namen bleibt die Quelle aus dem Namen',
    $titel($berichtige->invoke($scan, new \App\Parser\ParsedQuality(15, 1, 'bluray', 1080), $remux, 'Film.mkv')), 'Bluray-1080p');

echo "\n== Einmal nach dem Update: was der Scan nur geraten hat\n";

$eintrag = $db->insert('media_item', ['media_type' => 'movie', 'title' => 'Messprobe', 'sort_title' => 'messprobe',
    'clean_title' => 'messprobe', 'year' => 2020, 'path' => '/tmp/messprobe/Messprobe (2020)', 'quality_profile_id' => 1]);
$messwerte = json_encode(['breite' => 1920, 'hoehe' => 1080, 'bitrate' => 28_000_000, 'tonspuren' => $ton('truehd')]);
$geraten = $db->insert('media_file', ['item_id' => $eintrag, 'relative_path' => 'Messprobe.mkv', 'size' => 1,
    'quality_id' => 14, 'scene_name' => 'Messprobe', 'media_source' => 'ffprobe', 'media_info' => $messwerte]);
$benannt = $db->insert('media_file', ['item_id' => $eintrag, 'relative_path' => 'Messprobe (2020) [WEBDL-1080p].mkv', 'size' => 1,
    'quality_id' => 14, 'scene_name' => 'Messprobe.2020.1080p.WEB-DL-GRP', 'media_source' => 'ffprobe', 'media_info' => $messwerte]);

(new ReflectionProperty($scan, 'parser'))->setValue($scan, new \App\Parser\ReleaseParser());
(new ReflectionMethod($scan, 'qualitaetNachpruefen'))->invoke($scan);
$stufeVon = static fn (int $id): string => (string) $db->scalar(
    'SELECT q.title FROM media_file f JOIN quality_definition q ON q.quality_id = f.quality_id WHERE f.id = ?', [$id]);

pruefe('Die nur geratene Stufe wird aus der Messung neu bestimmt', $stufeVon($geraten), 'Remux-1080p');
pruefe('Was ein Releasename nennt, bleibt', $stufeVon($benannt), 'WEBDL-1080p');
pruefe('Ausgelöst von Migration 038', str_contains(
    (string) file_get_contents(dirname(__DIR__) . '/db/migrations/038_hindernis.sql'), "'qualitaet_nachpruefen'"), true);
$db->execute('DELETE FROM media_item WHERE id = ?', [$eintrag]);

echo "\n";
printf("%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);

exit($gescheitert === 0 ? 0 : 1);
