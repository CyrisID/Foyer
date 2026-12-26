<?php
declare(strict_types=1);

spl_autoload_register(function (string $class): void {
    if (!str_starts_with($class, 'App\\')) return;
    $path = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($path)) require $path;
});
require __DIR__ . '/doubles/ReleaseText.php';

use App\Parser\ReleaseParser;
use App\Testing\ReleaseText;
use App\Domain\MediaType;

$parser = new ReleaseParser();

$cases = [
    // Serien
    'The.Exilant.S05E03.1080p.WEB-DL.DDP5.1.H.264-GrA',
    'Chronisten.S01E01.PROPER.720p.BluRay.x264-MUSTERHD',
    'Brisk.Bay.S05E01E02.1080p.BluRay.REMUX.AVC.DTS-HD.MA.5.1-DEF',
    'The.Morning.Talk.2024.03.14.1080p.WEB.h264-XYZ',
    'Damm.S02.COMPLETE.GERMAN.2160p.NF.WEBRip.x265-GRUPPE',
    'Doctor.Fox.2005.S13E01.HDTV.x264-ABC',
    'Show.Name.1x05.HDTV.XviD-GROUP',
    // Filme
    'Dorn.Part.Two.2024.2160p.UHD.BluRay.REMUX.HDR.HEVC.TrueHD.7.1-GHI',
    'Ottenhofer.2023.1080p.WEBRip.x265-PROBE',
    'The.Mantel.1999.REPACK.1080p.BluRay.x264-BEISPIEL',
    'Innenhof.2010.CAM.XviD-NOGROUP',
    'Evening.Elsewhere.All.at.Rest.2022.720p.WEB-DL.DDP5.1.H.264-PRB',
];

$width = 62;
printf("%-{$width}s  %-6s  %-32s  %-16s  %s\n", 'RELEASE', 'TYP', 'ERKANNT', 'QUALITAET', 'REV');
echo str_repeat('-', 140), "\n";

$failures = 0;

foreach ($cases as $case) {
    $result = $parser->parse($case);

    if ($result === null) {
        printf("%-{$width}s  %s\n", substr($case, 0, $width), 'NICHT ERKANNT');
        $failures++;
        continue;
    }

    $qualityName = 'n/a';
    if ($result->quality !== null) {
        $reflection = new ReflectionClass(\App\Domain\Quality::class);
        $names = array_flip($reflection->getConstants());
        $qualityName = $names[$result->quality->qualityId] ?? (string) $result->quality->qualityId;
    }

    printf(
        "%-{$width}s  %-6s  %-32s  %-16s  %d\n",
        substr($case, 0, $width),
        $result->mediaType === MediaType::Movie ? 'Film' : 'Serie',
        substr(ReleaseText::von($result), 0, 32),
        $qualityName,
        $result->quality?->revision ?? 0
    );
}

echo "\n", $failures === 0 ? "Alle Muster haben gegriffen." : "$failures Muster ohne Treffer.", "\n";

// --- Das Jahr ist die letzte Jahreszahl ------------------------------------
//
// Bis 0.8.12 war es die erste: «Space.Walker.2049.2017» wurde zu «Space
// Walker» aus dem Jahr 2049, und weder der Abgleich mit dem Bestand noch der
// Ordner-Scan fand den Film. Eine Jahreszahl, hinter der noch eine steht,
// gehoert zum Titel.
echo "\n== Titel mit einer Jahreszahl darin\n";

$jahresfaelle = [
    'Space.Walker.2049.2017.2160p.UHD.BluRay.x265-BAHNHOF' => ['Space Walker 2049', 2017],
    'Winter.Wonder.1984.2020.1080p.WEB-DL.DDP5.1.H.264-PRB'  => ['Winter Wonder 1984', 2020],
    'Desert.Rally.2000.1975.720p.BluRay.x264-GRP'              => ['Desert Rally 2000', 1975],
    '2001.A.Silent.Voyage.1968.1080p.BluRay.x264-GRP'        => ['2001 A Silent Voyage', 1968],
    '1921.2019.2160p.UHD.BluRay.x265-GRP'                    => ['1921', 2019],
    '2015.2009.1080p.BluRay.x264-GRP'                        => ['2015', 2009],
    'Space Walker 2049 (2017)'                               => ['Space Walker 2049', 2017],
    'Lena.2014.2160p.UHD.BluRay.x265-GRP'                    => ['Lena', 2014],
    'Ottenhofer.2023.1080p.WEBRip.x265-PROBE'               => ['Ottenhofer', 2023],
];

