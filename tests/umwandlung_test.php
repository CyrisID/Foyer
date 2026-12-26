<?php

declare(strict_types=1);

/**
 * Dolby Vision 5 erkennen und nach HDR10 umwandeln.
 *
 * Von unten nach oben: was der ffprobe-Leser aus dem Konfigurationsdatensatz
 * macht, wie der Fortschritt gelesen und die ffmpeg-Befehlszeile gebaut wird,
 * woran ein unbrauchbares Ergebnis scheitert. Dann die Pruefung von ffmpeg,
 * das Vormerken, der Laeufer als eigener Prozess mit Austausch, Abbruch,
 * Fehlern und Unterbrechung, das Loeschen der Originale nach der Frist, die
 * Durchsicht des Bestands und zuletzt die Oberflaeche ueber HTTP.
 *
 * ffmpeg und ffprobe sind Attrappen (tests/doubles/ffmpeg-attrappe): die
 * «Videodateien» enthalten die JSON-Antwort, die ffprobe zu ihnen gaebe.
 *
 * Aufruf: php tests/umwandlung_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Media\Ffprobe;
use App\Media\MediaInfo;
use App\Media\MediaInfoReader;
use App\Media\Umwandlung;
use App\Task\Handler\ConvertVideosTask;
use App\Task\Handler\RefreshMediaInfoTask;
use App\Task\TaskProgress;

$bestanden   = 0;
$gescheitert = 0;

function pruefe(string $was, mixed $ist, mixed $soll): void
{
    global $bestanden, $gescheitert;

    if ($ist === $soll) {
        printf("  %-62s ok\n", $was);
        $bestanden++;

        return;
    }

    printf("  %-62s FEHLGESCHLAGEN (erwartet %s, war %s)\n", $was,
        var_export($soll, true), mb_substr(var_export($ist, true), 0, 300));
    $gescheitert++;
}

$root     = dirname(__DIR__);
$settings = require $root . '/config/config.php';
date_default_timezone_set($settings['app']['timezone'] ?? 'Europe/Berlin');

$database = new Database($settings['db']);
$config   = new Config($database, $root . '/config/config.php');
$logger   = new Logger($database, 'ConvertVideos', false);

/**
 * Die Antwort von ffprobe zu einer Datei.
 *
 * @param array<string, mixed> $attrappe steuert die ffmpeg-Attrappe
 */
