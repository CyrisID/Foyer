<?php

declare(strict_types=1);

/**
 * Eine pausierte Folge wird auf keinem Weg geholt.
 *
 * «SearchWanted» stellt sich seine Liste selbst zusammen und filtert dabei auf
 * `u.monitored = 1 AND i.monitored = 1`. Der RSS-Zulauf hat keine Liste: er
 * bekommt, was der Indexer gerade veroeffentlicht, ordnet es einer Folge zu
 * und greift zu, wenn die Qualitaet passt. Nach der Ueberwachung fragte dort
 * niemand — weder `RssSyncTask`, noch `evaluate()`, noch `ReleaseMatcher`,
 * noch `Specifications`.
 *
 * Damit wirkte eine Staffelauswahl nur halb. Wer beim Aufnehmen einer Serie
 * nur Staffel 4 ankreuzte, bekam die uebrigen drei trotzdem, sobald dort
 * etwas im RSS auftauchte. Gemerkt hat es niemand, weil der eine Weg geprueft
 * war und der andere nicht.
 *
 * Deshalb prueft dieser Test die Regel und nicht den Weg: er ruft dieselbe
 * Entscheidung an, an der beide Wege vorbeikommen.
 *
 * Aufruf: php tests/ueberwachung_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Config;
use App\Core\Database;
use App\Decision\ReleaseCandidate;
use App\Decision\Specifications;
use App\Domain\QualityProfile;
use App\Indexer\ReleaseInfo;
use App\Parser\ReleaseParser;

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

$db     = new Database($settings['db']);
$config = new Config($db, $wurzelVerzeichnis . '/config/config.php');
$specs  = new Specifications($db, $config);
$parser = new ReleaseParser();

$marke  = 'UEBER' . substr((string) time(), -5);
$profil = (int) $db->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');

$itemId = $db->insert('media_item', ['media_type' => 'series', 'title' => $marke,
    'sort_title' => strtolower($marke), 'clean_title' => strtolower($marke), 'year' => 2022,
    'quality_profile_id' => $profil, 'monitored' => 1]);

$gruppen = [];

foreach ([1, 4] as $staffel) {
    $gruppen[$staffel] = $db->insert('media_group',
        ['item_id' => $itemId, 'number' => $staffel, 'monitored' => 1]);
}

// Staffel 4 ausgewaehlt, Staffel 1 nicht — der Zustand nach dem Aufnehmen.
$folgen = [];

foreach ([1 => 0, 4 => 1] as $staffel => $ueberwacht) {
    $folgen[$staffel] = $db->insert('media_unit', [
        'item_id' => $itemId, 'group_id' => $gruppen[$staffel], 'number' => 7,
        'monitored' => $ueberwacht, 'air_date' => date('Y-m-d', strtotime('-20 days')),
    ]);
}

$eintrag = $db->one('SELECT * FROM media_item WHERE id = ?', [$itemId]);
$profilZeile = $db->one('SELECT * FROM quality_profile WHERE id = ?', [$profil]);

/** Baut einen Kandidaten fuer eine bestimmte Folge. */
$kandidat = function (int $unitId, string $titel) use ($parser, &$eintrag, $profilZeile): ReleaseCandidate {
    return new ReleaseCandidate(
        new ReleaseInfo(title: $titel, downloadUrl: 'http://i/nzb', guid: $titel,
            size: 6_000_000_000, publishedAt: new DateTimeImmutable('-2 days'),
            indexerId: 1, indexerName: 'Testindexer'),
        $parser->parse($titel),
        $eintrag,
        [['id' => $unitId]],
        $profilZeile ?? [],
    );
};

$abgelehntWegen = function (ReleaseCandidate $k) use ($specs, $profilZeile, $db): array {
    $gruende = $specs->checkAll($k, new QualityProfile($profilZeile ?? [], $db));

    return array_map(static fn ($r) => $r->source, $gruende);
};

echo "\n== Die Staffelauswahl gilt für jeden Zugriffsweg\n";

$s4 = $abgelehntWegen($kandidat($folgen[4], $marke . '.S04E07.German.DL.2160p.WEB.H265-GRP'));
$s1 = $abgelehntWegen($kandidat($folgen[1], $marke . '.S01E07.German.DL.2160p.WEB.H265-GRP'));

pruefe('Die gewählte Staffel wird nicht wegen Überwachung abgelehnt',
    in_array('Überwachung', $s4, true), false);
pruefe('Die pausierte Staffel schon',
    in_array('Überwachung', $s1, true), true, implode(', ', $s1));

// Ein pausierter Eintrag als Ganzes: dasselbe, eine Ebene hoeher.
$db->execute('UPDATE media_item SET monitored = 0 WHERE id = ?', [$itemId]);
$eintrag = $db->one('SELECT * FROM media_item WHERE id = ?', [$itemId]);

