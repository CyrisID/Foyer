<?php

declare(strict_types=1);

/**
 * Kein Zustand darf lautlos verschwinden.
 *
 * «In Bearbeitung» rechnet ueber Einheiten und Auftraege. Wer beides nicht hat
 * oder in eine Luecke zwischen den Bedingungen faellt, erzeugt dort keine
 * Zeile — und ist damit auf der Seite, die zeigen soll was ansteht,
 * unauffindbar. Drei Faelle, die es gab:
 *
 *   1. Der Auftrag, den eine wiederverwendete NZBGet-Kennung verschluckte:
 *      kein `queue_item`, also kein «Laeuft gerade».
 *   2. Der im Kalender vorgemerkte Film: Termin in der Zukunft, also aus
 *      FEHLT heraus — und es gab nichts, das darauf hinwies.
 *   3. Die pausierte Folge mit kuenftigem Termin: PAUSIERT verlangte ein
 *      Datum in der Vergangenheit, KOMMEND verlangt `monitored = 1`. Sie
 *      passte in keine der beiden Listen.
 *
 * Dieser Test legt zu jedem Zustand, den ein Eintrag annehmen kann, einen
 * eigenen Titel an und prueft, in welchem Abschnitt er landet. Zustaende, die
 * bewusst nichts anzeigen, stehen als solche drin — «unsichtbar» ist eine
 * zulaessige Antwort, aber nur wenn sie jemand aufgeschrieben hat.
 *
 * Voraussetzung: der Bestand ist eingelesen (siehe README, Abschnitt Pruefen).
 *
 * Aufruf: php tests/sichtbarkeit_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Database;
use App\Web\Controller\LibraryController;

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
$db = new Database($settings['db']);

$wurzel = (int) $db->scalar("SELECT id FROM root_folder WHERE media_type IN ('movie','both') LIMIT 1");
$profil = (int) $db->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');
$client = (int) ($db->scalar("SELECT id FROM download_client LIMIT 1")
    ?? $db->insert('download_client', [
        'name' => 'Testclient', 'implementation' => 'nzbget', 'enabled' => 1, 'settings' => '{}',
    ]));

$vergangen = date('Y-m-d', strtotime('-10 days'));
$kuenftig  = date('Y-m-d', strtotime('+40 days'));

$marke = 'SICHT' . substr((string) time(), -5);

/** @param array<string,mixed> $eintrag @param array<string,mixed> $einheit */
$fall = function (string $nr, array $eintrag = [], array $einheit = []) use (
    $db, $wurzel, $profil, $marke
): array {
    $titel  = $marke . $nr;
    $itemId = $db->insert('media_item', array_merge([
        'media_type'         => 'movie',
        'title'              => $titel,
        'sort_title'         => strtolower($titel),
        'clean_title'        => strtolower($titel),
        'year'               => 2026,
        'root_folder_id'     => $wurzel,
        'quality_profile_id' => $profil,
        'monitored'          => 1,
    ], $eintrag));

    $unitId = isset($einheit['_ohne'])
        ? 0
        : $db->insert('media_unit', array_merge(
            ['item_id' => $itemId, 'monitored' => 1, 'air_date' => null],
            $einheit
        ));

    return ['item' => $itemId, 'unit' => $unitId];
};

$mitDatei = function (array $f) use ($db, $marke): array {
    $fileId = $db->insert('media_file', [
        'item_id' => $f['item'], 'relative_path' => $marke . '.mkv', 'size' => 1_000_000_000,
        'quality_id' => 21, 'media_source' => 'ffprobe', 'languages' => 'de',
    ]);
    $db->insert('unit_file', ['unit_id' => $f['unit'], 'file_id' => $fileId]);

    return $f;
};

$mitAuftrag = function (array $f, string $status) use ($db, $client, $marke): array {
    $qid = $db->insert('queue_item', [
        'item_id' => $f['item'], 'download_client_id' => $client,
        'download_id' => $marke . '-' . $f['item'], 'title' => $marke . '.Release-GRP',
        'quality_id' => 21, 'size' => 1_000_000_000, 'size_left' => 0, 'status' => $status,
    ]);
    $db->execute('INSERT IGNORE INTO queue_unit (queue_id, unit_id) VALUES (?, ?)', [$qid, $f['unit']]);

    return $f;
};

/**
 * In welchem Abschnitt von «In Bearbeitung» taucht dieser Eintrag auf?
 *
 * Geprueft werden dieselben Bedingungen, mit denen der Controller arbeitet —
 * nicht nachgebaute. Eine Kopie wuerde beim naechsten Umbau auseinanderlaufen
 * und der Test bliebe gruen, waehrend die Seite schweigt.
 */