function probe(?int $profil, array $attrappe = [], string $codec = 'hevc', float $dauer = 6000.0,
    ?string $farbraum = null): string
{
    $video = ['index' => 0, 'codec_name' => $codec, 'codec_type' => 'video', 'profile' => 'Main 10',
        'width' => 3840, 'height' => 2160, 'pix_fmt' => 'yuv420p10le', 'r_frame_rate' => '24000/1001'];

    if ($profil !== null) {
        $video['side_data_list'] = [['side_data_type' => 'DOVI configuration record', 'dv_version_major' => 1,
            'dv_version_minor' => 0, 'dv_profile' => $profil, 'dv_level' => 6, 'rpu_present_flag' => 1,
            'el_present_flag' => 0, 'bl_present_flag' => 1,
            'dv_bl_signal_compatibility_id' => $profil === 5 ? 0 : 1]];
    }

    if ($profil === 8 || $profil === null) {
        $video['color_space']    = 'bt2020nc';
        $video['color_transfer'] = 'smpte2084';
    }

    if ($farbraum !== null) {
        $video['color_space'] = $farbraum;
        unset($video['color_transfer']);
    }

    $daten = [
        'streams' => [
            $video,
            ['index' => 1, 'codec_name' => 'eac3', 'codec_type' => 'audio', 'channels' => 6,
                'tags' => ['language' => 'ger']],
            ['index' => 2, 'codec_name' => 'truehd', 'codec_type' => 'audio', 'channels' => 8,
                'tags' => ['language' => 'eng']],
            ['index' => 3, 'codec_name' => 'subrip', 'codec_type' => 'subtitle', 'tags' => ['language' => 'ger']],
        ],
        'format' => ['duration' => sprintf('%.3f', $dauer), 'bit_rate' => '20000000'],
    ];

    if ($attrappe !== []) {
        $daten['attrappe'] = $attrappe;
    }

    return (string) json_encode($daten, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}

$leser = new MediaInfoReader(new Ffprobe($root));

// --- Erkennen --------------------------------------------------------------

echo "\nERKENNEN\n";

$p5 = $leser->auswerten(probe(5));
pruefe('Profil 5 wird erkannt', $p5?->dolbyVision, 5);
pruefe('Und braucht die Umwandlung', $p5?->nurDolbyVision(), true);
pruefe('Die Oberfläche nennt es Dolby Vision 5', $p5?->hdr, 'Dolby Vision 5');

$p8 = $leser->auswerten(probe(8));
pruefe('Profil 8 wird erkannt', $p8?->dolbyVision, 8);
pruefe('Braucht aber keine Umwandlung', $p8?->nurDolbyVision(), false);
pruefe('Seine Grundschicht ist HDR10', $p8?->hdr, 'HDR10');

$ipt = $leser->auswerten(probe(null, farbraum: 'ipt-c2'));
pruefe('Ohne Datensatz verrät IPT-C2 das Profil 5', $ipt?->dolbyVision, 5);

$ohne = $leser->auswerten(probe(null));
pruefe('Ohne Dolby Vision bleibt das Feld leer', $ohne?->dolbyVision, null);
pruefe('Und HDR10 bleibt HDR10', $ohne?->hdr, 'HDR10');

pruefe('Der Leserstand steigt auf 3', MediaInfo::LESERSTAND, 3);
pruefe('Gespeichert wird das Profil mit', $p5?->alsArray()['dv'] ?? null, 5);
pruefe('Und kommt beim Lesen zurück', MediaInfo::ausArray($p5?->alsArray() ?? [])->dolbyVision, 5);

// --- Bausteine -------------------------------------------------------------

echo "\nBAUSTEINE\n";

$fortschritt = tempnam(sys_get_temp_dir(), 'fortschritt');
file_put_contents($fortschritt, "frame=100\nfps=31.50\nout_time_us=60000000\nspeed=1.20x\nprogress=continue\n"
    . "frame=200\nfps=33.00\nout_time_us=125500000\nspeed=1.31x\nprogress=continue\nframe=2");
pruefe('Der letzte vollständige Block zählt', Umwandlung::fortschritt($fortschritt),
    ['bilder' => 200, 'fps' => 33.0, 'sekunden' => 125.5, 'tempo' => 1.31]);
file_put_contents($fortschritt, "frame=1\nfps=0.0\nout_time_us=N/A\nspeed=N/A\nprogress=continue\n");
pruefe('N/A am Anfang ergibt nichts Falsches', Umwandlung::fortschritt($fortschritt), ['bilder' => 1, 'fps' => 0.0]);

// Seit ffmpeg 7 nennt -progress die Zeit der Spur, die am weitesten zurueck-
// liegt; mit einem Titelbild bleibt sie bei 0. Dann zaehlen die Bilder.
pruefe('Hängt die Zeit, zählen die Bilder', Umwandlung::nachBildern(
    ['bilder' => 11904, 'fps' => 476.0, 'sekunden' => 0.0, 'tempo' => 0.0], 24000 / 1001, 8576.0),
    ['bilder' => 11904, 'fps' => 476.0, 'sekunden' => 496.5, 'tempo' => 19.85]);
pruefe('Ohne Zeitangabe ebenso', Umwandlung::nachBildern(['bilder' => 2398, 'fps' => 480.0], 23.976),
    ['bilder' => 2398, 'fps' => 480.0, 'sekunden' => 100.0, 'tempo' => 20.02]);
pruefe('Stimmt die Zeit, bleibt sie', Umwandlung::nachBildern(
    ['bilder' => 2400, 'fps' => 44.0, 'sekunden' => 100.2, 'tempo' => 1.84], 23.976, 8576.0),
    ['bilder' => 2400, 'fps' => 44.0, 'sekunden' => 100.2, 'tempo' => 1.84]);
pruefe('Ohne Bildrate bleibt alles, wie es ist', Umwandlung::nachBildern(['bilder' => 500, 'sekunden' => 0.0], null),
    ['bilder' => 500, 'sekunden' => 0.0]);
pruefe('Nie über die Laufzeit hinaus', Umwandlung::nachBildern(['bilder' => 999999, 'fps' => 400.0], 23.976, 8576.0)['sekunden'],
    8576.0);
@unlink($fortschritt);
pruefe('Ohne Datei kein Fortschritt', Umwandlung::fortschritt('/gibt/es/nicht'), []);

$mitNvenc = Umwandlung::argumente(['nvenc_laeuft' => true, 'apply_dovi' => false], '/q/a.mkv', '/z/1.mkv', '/z/1.fortschritt');
$ohneNvenc = Umwandlung::argumente(['nvenc_laeuft' => false, 'apply_dovi' => true], '/q/a.mkv', '/z/1.mkv', '/z/1.fortschritt');
$text = static fn (array $a): string => implode(' ', $a);

pruefe('NVENC mit p7, hq und CQ 19', str_contains($text($mitNvenc),
    '-c:v hevc_nvenc -preset p7 -tune hq -rc vbr -cq 19 -b:v 0 -profile:v main10 -pix_fmt p010le'), true);
pruefe('Ohne NVENC x265 medium mit CRF 19', str_contains($text($ohneNvenc), '-c:v libx265 -preset medium -crf 19'), true);
pruefe('libplacebo nach BT.2020/PQ im begrenzten Bereich', str_contains($text($mitNvenc),
    'libplacebo=colorspace=bt2020nc:color_primaries=bt2020:color_trc=smpte2084:range=tv:format=yuv420p10le,'), true);
pruefe('apply_dovi nur, wenn libplacebo es kennt',
    [str_contains($text($mitNvenc), 'apply_dovi'), str_contains($text($ohneNvenc), ':apply_dovi=true,')], [false, true]);
pruefe('Alle Spuren, Ton und Untertitel kopiert', str_contains($text($mitNvenc), '-map 0') && str_contains($text($mitNvenc),
    '-c:a copy -c:s copy'), true);
pruefe('Die Statistik der alten Spur wird geleert', substr_count($text($mitNvenc), '-metadata:s:v:0'), 6);
pruefe('Fortschritt in die Datei, Ziel zuletzt', [array_search('-progress', $mitNvenc, true) !== false,
    end($mitNvenc)], [true, '/z/1.mkv']);

// Unter Windows startet cmd den Laeufer. Als Liste setzte PHP jedes Argument
// in Anfuehrungszeichen, und cmd laese «start"»; das war der Fehler in 0.8.31.
pruefe('Unter Windows eine fertige Zeile für cmd', Umwandlung::startbefehl(
    'C:\\Windows\\system32\\cmd.exe', 'C:\\Program Files\\PHP\\php.exe', 'D:\\Foyer\\bin\\umwandeln.php'),
    '"C:\\Windows\\system32\\cmd.exe" /c start "" /b "C:\\Program Files\\PHP\\php.exe" "D:\\Foyer\\bin\\umwandeln.php"');
pruefe('Hinter /c beginnt sie nicht mit einem Anführungszeichen', str_starts_with(explode(' /c ', (string)
    Umwandlung::startbefehl('C:\\cmd.exe', 'C:\\php\\php.exe', 'D:\\Foyer\\bin\\umwandeln.php'), 2)[1], 'start '), true);
pruefe('Mit einem Prozentzeichen im Pfad ohne cmd', Umwandlung::startbefehl(
    'C:\\Windows\\system32\\cmd.exe', 'C:\\php\\php.exe', 'D:\\100%\\bin\\umwandeln.php'),
    ['C:\\php\\php.exe', 'D:\\100%\\bin\\umwandeln.php']);

$vorher = $leser->auswerten(probe(5));
pruefe('Ein passendes Ergebnis taugt', Umwandlung::mangel($vorher, $leser->auswerten(probe(null))), null);
pruefe('Ohne Lesbares nicht', Umwandlung::mangel($vorher, null), 'ffprobe kann es nicht lesen.');
pruefe('Mit Dolby Vision nicht', Umwandlung::mangel($vorher, $leser->auswerten(probe(8))), 'es trägt noch Dolby Vision.');
pruefe('Zu kurz nicht', Umwandlung::mangel($vorher, $leser->auswerten(probe(null, dauer: 3000))),
    'die Laufzeit ist 3000 s statt 6000 s.');
pruefe('Eine Minute Abweichung bei 100 Minuten ist zu viel',
    Umwandlung::mangel($vorher, $leser->auswerten(probe(null, dauer: 5940))) !== null, true);

// --- Werkzeuge und Ordner --------------------------------------------------

$tmp       = sys_get_temp_dir() . '/foyer-umwandlung-test-' . getmypid();
$werkzeuge = $tmp . '/werkzeuge';
$bibliothek = $tmp . '/bibliothek';
$arbeit    = $tmp . '/arbeit';
@mkdir($werkzeuge, 0775, true);
@mkdir($bibliothek, 0775, true);

foreach (['ffmpeg', 'ffprobe'] as $name) {
    copy($root . '/tests/doubles/ffmpeg-attrappe/' . $name, $werkzeuge . '/' . $name);
    chmod($werkzeuge . '/' . $name, 0755);
}

$verhalten = static function (array $werte) use ($werkzeuge): void {
    file_put_contents($werkzeuge . '/verhalten.json', json_encode($werte));
};

$vorherFfprobe = (string) $config->setting('ffprobe_path', '');
$config->saveSetting('ffprobe_path', $werkzeuge);
$config->saveSetting('umwandlung_ordner', $arbeit);
$config->saveSetting(Umwandlung::SCHALTER, '1');

register_shutdown_function(static function () use ($config, $vorherFfprobe, $tmp): void {
    $config->saveSetting('ffprobe_path', $vorherFfprobe);
    $config->loeschen('umwandlung_ordner');
    $config->loeschen(Umwandlung::SCHALTER);
    exec('rm -rf ' . escapeshellarg($tmp));
});

$umwandlung = new Umwandlung($database, $config, $logger, $root);
$leser      = new MediaInfoReader(Ffprobe::nachEinstellung($root, $config));

// --- ffmpeg pruefen --------------------------------------------------------

echo "\nFFMPEG PRUEFEN\n";

pruefe('ffmpeg liegt neben ffprobe', $umwandlung->ffmpeg(), $werkzeuge . '/ffmpeg');

$verhalten([]);
$pruefung = $umwandlung->pruefung(true);
pruefe('Mit allem: bereit, kodiert mit NVENC', [$pruefung['ok'], $pruefung['nvenc_laeuft'], $pruefung['meldung']],
    [true, true, 'Bereit: libplacebo über Vulkan, kodiert mit NVENC auf der Grafikkarte.']);
pruefe('Die Fassung wird genannt', $pruefung['version'], 'n8.1-attrappe');

$verhalten(['nvenc_laeuft' => false]);
$pruefung = $umwandlung->pruefung();
pruefe('Ein Tag lang gilt die alte Prüfung', $pruefung['nvenc_laeuft'], true);
$pruefung = $umwandlung->pruefung(true);
pruefe('Aufgeführt, aber nicht lauffähig: x265', [$pruefung['ok'], $pruefung['nvenc_laeuft'], $pruefung['meldung']],
    [true, false, 'Bereit: libplacebo über Vulkan, kodiert mit x265 auf der CPU; NVENC ist aufgeführt, aber nicht lauffähig.']);

$verhalten(['placebo' => false]);
$pruefung = $umwandlung->pruefung(true);
pruefe('Ohne libplacebo geht es nicht', [$pruefung['ok'], str_contains($pruefung['meldung'], 'es fehlt libplacebo.')],
    [false, true]);
pruefe('Und der richtige Build wird genannt', str_contains($pruefung['meldung'], 'ffmpeg-n8.1-latest-win64-gpl-8.1'), true);

$verhalten(['vulkan_laeuft' => false]);
$pruefung = $umwandlung->pruefung(true);
pruefe('Lässt sich Vulkan nicht öffnen, wird das gesagt', [$pruefung['ok'],
    str_starts_with($pruefung['meldung'], 'Vulkan lässt sich im Dienst nicht öffnen: ')], [false, true]);

$verhalten(['apply_dovi' => true]);
$pruefung = $umwandlung->pruefung(true);
pruefe('apply_dovi wird erkannt', $pruefung['apply_dovi'], true);
$verhalten([]);
$umwandlung->pruefung(true);

// --- Vormerken -------------------------------------------------------------

echo "\nVORMERKEN\n";

$profil  = (int) $database->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');
$webdl   = (int) $database->scalar("SELECT quality_id FROM quality_definition WHERE title = 'WEBDL-2160p'");

/** Ein Film mit einer Datei, deren Inhalt die ffprobe-Antwort ist. */
$film = static function (string $titel, string $inhalt, string $endung = 'mkv') use ($database, $profil, $webdl,
    $bibliothek, $leser): array {
    $ordner = $bibliothek . '/' . $titel;
    @mkdir($ordner, 0775, true);
    file_put_contents("$ordner/$titel.$endung", $inhalt);

    $eintrag = $database->insert('media_item', [
        'media_type' => 'movie', 'title' => $titel, 'sort_title' => mb_strtolower($titel),
        'clean_title' => mb_strtolower($titel), 'year' => 2024, 'quality_profile_id' => $profil, 'path' => $ordner,
    ]);
    $datei = $database->insert('media_file', [
        'item_id' => $eintrag, 'relative_path' => "$titel.$endung", 'size' => strlen($inhalt),
        'quality_id' => $webdl, 'quality_revision' => 1,
        ...MediaInfo::spalten($leser->auswerten($inhalt)),
    ]);
    $einheit = $database->insert('media_unit', ['item_id' => $eintrag, 'title' => $titel]);
    $database->execute('INSERT INTO unit_file (unit_id, file_id) VALUES (?, ?)', [$einheit, $datei]);

    return ['eintrag' => $eintrag, 'datei' => $datei, 'pfad' => "$ordner/$titel.$endung"];
};

$auftrag = static fn (int $datei): ?array => $database->one('SELECT * FROM umwandlung WHERE file_id = ?', [$datei]);

$database->execute('DELETE FROM umwandlung');
$a = $film('Erster Film', probe(5));
$b = $film('Zweiter Film', probe(5), 'mp4');
$c = $film('Ohne Dolby', probe(null));
$d = $film('Profil acht', probe(8));

pruefe('Zwei Dateien mit Dolby Vision 5 vorgemerkt', $umwandlung->vormerken(), 2);
pruefe('Ein zweites Mal nicht noch einmal', $umwandlung->vormerken(), 0);
pruefe('Profil 8 und HDR10 bleiben unberührt', [$auftrag($c['datei']), $auftrag($d['datei'])], [null, null]);
pruefe('Der Auftrag kennt Eintrag und Größe', [(int) $auftrag($a['datei'])['item_id'],
    (int) $auftrag($a['datei'])['groesse_vorher']], [$a['eintrag'], strlen(probe(5))]);

// --- Der Laeufer -----------------------------------------------------------

echo "\nUMWANDELN\n";

/** Wartet, bis ein Auftrag einen dieser Zustaende hat. */
$warte = static function (int $datei, array $zustaende, float $sekunden = 40) use ($database): string {
    $ende = microtime(true) + $sekunden;

    do {
        $status = (string) $database->scalar(
            'SELECT status FROM umwandlung WHERE file_id = ? OR (file_id IS NULL AND ? = 0) ORDER BY id DESC LIMIT 1',
            [$datei, $datei]
        );

        if (in_array($status, $zustaende, true)) {
            return $status;
        }

        usleep(200_000);
    } while (microtime(true) < $ende);

    return $status;
};

$ruhe = static function () use ($umwandlung): bool {
    for ($i = 0; $i < 150 && $umwandlung->laeuft(); $i++) {
        usleep(200_000);
    }

    return !$umwandlung->laeuft();
};

$aufgabe = static function (array $rumpf = []) use ($database, $config, $logger): string {
    $id = $database->insert('command', ['name' => 'ConvertVideos', 'status' => 'started']);
    (new ConvertVideosTask($database, $config, $logger))->run($rumpf, new TaskProgress($database, $id));

    return (string) $database->scalar('SELECT message FROM command WHERE id = ?', [$id]);
};

$meldung = $aufgabe();
pruefe('Die Aufgabe startet den Läufer', $meldung, 'Umwandlung gestartet für 2 Dateien.');
pruefe('Die erste Datei wird fertig', $warte($a['datei'], ['fertig', 'fehler', 'tausch']), 'fertig');
pruefe('Die zweite danach im selben Lauf', $warte($b['datei'], ['fertig', 'fehler', 'tausch']), 'fertig');
pruefe('Danach endet der Läufer', $ruhe(), true);

$fertig = $auftrag($a['datei']);
$neu    = $leser->lies($a['pfad']);
pruefe('An ihrem Platz liegt jetzt HDR10', [$neu?->hdr, $neu?->dolbyVision], ['HDR10', null]);
pruefe('Das Original liegt im Arbeitsordner', $fertig['original'], $arbeit . '/Originale/' . $fertig['id']
    . ' - Erster Film.mkv');
pruefe('Und ist unverändert', (string) @file_get_contents((string) $fertig['original']), probe(5));
pruefe('Aufbewahrt für dreißig Tage', (int) round((strtotime((string) $fertig['original_bis']) - time()) / 86400), 30);
pruefe('Mit NVENC gerechnet', $fertig['encoder'], 'nvenc');
pruefe('Größe nachher steht im Auftrag', (int) $fertig['groesse_nachher'], filesize($a['pfad']));

$zeile = $database->one('SELECT * FROM media_file WHERE id = ?', [$a['datei']]);
$info  = MediaInfo::ausArray((array) json_decode((string) $zeile['media_info'], true));
pruefe('Foyer kennt die neue Datei', [(int) $zeile['size'], $info->hdr, $info->dolbyVision],
    [filesize($a['pfad']), 'HDR10', null]);
pruefe('Die Einstufung bleibt, die Aufwertung holt nichts zurück', (int) $zeile['quality_id'], $webdl);
pruefe('Arbeitsdateien sind weg', glob($arbeit . '/Arbeit/*') ?: [], []);
pruefe('Kein zweites Vormerken der umgewandelten Datei', $umwandlung->vormerken(), 0);

$mp4 = $database->one('SELECT relative_path FROM media_file WHERE id = ?', [$b['datei']]);
pruefe('Aus .mp4 wird .mkv', $mp4['relative_path'], 'Zweiter Film.mkv');
pruefe('Die alte .mp4 liegt nicht mehr in der Bibliothek', [is_file($b['pfad']),
    is_file($bibliothek . '/Zweiter Film/Zweiter Film.mkv')], [false, true]);
pruefe('Im Protokoll steht, was geschah', (int) $database->scalar(
    "SELECT COUNT(*) FROM app_log WHERE message LIKE 'Umgewandelt: %Erster Film.mkv (Dolby Vision 5 → HDR10%'"), 1);

// --- Scheitern -------------------------------------------------------------

echo "\nSCHEITERN\n";

$kaputt = $film('Kaputter Film', probe(5, ['fehler' => true]));
$kurz   = $film('Kurzer Film', probe(5, ['kurz' => true]));
$stumm  = $film('Stummer Film', probe(5, ['ohne_ton' => true]));
$weg    = $film('Weg ist er', probe(5));
$anders = $film('Ganz anders', probe(5));
file_put_contents($anders['pfad'], probe(null));
$umwandlung->vormerken();
$database->execute('DELETE FROM media_file WHERE id = ?', [$weg['datei']]);

$aufgabe();
pruefe('ffmpeg mit Fehler: gescheitert', $warte($kaputt['datei'], ['fertig', 'fehler']), 'fehler');
pruefe('Mit Code und letzter Zeile', (string) $auftrag($kaputt['datei'])['meldung'],
    'ffmpeg ist mit Code 1 abgebrochen. [Parsed_libplacebo_1 @ 0x3] Failed creating renderer | '
    . 'Error while filtering: Invalid argument');
pruefe('Zu kurz: gescheitert', [$warte($kurz['datei'], ['fertig', 'fehler']), (string) $auftrag($kurz['datei'])['meldung']],
    ['fehler', 'Das Ergebnis taugt nicht: die Laufzeit ist 3000 s statt 6000 s.']);
pruefe('Ohne Ton: gescheitert', [$warte($stumm['datei'], ['fertig', 'fehler']), (string) $auftrag($stumm['datei'])['meldung']],
    ['fehler', 'Das Ergebnis taugt nicht: 0 Tonspuren statt 2.']);
pruefe('Die Originale bleiben dabei, wo sie sind',
    [(string) file_get_contents($kaputt['pfad']), (string) file_get_contents($kurz['pfad'])],
    [probe(5, ['fehler' => true]), probe(5, ['kurz' => true])]);
pruefe('Eine geänderte Datei entfällt', [$warte($anders['datei'], ['entfallen', 'fehler', 'fertig']),
    (string) $auftrag($anders['datei'])['meldung']], ['entfallen', 'Die Datei hat kein Dolby Vision 5 mehr.']);
pruefe('Und ihre Angaben sind nachgezogen', MediaInfo::ausArray((array) json_decode((string) $database->scalar(
    'SELECT media_info FROM media_file WHERE id = ?', [$anders['datei']]), true))->dolbyVision, null);
pruefe('Eine gelöschte Datei entfällt', (string) $database->scalar(
    "SELECT status FROM umwandlung WHERE item_id = ? ORDER BY id DESC LIMIT 1", [$weg['eintrag']]), 'entfallen');
pruefe('Keine Arbeitsdateien bleiben liegen', $ruhe() ? (glob($arbeit . '/Arbeit/*') ?: []) : ['läuft noch'], []);

$kaputtId = (int) $auftrag($kaputt['datei'])['id'];
pruefe('Erneut versuchen reiht wieder ein', [$umwandlung->wiederholen($kaputtId),
    (string) $database->scalar('SELECT status FROM umwandlung WHERE id = ?', [$kaputtId])], [true, 'wartet']);
pruefe('Ein fertiger lässt sich nicht wiederholen', $umwandlung->wiederholen((int) $fertig['id']), false);
pruefe('Ein wartender lässt sich abbestellen', [$umwandlung->abbrechen($kaputtId),
    (string) $database->scalar('SELECT status FROM umwandlung WHERE id = ?', [$kaputtId])], [true, 'abgebrochen']);

// --- Abbrechen -------------------------------------------------------------

echo "\nABBRECHEN\n";

$lang = $film('Langer Film', probe(5, ['schritte' => 300, 'pause' => 0.1]));
$umwandlung->vormerken();
$aufgabe();
pruefe('Er läuft', $warte($lang['datei'], ['laeuft']), 'laeuft');

$ende = microtime(true) + 20;
while (microtime(true) < $ende && (float) $auftrag($lang['datei'])['sekunden_fertig'] <= 0) {
    usleep(300_000);
}

$laufend = Umwandlung::aufbereitet($auftrag($lang['datei']));
pruefe('Der Fortschritt kommt im Auftrag an', $laufend['sekunden_fertig'] > 0 && $laufend['anteil'] > 0, true);
pruefe('Mit Tempo und Restzeit', [(float) $laufend['tempo'], $laufend['rest'] > 0], [1.5, true]);
pruefe('Die Anzeige nennt Encoder und Anteil', (bool) preg_match('/^NVENC · \d+,\d % · \d\d:\d\d:\d\d von 01:40:00 · '
    . '24 fps · 1,50× · noch etwa \d\d:\d\d:\d\d$/', $laufend['fortschritt']), true);
pruefe('Die Aufgabe sieht den laufenden Läufer', $aufgabe(), 'Die Umwandlung läuft.');

pruefe('Abbrechen setzt die Marke', $umwandlung->abbrechen((int) $laufend['id']), true);
pruefe('Er ist abgebrochen', $warte($lang['datei'], ['abgebrochen', 'fehler', 'fertig'], 20), 'abgebrochen');
pruefe('Die halbe Datei ist weg', $ruhe() ? (glob($arbeit . '/Arbeit/*') ?: []) : ['läuft noch'], []);
pruefe('Das Original ist unberührt', (string) file_get_contents($lang['pfad']),
    probe(5, ['schritte' => 300, 'pause' => 0.1]));

// --- Unterbrochen, Austausch, Frist ----------------------------------------

echo "\nUNTERBROCHEN, AUSTAUSCH, FRIST\n";

$haengt = $film('Hängender Film', probe(5));
$umwandlung->vormerken();
$haengtId = (int) $auftrag($haengt['datei'])['id'];
$database->execute("UPDATE umwandlung SET status = 'laeuft', versuche = 1, arbeitsdatei = ? WHERE id = ?",
    [$arbeit . "/Arbeit/$haengtId.mkv", $haengtId]);
file_put_contents($arbeit . "/Arbeit/$haengtId.mkv", 'halb');
pruefe('Ohne Läufer gilt ein laufender als verwaist', $umwandlung->verwaisteZuruecksetzen(), 1);
pruefe('Er wartet wieder und beginnt von vorn', [(string) $auftrag($haengt['datei'])['status'],
    (string) $auftrag($haengt['datei'])['meldung'], is_file($arbeit . "/Arbeit/$haengtId.mkv")],
    ['wartet', 'Unterbrochen; die Umwandlung beginnt von vorn.', false]);
pruefe('Ohne Läufer gilt ein Start als nicht angelaufen', $umwandlung->angelaufen((int) $database->scalar(
    "SELECT COUNT(*) FROM umwandlung WHERE status = 'wartet'"), 0.5), false);
$database->execute("UPDATE umwandlung SET status = 'laeuft', versuche = 3 WHERE id = ?", [$haengtId]);
$umwandlung->verwaisteZuruecksetzen();
pruefe('Beim dritten Mal gilt er als gescheitert', (string) $auftrag($haengt['datei'])['status'], 'fehler');

$spaet = $film('Später getauscht', probe(5));
$umwandlung->vormerken();
$spaetId = (int) $auftrag($spaet['datei'])['id'];
file_put_contents($arbeit . "/Arbeit/$spaetId.mkv", probe(null));
$database->execute("UPDATE umwandlung SET status = 'tausch', arbeitsdatei = ? WHERE id = ?",
    [$arbeit . "/Arbeit/$spaetId.mkv", $spaetId]);
pruefe('Ein Austausch wird nachgeholt', $umwandlung->tauscheWartende(), 1);
pruefe('Danach ist er fertig', [(string) $auftrag($spaet['datei'])['status'],
    $leser->lies($spaet['pfad'])?->dolbyVision], ['fertig', null]);

$database->execute('UPDATE umwandlung SET original_bis = NOW() - INTERVAL 1 MINUTE WHERE id = ?', [(int) $fertig['id']]);
pruefe('Nach der Frist wird das Original gelöscht', [$umwandlung->originaleLoeschen(),
    is_file((string) $fertig['original'])], [1, false]);
pruefe('Und als gelöscht vermerkt', (int) $database->scalar(
    'SELECT original_geloescht FROM umwandlung WHERE id = ?', [(int) $fertig['id']]), 1);
pruefe('Die übrigen behalten ihr Original', is_file((string) $auftrag($b['datei'])['original']), true);

// --- Den Bestand durchsehen ------------------------------------------------

echo "\nBESTAND\n";

$database->execute("DELETE FROM command WHERE name IN ('ConvertVideos', 'RefreshMediaInfo')");
$alt5  = $film('Alt mit Dolby', probe(5));
$alt10 = $film('Alt in HDR10', probe(null));
$alt64 = $film('Alt in AVC', probe(null, codec: 'h264'));

// So sahen die Angaben vor 0.8.31 aus: ohne Profil, Leserstand 2.
foreach ([$alt5, $alt10, $alt64] as $alt) {
    $database->execute(
        "UPDATE media_file SET media_info = JSON_SET(JSON_REMOVE(media_info, '$.dv'), '$.leser', 2),
                media_info = JSON_SET(media_info, '$.hdr', 'HDR10') WHERE id = ?",
        [$alt['datei']]
    );
}

pruefe('Vor der Durchsicht weiß Foyer nichts davon', $umwandlung->vormerken(), 0);

$lauf = $database->insert('command', ['name' => 'RefreshMediaInfo', 'status' => 'started']);
(new RefreshMediaInfoTask($database, $config, $logger))->run(['nur_hevc' => true], new TaskProgress($database, $lauf));
$leserstand = static fn (array $alt): int => (int) $database->scalar(
    "SELECT JSON_EXTRACT(media_info, '$.leser') FROM media_file WHERE id = ?", [$alt['datei']]);

pruefe('Gelesen werden nur die HEVC-Dateien', [$leserstand($alt5), $leserstand($alt10), $leserstand($alt64)], [3, 3, 2]);
pruefe('Die Bilanz nennt den Fund', str_contains((string) $database->scalar(
    'SELECT message FROM command WHERE id = ?', [$lauf]), ', 1 mit Dolby Vision 5'), true);
pruefe('Und die Umwandlung ist angestoßen', (int) $database->scalar(
    "SELECT COUNT(*) FROM command WHERE name = 'ConvertVideos' AND status = 'queued'"), 1);
pruefe('Danach wird die Datei vorgemerkt', $umwandlung->vormerken(), 1);

$import = (string) file_get_contents($root . '/src/Task/Handler/ProcessImportsTask.php');
pruefe('Der Import stößt die Umwandlung gleich an, wenn sie eingeschaltet ist', (bool) preg_match(
    '/\$umwandeln = \$medien\?->nurDolbyVision\(\) === true\s+&& \$this->config->settingBool\(\\\\App\\\\Media\\\\Umwandlung::SCHALTER\);'
    . '.*if \(\$umwandeln \|\| \$aufraeumen\) \{\s+\(new CommandQueue\(\$this->database\)\)->push\(\'ConvertVideos\'/s', $import), true);
pruefe('Ebenso das Aufräumen, mit der Spurenwahl', (bool) preg_match(
    '/\$aufraeumen = .*Umwandlung::SPUREN_SCHALTER\).*Spurenwahl::ueberzaehlig\(\$medien->alsArray\(\)/s', $import), true);

pruefe('Die Aufgabe ist angemeldet', [\App\Task\Registry::TASKS['ConvertVideos'] ?? null,
    \App\Task\Registry::UEBERSICHT['ConvertVideos'] ?? null],
    [ConvertVideosTask::class, ['Umwandeln und aufräumen', 'bibliothek']]);
pruefe('Sie läuft stündlich', (int) $database->scalar(
    "SELECT interval_minutes FROM scheduled_task WHERE name = 'ConvertVideos'"), 60);
pruefe('Die Migration reiht die Durchsicht ein', str_contains((string) file_get_contents(
    $root . '/db/migrations/045_umwandlung.sql'), "VALUES ('RefreshMediaInfo', '{\"nur_hevc\":true}', 3, 'system')"), true);

// --- Der Schalter ----------------------------------------------------------

echo "\nSCHALTER\n";

$config->loeschen(Umwandlung::SCHALTER);
pruefe('Ab Werk ist die Umwandlung aus', $umwandlung->aktiv(), false);

$config->saveSetting(Umwandlung::SCHALTER, '0');
$database->execute("DELETE FROM command WHERE name IN ('ConvertVideos', 'RefreshMediaInfo')");
$aus     = $film('Aus mit Dolby', probe(5));
$meldung = $aufgabe();
pruefe('Ausgeschaltet merkt die Aufgabe nichts vor und startet nichts', [str_contains($meldung, 'usgeschaltet'),
    $auftrag($aus['datei']), $umwandlung->laeuft()], [true, null, false]);

$umwandlung->vormerken();
$umwandlung->arbeite();
pruefe('Der Läufer nimmt ausgeschaltet keinen Auftrag', (string) $auftrag($aus['datei'])['status'], 'wartet');

$spaet = $film('Spät mit Dolby', probe(5));
$database->execute("UPDATE media_file SET media_info = JSON_SET(JSON_REMOVE(media_info, '$.dv'), '$.leser', 2)
                     WHERE id = ?", [$spaet['datei']]);
$lauf = $database->insert('command', ['name' => 'RefreshMediaInfo', 'status' => 'started']);
(new RefreshMediaInfoTask($database, $config, $logger))->run(['nur_hevc' => true], new TaskProgress($database, $lauf));
pruefe('Die Durchsicht findet sie, stößt ausgeschaltet aber nichts an', [str_contains((string) $database->scalar(
    'SELECT message FROM command WHERE id = ?', [$lauf]), ', 1 mit Dolby Vision 5'), (int) $database->scalar(
    "SELECT COUNT(*) FROM command WHERE name = 'ConvertVideos' AND status = 'queued'")], [true, 0]);

$database->execute('DELETE FROM umwandlung WHERE file_id IN (?, ?)', [$aus['datei'], $spaet['datei']]);
$config->saveSetting(Umwandlung::SCHALTER, '1');

// --- Oberflaeche -----------------------------------------------------------

echo "\nOBERFLAECHE\n";

file_put_contents($root . '/router.php', <<<'PHP'
<?php
$pfad = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($pfad !== '/' && is_file(__DIR__ . '/public' . $pfad)) { return false; }
require __DIR__ . '/public/index.php';
PHP);

$protokoll = tempnam(sys_get_temp_dir(), 'umwandlung-server');
$server    = proc_open(
    ['php', '-S', '127.0.0.1:8217', '-t', 'public', 'router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $protokoll, 'a'], 2 => ['file', $protokoll, 'a']],
    $rohre,
    $root
);

register_shutdown_function(static function () use ($server, $root): void {
    if (is_resource($server)) {
        proc_terminate($server);
    }

    @unlink($root . '/router.php');
});

for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', 8217) === false; $i++) {
    usleep(100_000);
}

/** @return array{code:int, text:string} */
function abruf(string $methode, string $pfad, string $dose, array $kopf = [], ?string $rumpf = null): array
{
    $c = curl_init('http://127.0.0.1:8217' . $pfad);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $methode, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => $kopf, CURLOPT_COOKIEFILE => $dose, CURLOPT_COOKIEJAR => $dose]);

    if ($rumpf !== null) {
        curl_setopt($c, CURLOPT_POSTFIELDS, $rumpf);
    }

    $text = (string) curl_exec($c);

    return ['code' => (int) curl_getinfo($c, CURLINFO_HTTP_CODE), 'text' => $text];
}