$ganz = $abgelehntWegen($kandidat($folgen[4], $marke . '.S04E07.German.DL.2160p.WEB.H265-GRP'));

pruefe('Ein pausierter Eintrag wird gar nicht erst geholt',
    in_array('Überwachung', $ganz, true), true);

$db->execute('UPDATE media_item SET monitored = 1 WHERE id = ?', [$itemId]);
$eintrag = $db->one('SELECT * FROM media_item WHERE id = ?', [$itemId]);

echo "\n== Und sie steht an der Stelle, an der jeder Weg vorbeikommt\n";

$quelle = (string) file_get_contents($wurzelVerzeichnis . '/src/Decision/Specifications.php');

pruefe('Die Prüfung sitzt in den Spezifikationen',
    str_contains($quelle, 'function wirdUeberwacht'), true);
pruefe('Und läuft in der Kette mit',
    str_contains($quelle, '$this->wirdUeberwacht($candidate),'), true);

// Der Grund muss im Protokoll stehen koennen: «es passiert nichts» ohne
// Begruendung ist der Fall, der schon zweimal einen Abend gekostet hat.
pruefe('Sie nennt einen eigenen Grund',
    str_contains($quelle, "new Rejection('Überwachung'"), true);

echo "\n== Ein weggeräumter Auftrag blockiert seinen Ersatz nicht\n";

// Ein weggeraeumter Auftrag ist Foyers Urteil nach einem Importversuch.
// Zaehlte er als laufend, blockierte er genau das Release, das ihn ersetzen
// soll: bei Rancher S04E07 stand ein weggeraeumtes franzoesisches WEBDL-2160p
// in der Warteschlange, und jede deutsche Fassung derselben oder geringerer
// Qualitaet wurde mit «Läuft bereits als WEBDL-2160p» abgewiesen. Damals trug
// er «warning»; seit dem Abschluss an einer Stelle traegt er «failed» mit dem
// Vorsatz «Import: ».
$klient = (int) ($db->scalar('SELECT id FROM download_client LIMIT 1')
    ?? $db->insert('download_client', ['name' => 'Testclient',
        'implementation' => 'nzbget', 'enabled' => 1, 'settings' => '{}']));

$auftrag = $db->insert('queue_item', ['item_id' => $itemId, 'download_client_id' => $klient,
    'download_id' => $marke . '-w', 'title' => $marke . '.S04E07.MULTi.VF2.2160p.WEB-GRP',
    'quality_id' => 19, 'quality_revision' => 1, 'size' => 7_000_000_000, 'size_left' => 0,
    'status' => 'failed',
    'status_message' => \App\Download\Abschluss::IMPORT . \App\Task\Handler\ProcessImportsTask::FALSCHE_SPRACHE]);
$db->execute('INSERT IGNORE INTO queue_unit (queue_id, unit_id) VALUES (?, ?)',
    [$auftrag, $folgen[4]]);

$ersatz = $abgelehntWegen($kandidat($folgen[4], $marke . '.S04E07.German.DL.2160p.WEB.H265-GRP'));

pruefe('Der weggeräumte Auftrag gilt nicht mehr als laufend',
    in_array('Warteschlange', $ersatz, true), false, implode(', ', $ersatz) ?: 'angenommen');

// Gegenprobe: ein wirklich laufender Auftrag blockiert weiterhin.
$db->execute("UPDATE queue_item SET status = 'downloading' WHERE id = ?", [$auftrag]);

$laeuft = $abgelehntWegen($kandidat($folgen[4], $marke . '.S04E07.German.DL.2160p.WEB.H265-GRP'));

pruefe('Ein laufender Auftrag blockiert weiterhin',
    in_array('Warteschlange', $laeuft, true), true);

// Ebenso ein fertiger Download, dessen Import auf Platz, einen Zielordner oder
// eine Einstellung wartet: ein zweites Release dafuer liefe in dasselbe
// Hindernis.
$db->execute("UPDATE queue_item SET status = 'warning', hindernis = 'platz' WHERE id = ?", [$auftrag]);
$wartet = $abgelehntWegen($kandidat($folgen[4], $marke . '.S04E07.German.DL.2160p.WEB.H265-GRP'));
pruefe('Ein wartender Import blockiert ebenso',
    in_array('Warteschlange', $wartet, true), true);

$db->execute('DELETE FROM queue_item WHERE id = ?', [$auftrag]);

// Und liegenbleiben darf so eine Zeile auch nicht: unter «Läuft gerade» stand
// sie sonst fuer immer, weil die Wartung nur «failed» und «imported» abraeumte.
// Ein Hinweis mit Hindernis bleibt: dort wartet ein fertiger Download.
$wartung = (string) file_get_contents($wurzelVerzeichnis . '/src/Task/Handler/HousekeepingTask.php');