$abschnitt = function (array $f) use ($db): string {
    $treffer = static fn (string $bedingung): bool => (int) $db->scalar(
        'SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id
          WHERE i.id = ? AND ' . $bedingung, [$f['item']]
    ) > 0;

    $laeuft = (int) $db->scalar(
        "SELECT COUNT(*) FROM queue_item WHERE item_id = ? AND status <> 'imported'",
        [$f['item']]
    ) > 0;

    $ohneFolge = (int) $db->scalar(
        'SELECT COUNT(*) FROM media_item i
          WHERE i.id = ? AND i.monitored = 1 AND i.im_zulauf = 0
            AND NOT EXISTS (SELECT 1 FROM media_unit u WHERE u.item_id = i.id)',
        [$f['item']]
    ) > 0;

    return match (true) {
        $laeuft                              => 'laeuft',
        $treffer(LibraryController::FEHLT)    => 'steht-an',
        $treffer(LibraryController::KOMMEND)  => 'kommend',
        $treffer(LibraryController::PAUSIERT) => 'pausiert',
        $ohneFolge                            => 'ohne-folgen',
        default                               => 'nirgends',
    };
};

echo "\n== Jeder Zustand landet in einem Abschnitt\n";

/*
 * Aufbau je Zeile: Beschreibung, Bauanleitung, erwarteter Abschnitt.
 *
 * «nirgends» ist erlaubt, wo es stimmt: ein versorgter Eintrag hat nichts
 * offen und gehoert nicht auf eine Seite, die Offenes zeigt. Er steht dann im
 * Bestand und, solange er frisch ist, unter «Erledigt».
 */
$faelle = [
    ['überwacht, Termin vorbei',        fn () => $fall('01', [], ['air_date' => $vergangen]),            'steht-an'],
    ['überwacht, ohne Termin',          fn () => $fall('02', [], ['air_date' => null]),                  'steht-an'],
    ['überwacht, Termin künftig',       fn () => $fall('03', [], ['air_date' => $kuenftig]),             'kommend'],
    ['Eintrag pausiert, Termin vorbei', fn () => $fall('04', ['monitored' => 0], ['air_date' => $vergangen]), 'pausiert'],
    ['Folge pausiert, Termin vorbei',   fn () => $fall('05', [], ['monitored' => 0, 'air_date' => $vergangen]), 'pausiert'],
    ['Folge pausiert, Termin künftig',  fn () => $fall('06', [], ['monitored' => 0, 'air_date' => $kuenftig]), 'pausiert'],
    ['Eintrag pausiert, Termin künftig', fn () => $fall('07', ['monitored' => 0], ['air_date' => $kuenftig]), 'pausiert'],
    ['ohne Wurzelordner',               fn () => $fall('08', ['root_folder_id' => null], ['air_date' => $vergangen]), 'steht-an'],
    ['ohne Folgenliste',                fn () => $fall('09', ['media_type' => 'series'], ['_ohne' => true]), 'ohne-folgen'],
];

// Jeder Auftragszustand ausser «imported» gehoert nach «Laeuft gerade» — auch
// «failed» und «warning»: dass nichts mehr passiert, ist die Auskunft, auf die
// es ankommt.
foreach (['queued', 'paused', 'downloading', 'warning', 'importing', 'failed', 'completed'] as $n => $status) {
    $faelle[] = [
        'Auftrag ' . $status,
        function () use ($fall, $mitAuftrag, $status, $n, $vergangen) {
            return $mitAuftrag($fall(sprintf('1%d', $n), [], ['air_date' => $vergangen]), $status);
        },
        'laeuft',
    ];
}

// Versorgt: nichts offen, also auch nichts anzuzeigen.
$faelle[] = ['Auftrag imported, Datei da', function () use ($fall, $mitDatei, $mitAuftrag, $vergangen) {
    return $mitAuftrag($mitDatei($fall('20', [], ['air_date' => $vergangen])), 'imported');
}, 'nirgends'];
$faelle[] = ['Datei da, nichts offen', function () use ($fall, $mitDatei, $vergangen) {
    return $mitDatei($fall('21', [], ['air_date' => $vergangen]));
}, 'nirgends'];

foreach ($faelle as [$was, $bauen, $erwartet]) {
    pruefe($was, $abschnitt($bauen()), $erwartet);
}

echo "\n== Die Bedingungen überschneiden sich nicht und lassen nichts aus\n";

// FEHLT, KOMMEND und PAUSIERT muessen zusammen jede unversorgte Einheit
// abdecken — und keine doppelt. Sonst entsteht genau die Luecke, die dieser
// Test schliessen soll.
// Verworfenes bleibt ausdruecklich draussen: es ist keine Luecke, sondern eine
// Entscheidung. Wer eine Staffel verwirft, will darueber keine Auskunft mehr.
$unversorgt = 'u.verworfen = 0
               AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)';

$zaehle = static fn (string $b): int => (int) $db->scalar(
    'SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id WHERE ' . $b
);

$gesamt = $zaehle($unversorgt);
$summe  = $zaehle(LibraryController::FEHLT)
        + $zaehle(LibraryController::KOMMEND)
        + $zaehle(LibraryController::PAUSIERT);