foreach ($jahresfaelle as $name => [$titel, $jahr]) {
    $r  = $parser->parse($name);
    $ok = $r !== null && $r->title === $titel && $r->year === $jahr;
    $failures += $ok ? 0 : 1;
    printf("  %-58s %s%s\n", substr($name, 0, 58), $ok ? 'ok' : 'FEHLGESCHLAGEN',
        $ok ? '' : sprintf('  (%s, %s)', $r?->title, $r?->year));
}

// --- Folgen, Staffeln und Sendedatum ----------------------------------------
//
// Ein Bindestrich zwischen zwei Folgen heißt «bis»: E01-E03 sind drei
// Folgen, nicht zwei. «Staffel 2» ist so gut wie S02, ein Sendedatum darf
// auch deutsch geschrieben sein, und ein Dateiname ohne Serientitel bleibt
// trotzdem eine Folge.
echo "\n== Folgen, Staffeln und Sendedatum\n";

$folgenfaelle = [
    'Serie.S01E01-E03.German.DL.1080p.WEB.h264-GRP'       => ['Serie', 1, [1, 2, 3], false, null],
    'Serie.S01E05-06.German.DL.1080p.WEB.h264-GRP'        => ['Serie', 1, [5, 6], false, null],
    'Serie.S02E04E05.German.DL.720p.WEB.h264-GRP'         => ['Serie', 2, [4, 5], false, null],
    'Serie - S02E21 - 94 Treffen - 720p'                  => ['Serie', 2, [21], false, null],
    'Serie.Staffel.2.German.DL.1080p.WEB.h264-GRP'        => ['Serie', 2, [], true, null],
    'Serie.S03.German.DL.2160p.WEB.h265-GRP'              => ['Serie', 3, [], true, null],
    'Serie.1x05.German.HDTV.x264-GRP'                     => ['Serie', 1, [5], false, null],
    'Abendjournal.14.03.2024.German.720p.WEB.h264-GRP'      => ['Abendjournal', null, [], false, '2024-03-14'],
    'Die.Show.2024.03.14.German.1080p.WEB.h264-GRP'       => ['Die Show', null, [], false, '2024-03-14'],
    'S01E05'                                              => ['', 1, [5], false, null],
    'gruppe-the.odd.sock.theory.s04e24.1080p.rp'         => ['the odd sock theory', 4, [24], false, null],
];

foreach ($folgenfaelle as $name => [$titel, $staffel, $folgen, $ganz, $datum]) {
    $r  = $parser->parse($name);
    $ok = $r !== null && $r->mediaType === MediaType::Series && $r->title === $titel
        && $r->seasonNumber === $staffel && $r->episodeNumbers === $folgen
        && $r->fullSeason === $ganz && $r->airDate === $datum;
    $failures += $ok ? 0 : 1;
    printf("  %-58s %s%s\n", substr($name, 0, 58), $ok ? 'ok' : 'FEHLGESCHLAGEN',
        $ok ? '' : '  (' . ReleaseText::von($r) . ')');
}

// --- Filmtitel ohne Sprach- und Fassungsangaben ------------------------------
//
// Ohne Jahr endet der Titel vor «German.DL», mit Jahr fallen davor nur
// Fassungen weg. «The Quiet German» behält sein German.
echo "\n== Filmtitel ohne Sprach- und Fassungsangaben\n";

$filmfaelle = [
    'Cabs.2.German.DL.720p.BluRay.x264-GRP'                => ['Cabs 2', null],
    'Film.EXTENDED.2011.German.DL.1080p.BluRay.x264-GRP'   => ['Film', 2011],
    'The.Quiet.German.2006.German.DL.720p.BluRay.x264-GRP'  => ['The Quiet German', 2006],
    'Little.Max.German.DL.1080p.BluRay.x264-GRP'              => ['Little Max', null],
    'Uncut.Stones.2019.German.DL.1080p.WEB.h264-GRP'         => ['Uncut Stones', 2019],
    'pqr-briefe.an.klara.1080p'                            => ['briefe an klara', null],
];