function merkmal(string $dose): string
{
    foreach (file($dose) ?: [] as $zeile) {
        $teile = explode("\t", trim($zeile));

        if (count($teile) === 7 && $teile[5] === 'foyer_csrf') {
            return $teile[6];
        }
    }

    return '';
}

$dose = (string) tempnam(sys_get_temp_dir(), 'umwandlung-keks');
abruf('GET', '/login', $dose);
abruf('POST', '/login', $dose, [], http_build_query(['_token' => merkmal($dose), 'username' => 'konrad',
    'password' => 'einsehrlangespw']));

$senden = static function (string $pfad) use ($dose): array {
    $antwort = abruf('POST', $pfad, $dose, ['Content-Type: application/json', 'X-CSRF-Token: ' . merkmal($dose)], '{}');

    return [$antwort['code'], json_decode($antwort['text'], true) ?: []];
};

// Ein laufender Auftrag fuer die Anzeige; einen Laeufer gibt es dazu nicht.
$database->execute(
    "UPDATE umwandlung SET status = 'laeuft', encoder = 'x265', sekunden_gesamt = 6000, sekunden_fertig = 1500,
            fps = 12.4, tempo = 0.52, started_at = NOW() WHERE id = ?",
    [$haengtId]
);

$seite = abruf('GET', '/system', $dose)['text'];
pruefe('Die Systemseite hat den Abschnitt', str_contains($seite, '<div class="eyebrow">Umwandeln und aufräumen</div>'), true);
pruefe('Mit dem Ergebnis der Prüfung', str_contains($seite,
    'Bereit: libplacebo über Vulkan, kodiert mit NVENC auf der Grafikkarte. ffmpeg n8.1-attrappe.'), true);