pruefe('Die Wartung räumt geprüfte Aufträge mit ab, wartende nicht',
    str_contains($wartung, "(status = 'failed' OR (status = 'warning' AND hindernis IS NULL))"), true);

echo "\n== Französische Fassungen fallen durch den Sprachfilter\n";

// «MULTi» gilt als Treffer fuer jede Sprache, solange keine konkrete danebensteht.
// VF2 stand nicht im Woerterbuch, also stand dort nichts Konkretes — und ein
// franzoesisches Release wurde geholt, entpackt und erst von ffprobe erkannt.
foreach ([
    'MULTi.VF2'  => 'Rancher.S04E07.MULTi.VF2.DV.2160p.WEB.H265-JKL',
    'MULTi.VF'   => 'Rancher.S04E07.MULTi.VF.2160p.WEB.H265-JKL',
    'MULTi.VFB'  => 'Rancher.S04E07.MULTi.VFB.2160p.WEB.H265-JKL',
    'MULTi.VF3'  => 'Rancher.S04E07.MULTi.VF3.2160p.WEB.H265-JKL',
] as $name => $titel) {
    $gefunden = \App\Parser\Sprache::ausNamen($titel)['sprachen'];

    pruefe($name . ' gilt als französisch', in_array('fr', $gefunden, true), true);
    pruefe($name . ' passt damit nicht zu Deutsch',
        \App\Parser\Sprache::passt($gefunden, ['de'], true), false);
}

echo "\n== Was der Indexer weiß, zählt mehr als «MULTi»\n";

// Ein Indexer meldet «English (United Kingdom),
// French (France)», im Namen steht nur «MULTi». Die Klammerzusätze machten aus
// den Kürzeln etwas Unbekanntes, die Indexerangabe fiel weg, und «MULTi» ohne
// konkrete Sprache daneben gilt als Treffer für jede Sprache. Ein
// englisch-französisches Release kam so als deutsch durch.
foreach ([
    'English (United Kingdom),French (France)' => ['en', 'fr'],
    'German (Germany)'                         => ['de'],
    'Deutsch / Englisch'                       => ['de', 'en'],
] as $roh => $erwartet) {
    pruefe('Landesangaben in Klammern stören nicht: ' . substr($roh, 0, 24),
        \App\Parser\Sprache::ausIndexer($roh), $erwartet);
}

$mitIndexer = \App\Parser\Sprache::zusammen(
    \App\Parser\Sprache::ausIndexer('English (United Kingdom),French (France)'),
    'Shutter.2026.MULTi.1080p.WEB.H265-MNO'
);

pruefe('Konkretes vom Indexer verdrängt das «multi» aus dem Namen',
    in_array('multi', $mitIndexer['sprachen'], true), false,
    implode(',', $mitIndexer['sprachen']));
pruefe('Und damit passt es nicht mehr zu Deutsch',
    \App\Parser\Sprache::passt($mitIndexer['sprachen'], ['de'], true), false);

// Gegenprobe: sagt der Indexer selbst nur «Multi», bleibt es dabei — dann
// weiß er es auch nicht besser als der Name.
$nurMulti = \App\Parser\Sprache::zusammen(
    \App\Parser\Sprache::ausIndexer('Multi'),
    'Serie.S01E01.MULTi.1080p.WEB-GRP'
);

pruefe('Ein blosses «Multi» vom Indexer verdrängt nichts',
    \App\Parser\Sprache::passt($nurMulti['sprachen'], ['de'], true), true);

// Und die Auflösung: «1920x800 2.4:1» ist 1080p, nicht 720p.
$breiteAus = (new ReflectionClass(\App\Indexer\NewznabClient::class))->getMethod('breiteAus');

pruefe('Die Breite wird aus dem Merkmal «resolution» gelesen',
    $breiteAus->invoke(null, '1920x800 2.4:1'), 1920);
pruefe('Auch bei 2160p', $breiteAus->invoke(null, '3840x2160 1.78:1'), 3840);
pruefe('Ohne Angabe bleibt es bei 0', $breiteAus->invoke(null, null), 0);

// Gegenprobe: eine Gruppenkennung darf nicht als Sprache durchgehen.
$vfx = \App\Parser\Sprache::ausNamen('Film.2026.German.DL.1080p.WEB-DL-VFX')['sprachen'];

pruefe('Die Gruppe «VFX» ist keine französische Fassung',
    in_array('fr', $vfx, true), false);
pruefe('Und deutsche Releases bleiben deutsch',
    \App\Parser\Sprache::passt($vfx, ['de'], true), true);

$db->execute('DELETE FROM media_item WHERE id = ?', [$itemId]);

echo "\n";
printf("%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);

exit($gescheitert === 0 ? 0 : 1);