foreach ($filmfaelle as $name => [$titel, $jahr]) {
    $r  = $parser->parse($name);
    $ok = $r !== null && $r->mediaType === MediaType::Movie && $r->title === $titel && $r->year === $jahr;
    $failures += $ok ? 0 : 1;
    printf("  %-58s %s%s\n", substr($name, 0, 58), $ok ? 'ok' : 'FEHLGESCHLAGEN',
        $ok ? '' : sprintf('  (%s, %s)', $r?->title, $r?->year));
}

// --- Gruppen ----------------------------------------------------------------
//
// Angehängte Vermerke von Indexern sind keine Gruppe, Gruppen mit Bindestrich
// oder Punkten bleiben ganz.
echo "\n== Gruppen\n";

$gruppenfaelle = [
    'Serie.S03E05.German.DD51.DL.1080p.AmazonHD.x264-TVX-r2'          => 'TVX',
    'Serie.S09E21.GERMAN.DUBBED.DL.1080p.BluRay.x264-TVY-Obfuscated'  => 'TVY',
    'Serie.S02E09.2160p.WEB-DL.DV.HDR10+.MULTi-Tom.And.Tim'           => 'Tom.And.Tim',
    'Film.2006.1080p.BluRay.DTS.x264.B-R0T7'                          => 'B-R0T7',
    'Film.2020.1080p.WEB-DL.DDP5.1.H.264-GrA'                         => 'GrA',
    '[Untertitler] Mein Titel - 07 (1080p) [ABCD1234]'                => 'Untertitler',
    'Testserie - S02E01'                                              => null,
];

foreach ($gruppenfaelle as $name => $gruppe) {
    $r  = $parser->parse($name);
    $ok = $r !== null && $r->releaseGroup === $gruppe;
    $failures += $ok ? 0 : 1;
    printf("  %-66s %s%s\n", substr($name, 0, 66), $ok ? 'ok' : 'FEHLGESCHLAGEN',
        $ok ? '' : '  (' . var_export($r?->releaseGroup, true) . ')');
}

// --- Qualität ---------------------------------------------------------------
//
// Mehrdeutige Kürzel zählen erst hinter dem Titel («Pay.Pal» ist keine DVD),
// ein Remux kommt von der Scheibe, auch als «BDRemux» oder unberührter
// Bildstrom «BluRay.AVC», und unter 1080p gibt es keinen Remux.
echo "\n== Qualität\n";

$qualitaetsfaelle = [
    'The.Show.S25E21.Pay.Pal.1080p.WEB-DL.DD5.1.H.264-GRP'    => [\App\Domain\Quality::Webdl1080p, 1],
    'Film.2020.German.DL.1080p.BDRemux.AVC-GRP'               => [\App\Domain\Quality::Remux1080p, 1],
    'Film.2020.German.DL.2160p.UHD.Remux.HEVC-GRP'            => [\App\Domain\Quality::Remux2160p, 1],
    'Film.2020.German.DL.1080p.BluRay.AVC-GRP'                => [\App\Domain\Quality::Remux1080p, 1],
    'Film.2020.720p.BluRay.Remux.AVC-GRP'                     => [\App\Domain\Quality::Bluray720p, 1],
    'Film.2020.German.DL.1080p.BluRay.x264-GRP'               => [\App\Domain\Quality::Bluray1080p, 1],
    'Film.2020.German.DL.UHDBDRip.x265-GRP'                   => [\App\Domain\Quality::Bluray2160p, 1],
    'Film.2009.BD50.German.DL.COMPLETE.BLURAY-GRP'            => [\App\Domain\Quality::BrDisk, 1],
    'REAL.WOOD.2011.German.DL.1080p.BluRay.x264-GRP'         => [\App\Domain\Quality::Bluray1080p, 1],
    'Film.2011.German.DL.1080p.BluRay.x264.REAL.PROPER-GRP'   => [\App\Domain\Quality::Bluray1080p, 3],
    'Serie.S01E01.German.DL.1080p.WEB.h264.REPACK2-GRP'       => [\App\Domain\Quality::Webdl1080p, 3],
    'Film.2009.TS.XviD-GRP'                                   => [\App\Domain\Quality::Telesync, 1],
    'lame.bestabend.1080p.rmx'                               => [\App\Domain\Quality::Remux1080p, 1],
];

