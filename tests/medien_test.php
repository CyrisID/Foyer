<?php

declare(strict_types=1);

/**
 * Auflösung und Sprache: aus der Datei statt aus dem Namen.
 *
 * Der Anlass: Dateinamen lügen. Eine Datei heisst «1080p» und ist eine
 * hochskalierte DVD, oder sie heisst «Film (2024).mkv» und sagt gar nichts.
 *
 * Aufruf: php tests/medien_test.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Domain\Quality;
use App\Media\MediaInfo;
use App\Media\MediaInfoReader;
use App\Parser\Sprache;

$bestanden   = 0;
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

// --- 1  Auswertung der ffprobe-Antwort --------------------------------------

echo "\n== 1  Was ffprobe sagt\n";

$leser = new MediaInfoReader(new App\Media\Ffprobe(__DIR__ . '/..'));

$antwort = json_encode([
    'streams' => [
        // Ein eingebettetes Poster ist auch eine Videospur und wuerde ohne
        // Ausnahme als Aufloesung des Films gelten.
        ['codec_type' => 'video', 'codec_name' => 'mjpeg', 'width' => 600, 'height' => 900],
        ['codec_type' => 'video', 'codec_name' => 'hevc', 'width' => 3840, 'height' => 2160],
        ['codec_type' => 'audio', 'codec_name' => 'eac3', 'channels' => 6,
         'tags' => ['language' => 'ger']],
        ['codec_type' => 'audio', 'codec_name' => 'aac', 'channels' => 2,
         'tags' => ['language' => 'eng']],
        ['codec_type' => 'subtitle', 'tags' => ['language' => 'ger']],
    ],
    'format' => ['duration' => '9960.5', 'bit_rate' => '25000000'],
]);

$info = $leser->auswerten((string) $antwort);

pruefe('Die echte Videospur wird genommen, nicht das Poster', $info?->hoehe, 2160);
pruefe('Codec', $info?->videoCodec, 'hevc');
pruefe('Laufzeit gerundet', $info?->laufzeitSekunden, 9961);
pruefe('Beide Tonspuren', count($info?->tonspuren ?? []), 2);
pruefe('Sprachen dreibuchstabig umgesetzt', $info?->sprachen(), ['de', 'en']);
pruefe('Deutsch dabei', in_array('de', $info?->sprachen() ?? [], true), true);
pruefe('Französisch nicht', in_array('fr', $info?->sprachen() ?? [], true), false);
pruefe('Untertitel erkannt', $info?->untertitel, ['de']);

pruefe('Warnungen vor dem JSON stören nicht',
    $leser->auswerten("Warnung: irgendwas\n" . $antwort)?->hoehe, 2160);
pruefe('Unbrauchbare Ausgabe ergibt nichts', $leser->auswerten('kaputt'), null);
pruefe('Unbekannte Sprache wird übergangen',
    $leser->auswerten((string) json_encode(['streams' => [
        ['codec_type' => 'audio', 'tags' => ['language' => 'und']],
    ]]))?->sprachen(), []);

// --- 2  Auflösung normieren -------------------------------------------------

echo "\n== 2  Auflösung\n";

$mitMassen = static fn (int $b, int $h): ?int => (new MediaInfo($b, $h, null, null))->normierteHoehe();

pruefe('3840x2160 ist 2160p', $mitMassen(3840, 2160), 2160);
pruefe('1920x1080 ist 1080p', $mitMassen(1920, 1080), 1080);
pruefe('1280x720 ist 720p', $mitMassen(1280, 720), 720);
pruefe('720x576 ist 576p', $mitMassen(720, 576), 576);

// Breitbild: ein 4K-Film ist oft nur 1600 Zeilen hoch. Nach der Höhe allein
// wäre er schlechter als 1080p, was offensichtlich falsch ist.
pruefe('Breitbild 3840x1600 gilt als 2160p', $mitMassen(3840, 1600), 2160);
pruefe('Breitbild 1920x800 gilt als 1080p', $mitMassen(1920, 800), 1080);

pruefe('Ohne Masse kein Ergebnis', (new MediaInfo(null, null, null, null))->normierteHoehe(), null);

// --- 3  Qualität berichtigen ------------------------------------------------

echo "\n== 3  Qualität berichtigen\n";

pruefe('Unbekannt wird zu WEBDL in der echten Auflösung',
    Quality::mitAufloesung(Quality::Unknown, 2160), Quality::Webdl2160p);
pruefe('WEBDL-1080p wird zu WEBDL-2160p',
    Quality::mitAufloesung(Quality::Webdl1080p, 2160), Quality::Webdl2160p);
pruefe('Bluray behält seine Quelle',
    Quality::mitAufloesung(Quality::Bluray1080p, 2160), Quality::Bluray2160p);
pruefe('Remux ebenso',
    Quality::mitAufloesung(Quality::Remux1080p, 2160), Quality::Remux2160p);

// Eine DVD bleibt eine DVD, auch wenn die Datei hochskaliert 1080 Zeilen hat.
pruefe('DVD bleibt DVD', Quality::mitAufloesung(Quality::Dvd, 1080), Quality::Dvd);
pruefe('SDTV bleibt SDTV', Quality::mitAufloesung(Quality::Sdtv, 2160), Quality::Sdtv);

pruefe('Auch nach unten wird berichtigt',
    Quality::mitAufloesung(Quality::Webdl2160p, 1080), Quality::Webdl1080p);

// --- 4  Sprache aus dem Release-Namen ---------------------------------------

echo "\n== 4  Sprache aus dem Namen\n";

$sprachen = static fn (string $t): array => Sprache::ausNamen($t)['sprachen'];

pruefe('GERMAN heisst deutsch',
    $sprachen('Der.Hut.des.Kapitaens.2001.GERMAN.1080p.BluRay-XYZ'), ['de']);
pruefe('German DL heisst deutsch und original',
    $sprachen('A-Crew.2010.German.DL.2160p.UHD.BluRay.x265-GRP'), ['de', 'en']);

// Die Falle: WEB-DL enthält dieselben zwei Buchstaben. Ohne Lookbehind gälte
// jedes WEB-DL-Release als deutsch und der ganze Filter wäre wertlos.
pruefe('WEB-DL allein ist nicht deutsch',
    $sprachen('Dorn.Part.Two.2024.2160p.WEB-DL.DDP5.1-GRP'), []);
pruefe('Und wird als ungeklärt gekennzeichnet',
    Sprache::ausNamen('Dorn.Part.Two.2024.2160p.WEB-DL-GRP')['geraten'], true);
pruefe('German.DL zusammen mit WEB-DL wird erkannt',
    $sprachen('Film.2024.German.DL.1080p.WEB-DL.x264-GRP'), ['de', 'en']);

// Dieselbe Falle mit Punkt, Leerzeichen oder Unterstrich statt Bindestrich.
// Bis 0.8.10 galten diese Releases als deutsch und englisch und kamen durch
// «Deutsch zwingend» — englische Fassungen, erst nach dem Download erkannt.
pruefe('WEB.DL ist nicht deutsch', $sprachen('The.Movie.2023.2160p.WEB.DL.DDP5.1.H.265-GRP'), []);
pruefe('WEB DL ebenso wenig', $sprachen('The Movie 2023 2160p WEB DL x265-GRP'), []);
pruefe('WEB_DL ebenso wenig', $sprachen('The_Movie_2023_1080p_WEB_DL_x264-GRP'), []);
pruefe('German.DL neben WEB.DL bleibt deutsch und original',
    $sprachen('Film.2024.German.DL.1080p.WEB.DL.x264-GRP'), ['de', 'en']);

// «German.Subbed» heisst deutsche Untertitel zum Originalton.
pruefe('German.Subbed ist keine deutsche Tonspur',
    $sprachen('The.Movie.2023.German.Subbed.1080p.WEB.H264-GRP'), []);
pruefe('GERMAN.SUB ebenso wenig', $sprachen('The.Movie.2023.GERMAN.SUB.720p.HDTV-GRP'), []);
pruefe('German.Dubbed bleibt deutsch', $sprachen('Film.2023.German.Dubbed.1080p.BluRay-GRP'), ['de']);

pruefe('MULTi wird erkannt', $sprachen('Some.Movie.2024.MULTi.2160p-GRP'), ['multi']);
pruefe('FRENCH wird erkannt', $sprachen('Film.2024.FRENCH.1080p-GRP'), ['fr']);

// Frueher stand hier «ohne Angabe wird Englisch angenommen». Die Annahme war
// bequem und falsch: sie behauptete etwas, was niemand geprueft hat, und ein
// Filter, der darauf ablehnt, wirft deutsche Releases weg, die bloss nichts im
// Namen tragen.
pruefe('Ohne Angabe wird nichts behauptet',
    Sprache::ausNamen('Movie.2024.1080p.BluRay-GRP'), ['sprachen' => [], 'geraten' => true]);

// --- 5  Passt die Sprache? --------------------------------------------------

echo "\n== 5  Abgleich mit dem Wunsch\n";

pruefe('Deutsch gewünscht, deutsch vorhanden', Sprache::passt(['de', 'en'], ['de']), true);
pruefe('Deutsch gewünscht, nur englisch', Sprache::passt(['en'], ['de']), false);
pruefe('Ohne Wunsch passt alles', Sprache::passt(['fr'], []), true);

// Ein Multi-Release enthält in aller Regel auch die gesuchte Sprache. Es
// abzulehnen wäre strenger als hilfreich.
pruefe('MULTi gilt als Treffer', Sprache::passt(['multi'], ['de']), true);

pruefe('Groß- und Kleinschreibung egal', Sprache::passt(['DE'], ['de']), true);
pruefe('Aus Eingabe wird eine saubere Liste',
    Sprache::ausEingabe(' DE , Deutsch ,en '), ['de', 'deutsch', 'en']);
pruefe('Leere Eingabe ergibt nichts', Sprache::ausEingabe(''), []);
pruefe('Der Name wird ausgeschrieben', Sprache::name('de'), 'Deutsch');

// --- 6  Was seit 0.32 zusaetzlich aus der Datei kommt ------------------------

echo "\n== 6  Tonformat, Kanalaufbau, Bitrate\n";

// Nicht der Codecname, sondern der Name, unter dem das Format verkauft wird.
pruefe('eac3 heisst Dolby Digital Plus',
    MediaInfo::tonName(['codec' => 'eac3', 'kanaele' => 6]), 'Dolby Digital Plus');
pruefe('ac3 heisst Dolby Digital',
    MediaInfo::tonName(['codec' => 'ac3', 'kanaele' => 6]), 'Dolby Digital');
pruefe('truehd heisst Dolby TrueHD',
    MediaInfo::tonName(['codec' => 'truehd', 'kanaele' => 8]), 'Dolby TrueHD');
pruefe('dts mit MA-Profil heisst DTS-HD MA',
    MediaInfo::tonName(['codec' => 'dts', 'profil' => 'DTS-HD MA', 'kanaele' => 8]), 'DTS-HD MA');
pruefe('dts ohne Profil bleibt DTS',
    MediaInfo::tonName(['codec' => 'dts', 'kanaele' => 6]), 'DTS');
pruefe('pcm in jeder Spielart heisst PCM',
    MediaInfo::tonName(['codec' => 'pcm_s24le', 'kanaele' => 2]), 'PCM');

// Atmos meldet ffprobe nicht; der Spurtitel ist die einzige Quelle. Er ist
// aber eine Behauptung: eine Stereospur kann kein Atmos tragen, und ohne
// diese Sperre stuende in der Liste «Dolby Digital Atmos Stereo».
pruefe('Atmos aus dem Spurtitel, wo es moeglich ist',
    MediaInfo::tonName(['codec' => 'truehd', 'kanaele' => 8, 'titel' => 'English TrueHD Atmos 7.1']),
    'Dolby TrueHD Atmos');
pruefe('Aber nicht bei zwei Kanaelen',
    MediaInfo::tonName(['codec' => 'ac3', 'kanaele' => 2, 'titel' => 'English Atmos']),
    'Dolby Digital');
pruefe('Und nicht bei einem Codec, der es nicht kann',
    MediaInfo::tonName(['codec' => 'aac', 'kanaele' => 6, 'titel' => 'Atmos']), 'AAC');

pruefe('Sechs Kanaele sind 5.1', MediaInfo::kanalName(['kanaele' => 6]), '5.1');
pruefe('Acht sind 7.1', MediaInfo::kanalName(['kanaele' => 8]), '7.1');
pruefe('Zwei sind Stereo', MediaInfo::kanalName(['kanaele' => 2]), 'Stereo');
// ffprobe haengt die Anordnung an; fuer die Anzeige ist sie belanglos.
pruefe('Die Anordnung wird abgeschnitten',
    MediaInfo::kanalName(['kanaele' => 6, 'aufbau' => '5.1(side)']), '5.1');
pruefe('Ohne Angabe gibt es keine', MediaInfo::kanalName([]), null);

pruefe('Eine ganze Zeile',
    MediaInfo::tonZeile(['sprache' => 'de', 'codec' => 'eac3', 'kanaele' => 6, 'bitrate' => 448000]),
    'Deutsch · Dolby Digital Plus 5.1 · 448 kbit/s');
pruefe('Ohne Sprachangabe wird das gesagt',
    MediaInfo::tonZeile(['codec' => 'ac3', 'kanaele' => 2]),
    'ohne Sprachangabe · Dolby Digital Stereo');

echo "\n== 7  Aus einer echten Datei\n";

$probe = sys_get_temp_dir() . '/foyer-tonprobe.mkv';
@unlink($probe);
exec(sprintf(
    'ffmpeg -y -loglevel error -f lavfi -i testsrc=size=720x576:rate=25:duration=1 '
    . '-f lavfi -i "sine=frequency=440:duration=1" -f lavfi -i "sine=frequency=880:duration=1" '
    . '-map 0:v -map 1:a -map 2:a -c:v libx264 -c:a:0 eac3 -ac:a:0 6 -c:a:1 ac3 -ac:a:1 2 '
    . '-metadata:s:a:0 language=ger -metadata:s:a:1 language=eng %s 2>/dev/null',
    escapeshellarg($probe)
), $egal, $rc);

if ($rc !== 0 || !is_file($probe)) {
    echo "  ffmpeg fehlt, Abschnitt uebersprungen\n";
} else {
    $werkzeug = new \App\Media\Ffprobe(dirname(__DIR__), '');
    $gelesen  = $werkzeug->pfad() === null ? null : (new \App\Media\MediaInfoReader($werkzeug))->lies($probe);

    if ($gelesen === null) {
        echo "  ffprobe fehlt, Abschnitt uebersprungen\n";
    } else {
        pruefe('Bildrate wird gelesen', $gelesen->bildrate, 25.0);
        pruefe('Farbraum auch', $gelesen->farbraum !== null, true);
        pruefe('Kein HDR in einer SD-Datei', $gelesen->hdr, null);
        pruefe('Beide Tonspuren kommen an', count($gelesen->tonspuren), 2);
        pruefe('Mit Kanalzahl', (int) $gelesen->tonspuren[0]['kanaele'], 6);
        pruefe('Mit eigener Bitrate', ($gelesen->tonspuren[0]['bitrate'] ?? 0) > 0, true);
        pruefe('Die erste Spur ist deutsch',
            MediaInfo::tonZeile($gelesen->tonspuren[0]),
            'Deutsch · Dolby Digital Plus 5.1 · '
                . round((int) $gelesen->tonspuren[0]['bitrate'] / 1000) . ' kbit/s');

        // Rundlauf durch die Datenbank: gespeichert wird als JSON.
        $zurueck = MediaInfo::ausArray($gelesen->alsArray());
        pruefe('Speichern und Zurücklesen ändert nichts',
            [$zurueck->bildrate, $zurueck->videoProfil, count($zurueck->tonspuren)],
            [$gelesen->bildrate, $gelesen->videoProfil, count($gelesen->tonspuren)]);
    }

    @unlink($probe);
}

echo "\n== 8  Wen «Medienangaben auffrischen» anfasst\n";

// Der Leserstand steht in jedem gespeicherten Satz. Daran entscheidet die
// Aufgabe, wen sie neu liest — nicht an einem einzelnen Feld, das beim
// naechsten Ausbau stillschweigend falsch waere.
$abgelegt = MediaInfo::ausArray([])->alsArray();
pruefe('Der Leserstand wird mitgespeichert',
    ($abgelegt['leser'] ?? null), MediaInfo::LESERSTAND);

$einstellungen = require dirname(__DIR__) . '/config/config.php';
$db = new \App\Core\Database($einstellungen['db']);

// Nur Saetze mit Angaben: Dateien ganz ohne media_info greift die Aufgabe
// ohnehin immer auf, und wie viele davon gerade herumliegen, haengt daran,
// welcher Test zuletzt lief. Geprueft wird hier der Leserstand, nicht der
// Zufall des Bestands.
$offen = static fn (): int => (int) $db->scalar(
    "SELECT COUNT(*) FROM media_file
      WHERE media_info IS NOT NULL
        AND COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(media_info, '$.leser')) AS UNSIGNED), 0) < ?",
    [MediaInfo::LESERSTAND]
);

$gesamt = (int) $db->scalar('SELECT COUNT(*) FROM media_file WHERE media_info IS NOT NULL');

if ($gesamt === 0) {
    echo "  Kein Bestand vorhanden, Abschnitt uebersprungen\n";
} else {
    // Frisch eingelesen heisst: nichts zu tun.
    $db->execute("UPDATE media_file SET media_info = JSON_SET(media_info, '$.leser', ?)
                   WHERE media_info IS NOT NULL", [MediaInfo::LESERSTAND]);
    pruefe('Aktuelle Sätze werden übergangen', $offen(), 0);

    // Ein Satz aus der Zeit davor.
    $db->execute("UPDATE media_file SET media_info = JSON_SET(media_info, '$.leser', 1)
                   WHERE media_info IS NOT NULL");
    pruefe('Ältere Sätze werden aufgegriffen', $offen(), $gesamt);

    // Und einer, der den Stand gar nicht kennt.
    $db->execute("UPDATE media_file SET media_info = JSON_REMOVE(media_info, '$.leser')
                   WHERE media_info IS NOT NULL");
    pruefe('Sätze ohne Stand ebenso', $offen(), $gesamt);

    $db->execute("UPDATE media_file SET media_info = JSON_SET(media_info, '$.leser', ?)
                   WHERE media_info IS NOT NULL", [MediaInfo::LESERSTAND]);
}

// Gemessen, aber ohne Qualitaet: die Stufe kommt aus der gespeicherten
// Messung, ohne dass die Datei neu gelesen wird. Vorher blieben solche Dateien
// auf «Unbekannt».
$probeDatei = (int) $db->scalar('SELECT id FROM media_file ORDER BY id LIMIT 1');
$db->execute(
    "UPDATE media_file SET quality_id = 0, media_source = 'ffprobe', media_info = ? WHERE id = ?",
    [json_encode(['leser' => MediaInfo::LESERSTAND, 'breite' => 1920, 'hoehe' => 1080, 'codec' => 'h264',
        'bitrate' => 8000000, 'tonspuren' => []]), $probeDatei]
);
$probeAuftrag = $db->insert('command', ['name' => 'RefreshMediaInfo', 'status' => 'started']);
(new \App\Task\Handler\RefreshMediaInfoTask(
    $db,
    new \App\Core\Config($db, dirname(__DIR__) . '/config/config.php'),
    new \App\Core\Logger($db, 'test', false)
))->run([], new \App\Task\TaskProgress($db, $probeAuftrag));
pruefe('Gemessen, aber ohne Qualität: wird nachgetragen',
    (int) $db->scalar('SELECT quality_id FROM media_file WHERE id = ?', [$probeDatei]) > 0, true);
pruefe('Ohne die Datei neu zu lesen', (int) $db->scalar(
    "SELECT JSON_EXTRACT(media_info, '$.bitrate') FROM media_file WHERE id = ?", [$probeDatei]), 8000000);

printf("\n%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);
exit($gescheitert > 0 ? 1 : 0);