pruefe('Zusammen decken sie jede unversorgte Folge ab', $summe, $gesamt,
    $gesamt . ' unversorgt');

foreach ([
    ['FEHLT und KOMMEND',    LibraryController::FEHLT,   LibraryController::KOMMEND],
    ['FEHLT und PAUSIERT',   LibraryController::FEHLT,   LibraryController::PAUSIERT],
    ['KOMMEND und PAUSIERT', LibraryController::KOMMEND, LibraryController::PAUSIERT],
] as [$name, $a, $b]) {
    pruefe($name . ' überschneiden sich nicht',
        $zaehle('(' . $a . ') AND (' . $b . ')'), 0);
}

echo "\n== Verworfenes verschwindet, Vorhandenes bleibt\n";

// Von einer Serie ist nur die letzte Staffel
// gewollt, die uebrigen stehen als zwei Dutzend pausierte Zeilen da und
// werden nie weniger. «Aufgeben» half nicht — aufgegeben WAR ja der Zustand.
$serie = $fall('40', ['media_type' => 'series'], ['_ohne' => true]);
$gruppe = $db->insert('media_group',
    ['item_id' => $serie['item'], 'number' => 2, 'monitored' => 1]);

$folgen = [];

foreach ([1, 2, 3] as $nr) {
    $folgen[$nr] = $db->insert('media_unit', ['item_id' => $serie['item'], 'group_id' => $gruppe,
        'number' => $nr, 'monitored' => 0, 'air_date' => $vergangen]);
}

// Die dritte ist schon da — sie darf nicht angefasst werden.
$dateiId = $db->insert('media_file', ['item_id' => $serie['item'],
    'relative_path' => $marke . '40.mkv', 'size' => 1, 'quality_id' => 14,
    'media_source' => 'ffprobe', 'languages' => 'de']);
$db->insert('unit_file', ['unit_id' => $folgen[3], 'file_id' => $dateiId]);

$stehtAufListe = static fn (int $unitId): bool => (int) $db->scalar(
    'SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id
      WHERE u.id = ? AND ' . LibraryController::PAUSIERT, [$unitId]
) > 0;

pruefe('Die fehlenden Folgen stehen auf der Pausenliste',
    $stehtAufListe($folgen[1]) && $stehtAufListe($folgen[2]), true);

// Verwerfen, wie es der Knopf tut: nur was fehlt, und die Staffel dazu.
$db->execute(
    'UPDATE media_unit SET monitored = 0, verworfen = 1
      WHERE group_id = ? AND verworfen = 0
        AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = media_unit.id)',
    [$gruppe]
);
$db->execute('UPDATE media_group SET monitored = 0 WHERE id = ?', [$gruppe]);

pruefe('Nach dem Verwerfen ist die Liste leer',
    $stehtAufListe($folgen[1]) || $stehtAufListe($folgen[2]), false);
pruefe('Die vorhandene Folge blieb unverworfen',
    (int) $db->scalar('SELECT verworfen FROM media_unit WHERE id = ?', [$folgen[3]]), 0);
pruefe('Und ihre Datei liegt unberührt da',
    (int) $db->scalar('SELECT COUNT(*) FROM unit_file WHERE unit_id = ?', [$folgen[3]]), 1);

// Der Weg zurueck: die Staffelauswahl setzt monitored und hebt das Verwerfen auf.
$db->execute('UPDATE media_unit SET monitored = 1, verworfen = 0 WHERE id = ?', [$folgen[1]]);

pruefe('Wieder aufgenommen taucht sie wieder auf',
    $abschnitt(['item' => $serie['item'], 'unit' => $folgen[1]]), 'steht-an');

echo "\n== Die Seite weist auf das hin, was sie nicht listet\n";

foreach (['templates/wanted.twig', 'templates/handy/wanted.twig'] as $vorlage) {
    $text = (string) file_get_contents($wurzelVerzeichnis . '/' . $vorlage);
    $kurz = basename(dirname($vorlage)) === 'handy' ? 'Handy' : 'Rechner';

    pruefe($kurz . ': Hinweis auf Pausierte',   str_contains($text, 'pausierte_anzahl'), true);
    pruefe($kurz . ': Hinweis auf Künftige',    str_contains($text, 'kommende_anzahl'), true);
    pruefe($kurz . ': Hinweis auf Folgenlose',  str_contains($text, 'ohne_folgen_anzahl'), true);
    pruefe($kurz . ': und jeder führt irgendwohin',
        substr_count($text, "/fehlt?pausiert=1") >= 1
        && substr_count($text, "/fehlt?kommend=1") >= 1
        && substr_count($text, 'type=ohne-folgen') >= 1, true);
}

// Aufraeumen: die Faelle sind Kulisse, kein Bestand.
$db->execute('DELETE FROM media_item WHERE title LIKE ?', [$marke . '%']);

echo "\n";
printf("%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);

exit($gescheitert === 0 ? 0 : 1);