foreach ($qualitaetsfaelle as $name => [$id, $revision]) {
    $q  = $parser->parse($name)?->quality;
    $ok = $q !== null && $q->qualityId === $id && $q->revision === $revision;
    $failures += $ok ? 0 : 1;
    printf("  %-58s %s%s\n", substr($name, 0, 58), $ok ? 'ok' : 'FEHLGESCHLAGEN',
        $ok ? '' : sprintf('  (%s, Revision %s)', $q?->qualityId, $q?->revision));
}

// --- Ordnerbaum -------------------------------------------------------------
//
// Was der FileScanner einliest: Beiwerk nach den Plex-Regeln, Papierkörbe,
// Scheibenteile, Abbilder und Verweisdateien bleiben draußen, AVCHD (.mts)
// kommt neu hinzu.
echo "\n== Ordnerbaum\n";

$baum = sys_get_temp_dir() . '/foyer_scanbaum_' . getmypid();
$lege = static function (string $pfad, int $groesse) use ($baum): void {
    $voll = $baum . '/' . $pfad;
    @mkdir(dirname($voll), 0777, true);
    $h = fopen($voll, 'w');
    ftruncate($h, $groesse);
    fclose($h);
};

$mb = 1024 * 1024;
$lege('Film (2020)/Film.2020.1080p.BluRay.x264-GRP.mkv', 3000 * $mb);
$lege('Film (2020)/Sample/film-sample.mkv', 50 * $mb);
$lege('Film (2020)/Sample/vorschau.mkv', 400 * $mb);
$lege('Film (2020)/Featurettes/Making of.mkv', 300 * $mb);
$lege('Film (2020)/Film-trailer.mp4', 80 * $mb);
$lege('Film (2020)/@eaDir/bild.mkv', $mb);
$lege('Film (2020)/#recycle/alt.mkv', 2000 * $mb);
$lege('Film (2020)/$RECYCLE.BIN/alt.mkv', 2000 * $mb);
$lege('Film (2020)/film.iso', 2000 * $mb);
$lege('Film (2020)/film.strm', 1024);
$lege('Film (2020)/._Film.2020.mkv', 4096);
$lege('Scheibe (2010)/BDMV/STREAM/00001.m2ts', 2000 * $mb);
$lege('DVD (2000)/VIDEO_TS/VTS_01_1.VOB', 1000 * $mb);
$lege('Serie/Staffel 01/Serie.S01E01.mts', 1000 * $mb);
$lege('Serie/Staffel 01/Serie.S01E02.1080p.WEB.h264-GRP.mkv', 1000 * $mb);
$lege('Serie/Plex Versions/Optimized/Serie.S01E01.mp4', 500 * $mb);
$lege('$RECYCLE.BIN/rest.mkv', 1000 * $mb);

$scanner  = new \App\Library\FileScanner();
$gefunden = array_map(static fn ($f) => $f->relativePath, $scanner->videoFiles($baum));
$erwartet = [
    'Film (2020)/Film.2020.1080p.BluRay.x264-GRP.mkv',
    'Serie/Staffel 01/Serie.S01E01.mts',
    'Serie/Staffel 01/Serie.S01E02.1080p.WEB.h264-GRP.mkv',
];
$ordner = array_map('basename', $scanner->itemFolders($baum));

foreach ([
    'nur Film und Folgen, kein Beiwerk und keine Ablagen' => $gefunden === $erwartet,
    'Papierkorb ist kein Titelordner'                     => !in_array('$RECYCLE.BIN', $ordner, true) && count($ordner) === 4,
] as $was => $ok) {
    $failures += $ok ? 0 : 1;
    printf("  %-58s %s\n", $was, $ok ? 'ok' : 'FEHLGESCHLAGEN  (' . implode(', ', $was === 'Papierkorb ist kein Titelordner' ? $ordner : $gefunden) . ')');
}

exec('rm -rf ' . escapeshellarg($baum));

exit($failures === 0 ? 0 : 1);