pruefe('Der laufende steht offen, mit Fortschritt', str_contains($seite,
    'x265 · 25,0 % · 00:25:00 von 01:40:00 · 12 fps · 0,52× · noch etwa 02:24:14'), true);
pruefe('Mit Balken und Knopf zum Abbrechen', [str_contains($seite, 'style="width: 25%"'),
    str_contains($seite, "umwandlungAbbrechen(this, $haengtId)")], [true, true]);
pruefe('Gescheiterte lassen sich erneut versuchen', str_contains($seite,
    'Gescheitert: Das Ergebnis taugt nicht: die Laufzeit ist 3000 s statt 6000 s.'), true);
pruefe('Fertige nennen die Frist des Originals', str_contains($seite, 'Original aufbewahrt bis '
    . date('d.m.Y', strtotime('+30 days'))), true);
pruefe('Und das gelöschte als gelöscht', str_contains($seite, 'Original gelöscht.'), true);
pruefe('Die Aufgabe hat ihre Kachel', str_contains($seite, '<span class="auftrag__titel">Umwandeln und aufräumen</span>'), true);

$stand = json_decode(abruf('GET', '/system/umwandlung', $dose)['text'], true);
pruefe('Der Stand zum Nachfragen', [$stand['id'] ?? null, $stand['anteil'] ?? null], [$haengtId, 0.25]);

[$code, ] = $senden('/system/umwandlung/' . $kaputtId . '/wiederholen');
pruefe('Erneut versuchen über die Seite', [$code, (string) $database->scalar(
    'SELECT status FROM umwandlung WHERE id = ?', [$kaputtId])], [200, 'wartet']);
pruefe('Und die Aufgabe ist eingereiht', (int) $database->scalar(
    "SELECT COUNT(*) FROM command WHERE name = 'ConvertVideos' AND status = 'queued'") >= 1, true);
[$code, ] = $senden('/system/umwandlung/' . $kaputtId . '/abbrechen');
pruefe('Abbestellen über die Seite', [$code, (string) $database->scalar(
    'SELECT status FROM umwandlung WHERE id = ?', [$kaputtId])], [200, 'abgebrochen']);
[$code, $antwort] = $senden('/system/umwandlung/' . (int) $fertig['id'] . '/abbrechen');
pruefe('Ein fertiger lässt sich nicht abbrechen', [$code, $antwort['error'] ?? null],
    [409, 'Diese Umwandlung läuft nicht mehr.']);
[$code, $antwort] = $senden('/system/umwandlung/pruefen');
pruefe('Prüfen reiht die Aufgabe mit Vorrang ein', [$code, (string) $database->scalar(
    'SELECT body FROM command WHERE id = ?', [(int) ($antwort['auftrag'] ?? 0)])], [200, '{"pruefen":true}']);
pruefe('Ohne Merkmal geht nichts', abruf('POST', '/system/umwandlung/pruefen', $dose,
    ['Content-Type: application/json'], '{}')['code'], 403);

$eintrag = abruf('GET', '/eintrag/' . $a['eintrag'], $dose)['text'];
pruefe('Der Eintrag nennt die Umwandlung', (bool) preg_match('~<dt>Dolby Vision</dt>\s*<dd>Aus Profil 5 nach HDR10 '
    . 'umgewandelt am ' . date('d\.m\.Y') . '\.~', $eintrag), true);
$wartend = abruf('GET', '/eintrag/' . $alt5['eintrag'], $dose)['text'];
pruefe('Ein wartender seinen Platz', str_contains($wartend,
    'Profil 5; wartet auf die Umwandlung nach HDR10 (Platz'), true);
pruefe('Die Zeile darüber nennt Dolby Vision 5', str_contains($wartend, 'Dolby Vision 5'), true);

$database->execute("UPDATE umwandlung SET status = 'fehler' WHERE id = ?", [$haengtId]);

// Ein- und ausschalten unter Einstellungen, Umwandlung (bis 0.8.38 Allgemein).
$config->saveSetting(Umwandlung::SCHALTER, '0');
$database->execute("DELETE FROM command WHERE name = 'ConvertVideos'");
pruefe('Die Systemseite sagt, dass sie aus ist', str_contains(abruf('GET', '/system', $dose)['text'],
    '<span class="chip">ausgeschaltet</span>'), true);
pruefe('Die Einstellungen haben den Schalter, hier aus', (bool) preg_match('~name="umwandlung_aktiv" value="1"\s*>~',
    abruf('GET', '/einstellungen/umwandlung', $dose)['text']), true);

$speichern = static function (array $felder) use ($dose): int {
    return abruf('POST', '/einstellungen/umwandlung', $dose, [],
        http_build_query(['_token' => merkmal($dose)] + $felder))['code'];
};
$angestossen = static fn (): int => (int) $database->scalar(
    "SELECT COUNT(*) FROM command WHERE name = 'ConvertVideos' AND status = 'queued'");

$code = $speichern(['umwandlung_aktiv' => '1']);
$config->neuLaden();
pruefe('Eingeschaltet wird gespeichert und gleich angestoßen', [$code, $config->setting(Umwandlung::SCHALTER),
    $angestossen()], [302, '1', 1]);
$database->execute("DELETE FROM command WHERE name = 'ConvertVideos'");
$speichern(['umwandlung_aktiv' => '1']);
pruefe('Bleibt sie an, wird nichts erneut angestoßen', $angestossen(), 0);
$speichern([]);
$config->neuLaden();
pruefe('Ausgeschaltet wird gespeichert', [$config->setting(Umwandlung::SCHALTER), $angestossen()], ['0', 0]);

// Seit 0.8.39 speichert jeder Reiter nur seine eigenen Schalter. Vorher stand
// alles auf einem Formular; jetzt darf Allgemein die Umwandlung nicht mehr
// abschalten, nur weil ihr Schalter dort nicht steht.
$speichern(['umwandlung_aktiv' => '1', 'spuren_aufraeumen' => '1']);
$database->execute("DELETE FROM command WHERE name = 'ConvertVideos'");
$allgemein = abruf('POST', '/einstellungen/allgemein', $dose, [],
    http_build_query(['_token' => merkmal($dose), 'instance_name' => 'Foyer', 'rss_sync_enabled' => '1']));
$config->neuLaden();
pruefe('Allgemein speichern lässt beide Schalter an', [$allgemein['code'], $config->setting(Umwandlung::SCHALTER),
    $config->setting(Umwandlung::SPUREN_SCHALTER), $angestossen()], [302, '1', '1', 0]);
pruefe('Allgemein zeigt die Schalter nicht mehr', (bool) preg_match('~name="(umwandlung_aktiv|spuren_aufraeumen)"~',
    abruf('GET', '/einstellungen/allgemein', $dose)['text']), false);
$umwandlungSeite = abruf('GET', '/einstellungen/umwandlung', $dose)['text'];
pruefe('Der Reiter Umwandlung hat ffprobe und beide Schalter', [
    str_contains($umwandlungSeite, 'name="ffprobe_path"'),
    (bool) preg_match('~name="umwandlung_aktiv" value="1"\s*checked~', $umwandlungSeite),
    (bool) preg_match('~name="spuren_aufraeumen" value="1"\s*checked~', $umwandlungSeite),
    str_contains($umwandlungSeite, 'Das Original bleibt bei beiden ' . Umwandlung::AUFBEWAHREN_TAGE . ' Tage liegen.'),
], [true, true, true, true]);
$speichern([]);
$config->neuLaden();
$database->execute("DELETE FROM command WHERE name = 'ConvertVideos'");
pruefe('Und Umwandlung speichern schaltet beide aus', [$config->setting(Umwandlung::SCHALTER),
    $config->setting(Umwandlung::SPUREN_SCHALTER)], ['0', '0']);

// Migration 046: wo schon umgewandelt wird, bleibt es eingeschaltet.
$migration = (string) file_get_contents($root . '/db/migrations/046_umwandlung_schalter.sql');
$config->loeschen(Umwandlung::SCHALTER);
$database->execute($migration);
$config->neuLaden();
pruefe('Mit Aufträgen schaltet Migration 046 die Umwandlung ein', $config->setting(Umwandlung::SCHALTER), '1');
$config->loeschen(Umwandlung::SCHALTER);
$database->execute('DELETE FROM umwandlung');
$database->execute($migration);
$config->neuLaden();
pruefe('Ohne Aufträge bleibt sie aus', $config->setting(Umwandlung::SCHALTER), null);

// --- Spuren entfernen ---------------------------------------------------------

echo "\nSPUREN\n";

/**
 * Die ffprobe-Antwort zu einem Remux mit vielen Sprachen: Bild, Ton und
 * Untertitel in der Reihenfolge der Listen, am Ende ein Titelbild.
 *
 * @param list<string> $ton
 * @param list<string> $untertitel
 */
function vielspurig(array $ton, array $untertitel, ?int $dv = 8, string $standard = 'eng', array $attrappe = []): string
{
    $video = ['index' => 0, 'codec_name' => 'hevc', 'codec_type' => 'video', 'profile' => 'Main 10', 'width' => 3840,
        'height' => 2160, 'pix_fmt' => 'yuv420p10le', 'r_frame_rate' => '24000/1001', 'color_space' => 'bt2020nc',
        'color_transfer' => 'smpte2084'];

    if ($dv !== null) {
        $video['side_data_list'] = [['side_data_type' => 'DOVI configuration record', 'dv_profile' => $dv,
            'rpu_present_flag' => 1, 'el_present_flag' => 0, 'bl_present_flag' => 1,
            'dv_bl_signal_compatibility_id' => $dv === 5 ? 0 : 1]];

        if ($dv === 5) {
            unset($video['color_space'], $video['color_transfer']);
        }
    }

    $spuren   = [$video];
    $erste    = true;

    foreach ($ton as $sprache) {
        $standardSpur = $sprache === $standard && $erste;
        $erste        = $erste && !$standardSpur;
        $spuren[]     = ['index' => count($spuren), 'codec_name' => 'ac3', 'codec_type' => 'audio', 'channels' => 6,
            'tags' => $sprache === '' ? [] : ['language' => $sprache], 'disposition' => ['default' => $standardSpur ? 1 : 0]];
    }

    foreach ($untertitel as $sprache) {
        $spuren[] = ['index' => count($spuren), 'codec_name' => 'hdmv_pgs_subtitle', 'codec_type' => 'subtitle',
            'tags' => ['language' => $sprache], 'disposition' => ['default' => 0, 'forced' => 0]];
    }

    $spuren[] = ['index' => count($spuren), 'codec_name' => 'mjpeg', 'codec_type' => 'video',
        'disposition' => ['attached_pic' => 1]];
    $daten    = ['streams' => $spuren, 'format' => ['duration' => '6000.000', 'bit_rate' => '65000000']];

    if ($attrappe !== []) {
        $daten['attrappe'] = $attrappe;
    }

    return (string) json_encode($daten, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}

use App\Media\Spurenwahl;

pruefe('Behalten: Sprachen des Profils und die Originalsprache', [
    Spurenwahl::behalten(['de'], 'en'), Spurenwahl::behalten(['de', 'multi'], 'de'), Spurenwahl::behalten(['de'], 'cn'),
], [['de', 'en'], ['de'], ['de', 'cn', 'zh']]);
pruefe('Ohne Originalsprache oder ohne Profilsprache nichts', [
    Spurenwahl::behalten(['de'], null), Spurenwahl::behalten(['de'], ''), Spurenwahl::behalten([], 'en'),
    Spurenwahl::behalten(['de'], 'xx'),
], [[], [], [], []]);
pruefe('Sprachkürzel wie TMDB sie nennt', array_map([Spurenwahl::class, 'kuerzel'],
    ['ger', 'deu', 'eng', 'gre', 'est', 'rum', 'per', 'und', 'mul', 'zxx', '']),
    ['de', 'de', 'en', 'el', 'et', 'ro', 'fa', null, null, null, null]);

$remux = json_decode(vielspurig(['eng', 'eng', 'spa', 'jpn', 'fre', 'ger', 'rus', ''],
    ['eng', 'eng', 'spa', 'ger', 'ara', 'ger']), true)['streams'];
$wahl  = Spurenwahl::auswahl($remux, ['de', 'en']);
pruefe('Bleiben: Bild, deutscher und englischer Ton, Ton ohne Sprache, Untertitel, Titelbild',
    $wahl, ['karten' => [0, 1, 2, 6, 8, 9, 10, 12, 14, 15], 'ton' => 4, 'untertitel' => 4, 'ton_weg' => 4,
        'untertitel_weg' => 2, 'standard' => null]);
pruefe('Fiele die Standardspur weg, wird es die deutsche',
    Spurenwahl::auswahl(json_decode(vielspurig(['spa', 'eng', 'ger'], [], standard: 'spa'), true)['streams'],
        ['de', 'en'])['standard'] ?? 'keine', 1);
pruefe('Bliebe kein Ton, bleibt aller Ton', Spurenwahl::auswahl(
    json_decode(vielspurig(['fre', 'spa'], ['fre']), true)['streams'], ['de', 'en']),
    ['karten' => [0, 1, 2, 4], 'ton' => 2, 'untertitel' => 0, 'ton_weg' => 0, 'untertitel_weg' => 1, 'standard' => null]);
pruefe('Nichts zu entfernen: nichts zu tun', [
    Spurenwahl::auswahl(json_decode(vielspurig(['ger', 'eng'], ['ger']), true)['streams'], ['de', 'en']),
    Spurenwahl::auswahl($remux, []),
], [null, null]);
pruefe('Nach den gespeicherten Angaben dieselbe Zahl', Spurenwahl::ueberzaehlig(
    $leser->auswerten(vielspurig(['eng', 'eng', 'spa', 'jpn', 'fre', 'ger', 'rus', ''],
        ['eng', 'eng', 'spa', 'ger', 'ara', 'ger']))?->alsArray() ?? [], ['de', 'en']), 6);
pruefe('Der Satz dazu', [Spurenwahl::satz(4, 2), Spurenwahl::satz(1, 0), Spurenwahl::satz(0, 1)],
    ['4 Tonspuren und 2 Untertitel', '1 Tonspur', '1 Untertitel']);

$kopie = Umwandlung::argumenteSpuren('/q/a.mkv', '/z/7.mkv', '/z/7.fortschritt', $wahl);
pruefe('Aufräumen kopiert nur, die Spuren einzeln', [str_contains($text($kopie),
    '-i /q/a.mkv -map 0:0 -map 0:1 -map 0:2 -map 0:6 -map 0:8 -map 0:9 -map 0:10 -map 0:12 -map 0:14 -map 0:15'),
    str_contains($text($kopie), '-map_chapters 0 -c copy'), str_contains($text($kopie), 'nvenc'),
    str_contains($text($kopie), '-vf'), end($kopie)], [true, true, false, false, '/z/7.mkv']);
pruefe('Die neue Standardspur wird gesetzt', str_contains($text(Umwandlung::argumenteSpuren('/q', '/z', '/f',
    ['karten' => [0, 3], 'standard' => 0])), '-map 0:3 -disposition:a:0 +default'), true);
$mitWahl = $text(Umwandlung::argumente(['nvenc_laeuft' => true], '/q/a.mkv', '/z/1.mkv', '/z/1.f', $wahl));
pruefe('Mit Aufräumen wandelt auch die Umwandlung nur diese Spuren um', [
    str_contains($mitWahl, '-map 0:0 -map 0:1 -map 0:2 -map 0:6'), (bool) preg_match('/-map 0(\s|$)/', $mitWahl)],
    [true, false]);

$vorher  = $leser->auswerten(vielspurig(['eng', 'eng', 'spa', 'jpn', 'fre', 'ger', 'rus', ''],
    ['eng', 'eng', 'spa', 'ger', 'ara', 'ger']));
pruefe('Ein passendes Ergebnis taugt', Umwandlung::mangelSpuren($vorher,
    $leser->auswerten(vielspurig(['eng', 'eng', 'ger', ''], ['eng', 'eng', 'ger', 'ger'])), $wahl), null);
pruefe('Ohne Dolby Vision nicht', Umwandlung::mangelSpuren($vorher,
    $leser->auswerten(vielspurig(['eng', 'eng', 'ger', ''], ['eng', 'eng', 'ger', 'ger'], null)), $wahl),
    'Dolby Vision ist weg statt Profil 8.');
pruefe('Mit einer Tonspur zu wenig nicht', Umwandlung::mangelSpuren($vorher,
    $leser->auswerten(vielspurig(['eng', 'ger', ''], ['eng', 'eng', 'ger', 'ger'])), $wahl), '3 Tonspuren statt 4.');

// Vormerken: Profil auf Deutsch, Filme auf Englisch.
$database->execute('DELETE FROM umwandlung');
$profilSprachen = $database->scalar('SELECT languages FROM quality_profile WHERE id = ?', [$profil]);
$database->execute("UPDATE quality_profile SET languages = 'de' WHERE id = ?", [$profil]);
register_shutdown_function(static fn () => $database->execute('UPDATE quality_profile SET languages = ? WHERE id = ?',
    [$profilSprachen, $profil]));
$config->saveSetting(Umwandlung::SCHALTER, '0');
$config->saveSetting(Umwandlung::SPUREN_SCHALTER, '1');
// Die Reserve fuer Downloads hat die Testmaschine nicht.
$config->saveSetting('umwandlung_reserve_gb', '0');
register_shutdown_function(static function () use ($config): void {
    $config->loeschen(Umwandlung::SPUREN_SCHALTER);
    $config->loeschen('umwandlung_reserve_gb');
});

/** Auftraege zu Dateien anderer Teile dieses Tests bleiben aussen vor. */
$nurDiese = static function (array $filme) use ($database): void {
    $dateien = implode(',', array_map(static fn (array $f): int => (int) $f['datei'], $filme));
    $database->execute("UPDATE umwandlung SET status = 'abgebrochen' WHERE status = 'wartet' AND file_id NOT IN ($dateien)");
};

$original = static function (array $film, ?string $sprache) use ($database): array {
    $database->update('media_item', ['original_language' => $sprache], 'id = ?', [$film['eintrag']]);

    return $film;
};
$voll     = $original($film('Viele Sprachen', vielspurig(['eng', 'eng', 'spa', 'jpn', 'fre', 'ger', 'rus', ''],
    ['eng', 'eng', 'spa', 'ger', 'ara', 'ger'])), 'en');
$schlank  = $original($film('Nur zwei Sprachen', vielspurig(['ger', 'eng'], ['ger'])), 'en');
$unbekannt = $original($film('Ohne Originalsprache', vielspurig(['eng', 'spa', 'ger'], [])), null);
$mp4      = $original($film('Als MP4', vielspurig(['eng', 'spa', 'ger'], []), 'mp4'), 'en');
$alt      = $original($film('Alter Bestand', vielspurig(['eng', 'fre', 'ger'], [])), 'en');
$database->execute('UPDATE media_file SET added_at = NOW() - INTERVAL 30 DAY WHERE id = ?', [$alt['datei']]);

$spurAuftrag = static fn (int $datei): ?array => $database->one(
    "SELECT * FROM umwandlung WHERE file_id = ? AND art = 'spuren'", [$datei]);
$umwandlung->vormerkenSpuren();
$nurDiese([$voll, $schlank, $unbekannt, $mp4, $alt]);
pruefe('Zwei Dateien zum Aufräumen vorgemerkt', (int) $database->scalar(
    "SELECT COUNT(*) FROM umwandlung WHERE art = 'spuren' AND status = 'wartet'"), 2);
pruefe('Ein zweites Mal nicht noch einmal', $umwandlung->vormerkenSpuren(), 0);
pruefe('Ohne Überzähliges, ohne Originalsprache und als MP4 nicht', [$spurAuftrag($schlank['datei']),
    $spurAuftrag($unbekannt['datei']), $spurAuftrag($mp4['datei'])], [null, null, null]);
pruefe('Frisch importiert hat Vorrang, der Bestand nicht', [(int) $spurAuftrag($voll['datei'])['vorrang'],
    (int) $spurAuftrag($alt['datei'])['vorrang']], [1, 0]);

$naechster = new ReflectionMethod(Umwandlung::class, 'naechster');
pruefe('Der Läufer nimmt den frischen zuerst, auch wenn er später kam',
    (int) ($naechster->invoke($umwandlung, true)['file_id'] ?? 0), $voll['datei']);
$database->execute("UPDATE umwandlung SET status = 'wartet', versuche = 0 WHERE status = 'laeuft'");

$meldung = $aufgabe();
pruefe('Die Aufgabe startet den Läufer, Dolby Vision aus', $meldung, 'Umwandlung gestartet für 2 Dateien.');
pruefe('Die Datei wird aufgeräumt', $warte($voll['datei'], ['fertig', 'fehler', 'tausch']), 'fertig');
pruefe('Danach endet der Läufer', $ruhe(), true);

$fertig = $spurAuftrag($voll['datei']);
$neu    = $leser->lies($voll['pfad']);
pruefe('Vier Tonspuren und vier Untertitel bleiben, Dolby Vision 8 auch', [count($neu?->tonspuren ?? []),
    count($neu?->untertitelspuren ?? []), $neu?->dolbyVision], [4, 4, 8]);
pruefe('Der Auftrag sagt, was wegkam, und kopiert', [$fertig['entfernt'], $fertig['encoder']],
    ['4 Tonspuren und 2 Untertitel', 'kopie']);
pruefe('Das Original liegt beiseite, die Datei weiß Bescheid', [is_file((string) $fertig['original']),
    count(json_decode((string) $database->scalar('SELECT media_info FROM media_file WHERE id = ?',
        [$voll['datei']]), true)['tonspuren'] ?? [])], [true, 4]);
pruefe('Das Protokoll nennt es', (int) $database->scalar(
    "SELECT COUNT(*) FROM app_log WHERE message LIKE 'Aufgeräumt: %ohne 4 Tonspuren und 2 Untertitel%'") >= 1, true);
pruefe('Der Bestand kommt auch dran', $warte($alt['datei'], ['fertig', 'fehler', 'tausch']), 'fertig');
pruefe('Ein zweites Vormerken findet nichts mehr', $umwandlung->vormerkenSpuren(), 0);

// Geht das Umwandeln nicht, wird trotzdem aufgeräumt.
$verhalten(['placebo' => false]);
$umwandlung->pruefung(true);
$dritter = $original($film('Ohne Vulkan', vielspurig(['eng', 'ita', 'ger'], ['ita'])), 'en');
pruefe('Vorgemerkt', $umwandlung->vormerkenSpuren(), 1);
$nurDiese([$dritter]);
$umwandlung->arbeite();
pruefe('Ohne libplacebo trotzdem aufgeräumt', (string) ($spurAuftrag($dritter['datei'])['status'] ?? ''), 'fertig');
$verhalten([]);
$umwandlung->pruefung(true);

// Beides an: die Umwandlung räumt gleich mit auf.
$config->saveSetting(Umwandlung::SCHALTER, '1');
$beides = $original($film('Profil fünf mit Sprachen', vielspurig(['eng', 'spa', 'ger'], ['spa', 'ger'], 5)), 'en');
$umwandlung->vormerken();
$nurDiese([$beides]);
pruefe('Vorgemerkt wird nur die Umwandlung', [(int) $database->scalar(
    "SELECT COUNT(*) FROM umwandlung WHERE status = 'wartet' AND art = 'dv5'"), $umwandlung->vormerkenSpuren()], [1, 0]);
$umwandlung->arbeite();
$umgewandelt = $database->one("SELECT * FROM umwandlung WHERE file_id = ? AND art = 'dv5'", [$beides['datei']]);
$neu         = $leser->lies($beides['pfad']);
pruefe('Umgewandelt und aufgeräumt in einem Durchgang', [(string) ($umgewandelt['status'] ?? ''),
    $umgewandelt['entfernt'] ?? null, $neu?->dolbyVision, count($neu?->tonspuren ?? []),
    count($neu?->untertitelspuren ?? [])], ['fertig', '1 Tonspur und 1 Untertitel', null, 2, 1]);
$config->saveSetting(Umwandlung::SCHALTER, '0');

// Oberfläche
$seite = abruf('GET', '/system', $dose)['text'];
pruefe('Die Systemseite nennt das Aufräumen', str_contains($seite, 'Aufgeräumt, ohne 4 Tonspuren und 2 Untertitel,'),
    true);
$database->insert('umwandlung', ['file_id' => $schlank['datei'], 'item_id' => $schlank['eintrag'], 'art' => 'spuren']);
$seite = abruf('GET', '/system', $dose)['text'];
pruefe('Ein wartender mit eigenem Knopf', [str_contains($seite, 'Wartet aufs Aufräumen'),
    str_contains($seite, '>Nicht aufräumen</button>')], [true, true]);
$database->execute("DELETE FROM umwandlung WHERE file_id = ? AND status = 'wartet'", [$schlank['datei']]);
$eintrag = abruf('GET', '/eintrag/' . $voll['eintrag'], $dose)['text'];
pruefe('Der Eintrag nennt, was wegkam', (bool) preg_match('~<dt>Spuren</dt>\s*<dd>Am ' . date('d\.m\.Y')
    . ' entfernt: 4 Tonspuren und 2 Untertitel\.~', $eintrag), true);
pruefe('Und nicht als Dolby Vision', str_contains($eintrag, '<dt>Dolby Vision</dt>'), false);
pruefe('Die Einstellungen haben den Schalter, hier an', (bool) preg_match('~name="spuren_aufraeumen" value="1"\s*checked~',
    abruf('GET', '/einstellungen/umwandlung', $dose)['text']), true);

$speichern([]);
$config->neuLaden();
$database->execute("DELETE FROM command WHERE name = 'ConvertVideos'");
pruefe('Ausgeschaltet wird gespeichert', $config->setting(Umwandlung::SPUREN_SCHALTER), '0');
$code = $speichern(['spuren_aufraeumen' => '1']);
$config->neuLaden();
pruefe('Eingeschaltet wird gespeichert und gleich angestoßen', [$code, $config->setting(Umwandlung::SPUREN_SCHALTER),
    $angestossen()], [302, '1', 1]);
pruefe('Migration 047 hat die Spalten', array_map(static fn (string $spalte): int => (int) $database->scalar(
    "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'umwandlung'
        AND column_name = ?", [$spalte]), ['art', 'vorrang', 'entfernt']), [1, 1, 1]);

printf("\n%d bestanden, %d gescheitert\n", $bestanden, $gescheitert);
exit($gescheitert === 0 ? 0 : 1);
