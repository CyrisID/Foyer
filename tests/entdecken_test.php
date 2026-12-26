<?php

declare(strict_types=1);

/**
 * Entdecken: freie Indexersuche, Sprache, Rangfolge — und der Weg vom
 * angeklickten Release bis in den Bestand.
 *
 * Der Anlass: Entdecken zeigte «EN?» bei allem, was im Namen keine Sprache
 * trug, sortierte nach Groesse statt nach Qualitaet, filterte gar nicht, und
 * «Aufnehmen» warf die Download-Adresse weg und liess einen leeren Eintrag im
 * Bestand zurueck.
 *
 * Vorbedingung: eingerichtete Datenbank mit Bestand (siehe aufbau).
 * Aufruf:  php tests/entdecken_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/doubles/NewznabRss.php';
require __DIR__ . '/doubles/NurGetHttp.php';
require __DIR__ . '/doubles/Vorlage.php';
require __DIR__ . '/doubles/FakeTmdbHttp.php';
require __DIR__ . '/doubles/FakeNewznabHttp.php';
require __DIR__ . '/doubles/FakeUsenetHttp.php';
require __DIR__ . '/doubles/FakeIndexerAttribute.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpClientInterface;
use App\Core\Logger;
use App\Domain\MediaType;
use App\Domain\QualityProfile;
use App\Indexer\NewznabClient;
use App\Indexer\ReleaseSuche;
use App\Parser\Sprache;
use App\Task\Handler\CheckDownloadsTask;
use App\Task\Handler\GrabReleaseTask;
use App\Task\Handler\ProcessImportsTask;
use App\Task\TaskProgress;
use App\Testing\FakeIndexerAttribute;
use App\Testing\FakeUsenetHttp;

$root     = dirname(__DIR__);
$settings = require $root . '/config/config.php';
date_default_timezone_set($settings['app']['timezone'] ?? 'Europe/Berlin');

$database = new Database($settings['db']);
$config   = new Config($database, $root . '/config/config.php');

$bestanden   = 0;
$gescheitert = 0;

function pruefe(string $was, mixed $ist, mixed $soll, string $hinweis = ''): void
{
    global $bestanden, $gescheitert;

    if ($ist === $soll) {
        printf("  %-62s ok%s\n", $was, $hinweis === '' ? '' : "  ($hinweis)");
        $bestanden++;

        return;
    }

    printf("  %-62s FEHLGESCHLAGEN (erwartet %s, war %s)\n", $was,
        var_export($soll, true), var_export($ist, true));
    $gescheitert++;
}

// --- 1  Die Merkmale des Indexers kommen ueberhaupt an -----------------------

echo "\n== 1  newznab:attr wird gelesen\n";

// Die Falle: children('newznab', true) setzt den Namensraum des Elements auf
// Newznab. `$attr['name']` sucht dann `newznab:name` — und das gibt es nicht.
// Ohne attributes() kam hier jahrelang nur ein leerer Schluessel an, und mit
// ihm verschwanden Sprache, tmdbid, tvdbid und imdb.
$leser = new ReflectionMethod(NewznabClient::class, 'readAttributes');
$client = new NewznabClient(new FakeIndexerAttribute(), new Logger($database, 'test', false));

$xml = simplexml_load_string(
    '<?xml version="1.0" encoding="UTF-8"?>'
    . '<rss version="2.0" xmlns:newznab="http://www.newznab.com/DTD/2010/feeds/attributes/">'
    . '<channel><item><title>X</title>'
    . '<newznab:attr name="size" value="123"/>'
    . '<newznab:attr name="language" value="German, English"/>'
    . '<newznab:attr name="tmdbid" value="4247"/>'
    . '</item></channel></rss>'
);

$merkmale = $leser->invoke($client, $xml->channel->item);

pruefe('Alle drei Merkmale kommen an', count($merkmale), 3);
pruefe('Wert der Sprache', $merkmale['language'] ?? null, 'German, English');
pruefe('Kein leerer Schlüssel', array_key_exists('', $merkmale), false);

// --- 2  Sprachangabe des Indexers auswerten ---------------------------------

echo "\n== 2  Sprache aus der Angabe des Indexers\n";

pruefe('Einzelne Sprache', Sprache::ausIndexer('German'), ['de']);
pruefe('Mehrere, mit Komma', Sprache::ausIndexer('German, English'), ['de', 'en']);
pruefe('Mit Schrägstrich', Sprache::ausIndexer('Deutsch/Englisch'), ['de', 'en']);
pruefe('Dreibuchstabig', Sprache::ausIndexer('ger|eng'), ['de', 'en']);
pruefe('Dual gilt als mehrsprachig', Sprache::ausIndexer('Dual Audio'), ['multi']);
pruefe('Leer bleibt leer', Sprache::ausIndexer(''), []);
pruefe('Nichts bleibt leer', Sprache::ausIndexer(null), []);
pruefe('Unbekanntes wird übergangen', Sprache::ausIndexer('Klingonisch'), []);

echo "\n== 3  Ohne Angabe wird nichts behauptet\n";

pruefe('Kein Hinweis heisst unbekannt, nicht Englisch',
    Sprache::ausNamen('Movie.2024.1080p.BluRay-GRP'),
    ['sprachen' => [], 'geraten' => true]);
pruefe('WEB-DL allein ist auch unbekannt',
    Sprache::ausNamen('Dorn.2024.2160p.WEB-DL.DDP5.1-GRP')['sprachen'], []);
pruefe('GERMAN bleibt deutsch',
    Sprache::ausNamen('Film.2024.GERMAN.1080p-GRP')['sprachen'], ['de']);
pruefe('Anzeige für unbekannt', Sprache::anzeige([]), 'unbekannt');
pruefe('Anzeige für zwei', Sprache::anzeige(['de', 'en']), 'Deutsch/Englisch');

// --- 4  Die freie Suche -----------------------------------------------------

echo "\n== 4  Rangfolge, Sprache, Medienart\n";

$database->execute('DELETE FROM indexer');
$indexerId = $database->insert('indexer', [
    'name'           => 'Attributindexer',
    'implementation' => 'newznab',
    'priority'       => 10,
    'settings'       => json_encode(['url' => 'https://attr.test', 'api_key' => 'test']),
]);

$suche  = new ReleaseSuche($database, $config, new FakeIndexerAttribute());
$befund = $suche->frei('A-Crew', null);
$liste  = $befund['treffer'];

$titelListe = array_map(static fn (array $t): string => $t['titel'], $liste);
$nach       = static function (string $teil) use ($liste): ?array {
    foreach ($liste as $t) {
        if (str_contains($t['titel'], $teil)) {
            return $t;
        }
    }

    return null;
};

pruefe('Alle Beiträge kommen an', count($liste), count(FakeIndexerAttribute::BEITRAEGE));

// Die Groesse war ein schlechter Stellvertreter: das 720p-Release ist groesser
// als das 1080p-WEBRip und stand deshalb darueber.
$raenge = array_map(static fn (array $t): int => $t['qualitaet_rang'], $liste);
$mitSprache = array_values(array_filter($liste, static fn (array $t): bool => $t['sprachen'] !== []));
$ohne       = array_values(array_filter($liste, static fn (array $t): bool => $t['sprachen'] === []));

pruefe('Bestes Release steht oben', $liste[0]['qualitaet'], 'Bluray-2160p');
pruefe('Qualität fällt monoton innerhalb der bekannten Sprachen',
    $raenge === array_merge(
        array_map(static fn (array $t): int => $t['qualitaet_rang'], $mitSprache),
        array_map(static fn (array $t): int => $t['qualitaet_rang'], $ohne)
    ),
    true);

$letzteBekannte = end($mitSprache);
$ersteUnbekannte = $ohne[0] ?? null;

pruefe('Unbekannte Sprache steht ganz unten, trotz besserer Qualität',
    $ersteUnbekannte !== null
        && $ersteUnbekannte['qualitaet_rang'] > $letzteBekannte['qualitaet_rang'],
    true);

// Das Kernstück: der Indexer weiss es, im Namen steht nichts.
$refined = $nach('ROHFORM');
pruefe('Indexer nennt Deutsch, im Namen steht nichts', $refined['sprachen'], ['de']);
pruefe('Und die Herkunft wird benannt', $refined['sprache_herkunft'], 'indexer');

$sow = $nach('PqR');
pruefe('Ohne Angabe des Indexers zählt der Name', $sow['sprache_herkunft'], 'name');
pruefe('Und der sagt deutsch', $sow['sprachen'], ['de']);

$stumm = $nach('STUMM');
pruefe('Sagt keiner etwas, bleibt es unbekannt', $stumm['sprachen'], []);
pruefe('Und das wird auch so benannt', $stumm['sprache_herkunft'], 'unbekannt');

// Die Medienart kommt aus dem Release, nicht aus dem Auswahlfeld. Vorher
// entstand aus einer Folge ein Filmeintrag, zu dem kein Serienrelease passte.
pruefe('Ein Film ist ein Film', $nach('PROBEHD')['media_type'], 'movie');
pruefe('Eine Folge ist eine Serie', $nach('TVMUSTER')['media_type'], 'series');

// --- 5  Der Sprachfilter des Profils ----------------------------------------

echo "\n== 5  Profil bemängelt, statt zu verschwinden\n";

$database->execute(
    "UPDATE quality_profile SET languages = 'de', language_required = 1 WHERE id = 1"
);
$nurDeutsch = new QualityProfile(
    (array) $database->one('SELECT * FROM quality_profile WHERE id = 1'),
    $database
);

$gefiltert = $suche->frei('A-Crew', null, $nurDeutsch)['treffer'];
$sprachen  = array_map(static fn (array $t): array => $t['sprachen'], $gefiltert);

$obPasst = static function (array $liste, string $marke): ?bool {
    foreach ($liste as $t) {
        if (str_contains($t['titel'], $marke)) {
            return $t['sprache_passt'];
        }
    }

    return null;
};

// Bis 0.64.0 wurde hier weggeworfen. Das sah in der Liste sauber aus und war
// in der Praxis unbrauchbar: wer nur solche Treffer hatte, bekam eine leere
// Seite mit der Auskunft, kein Indexer habe etwas geliefert — und keinen
// Hinweis, dass in Wahrheit der Sprachfilter zugeschlagen hatte. Jetzt bleibt
// alles stehen und traegt seinen Grund; das Ausblenden entscheidet die Liste.
pruefe('Nachweislich Französisches bleibt stehen',
    $obPasst($gefiltert, 'TUEFTLER') !== null, true);
pruefe('Und ist als unpassend vermerkt', $obPasst($gefiltert, 'TUEFTLER'), false);
pruefe('Nachweislich Englisches ebenso', $obPasst($gefiltert, 'BEISPIEL'), false);
pruefe('Deutsches gilt als passend', $obPasst($gefiltert, 'PqR'), true);
pruefe('Mehrsprachiges mit Deutsch auch', $obPasst($gefiltert, 'SAAL'), true);
// Das ist die bewusste Entscheidung: unbekannt ist kein Beweis fuer eine
// andere Sprache. Wer es ausblendet, verliert deutsche Fassungen, deren Name
// nichts sagt.
pruefe('Unbekanntes wird nicht bemängelt', $obPasst($gefiltert, 'STUMM'), true);
// Und die Zahl bleibt vollstaendig: gefiltert wird erst in der Anzeige.
pruefe('Es geht nichts verloren', count($gefiltert), count($liste));

$database->execute(
    "UPDATE quality_profile SET language_required = 0 WHERE id = 1"
);
$bevorzugt = new QualityProfile(
    (array) $database->one('SELECT * FROM quality_profile WHERE id = 1'),
    $database
);

pruefe('Ohne Zwang wird nichts bemängelt',
    array_filter($suche->frei('A-Crew', null, $bevorzugt)['treffer'],
        static fn (array $t): bool => !$t['sprache_passt']), []);

$database->execute("UPDATE quality_profile SET languages = NULL WHERE id = 1");

// --- 6  Aufnehmen: vom Klick bis in den Bestand -----------------------------

echo "\n== 6  Aufnehmen holt, importiert, erscheint\n";

$database->execute("DELETE FROM media_item WHERE clean_title = 'acrew'");
$database->execute('DELETE FROM queue_unit');
$database->execute('DELETE FROM queue_item');
$database->execute('DELETE FROM download_client');

$clientId = $database->insert('download_client', [
    'name'           => 'SABnzbd',
    'implementation' => 'sabnzbd',
    'priority'       => 1,
    'settings'       => json_encode([
        'host' => 'sab.test', 'port' => 8080, 'api_key' => 'test',
        'movie_category' => 'filme', 'series_category' => 'serien',
    ]),
]);

$wurzel = (int) $database->scalar(
    "SELECT id FROM root_folder WHERE media_type = 'movie' ORDER BY id LIMIT 1"
);
$profilId = (int) $database->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');

// Was der Controller tut, wenn jemand «Aufnehmen» drueckt: Eintrag als Ziel
// des Imports, im Zulauf, und das Release in einem Zug hinterher.
$itemId = $database->insert('media_item', [
    'media_type' => 'movie', 'title' => 'The A-Crew', 'sort_title' => 'the a-crew',
    'clean_title' => 'acrew', 'year' => 2010, 'root_folder_id' => $wurzel,
    'quality_profile_id' => $profilId, 'monitored' => 1, 'im_zulauf' => 1,
]);
$unitId = $database->insert('media_unit', ['item_id' => $itemId, 'monitored' => 1]);

pruefe('Der Eintrag ist im Zulauf',
    (int) $database->scalar('SELECT im_zulauf FROM media_item WHERE id = ?', [$itemId]), 1);
pruefe('Und deshalb nicht im Bestand',
    (int) $database->scalar('SELECT COUNT(*) FROM media_item WHERE id = ? AND im_zulauf = 0', [$itemId]), 0);

$releaseName = 'The.A-Crew.2010.German.DTS.1080p.BluRay.x264-PqR';

final class TestbarerGriff extends GrabReleaseTask
{
    public FakeUsenetHttp $fake;

    protected function httpClient(): HttpClientInterface
    {
        return $this->fake ??= new FakeUsenetHttp();
    }

    protected function grabService(): \App\Download\GrabService
    {
        return new \App\Download\GrabService(
            $this->database,
            $this->logger,
            new \App\Download\DownloadClientFactory($this->httpClient())
        );
    }
}

$griffId = $database->insert('command', ['name' => 'GrabRelease', 'status' => 'started']);
$griff   = new TestbarerGriff($database, $config, new Logger($database, 'test', false));

try {
    $griff->run([
        'item_id'  => $itemId,
        'unit_id'  => null,
        'titel'    => $releaseName,
        'download' => 'https://attr.test/getnzb/sow.nzb',
        'guid'     => 'guid-pqr',
        'indexer'  => $indexerId,
    ], new TaskProgress($database, $griffId));
    $gegriffen = true;
} catch (\Throwable $problem) {
    $gegriffen = false;
    echo '     ' . $problem->getMessage() . "\n";
}

pruefe('Das Release wurde übergeben', $gegriffen, true);

$auftrag = $database->one('SELECT * FROM queue_item ORDER BY id DESC LIMIT 1');

pruefe('Es steht in der Warteschlange', $auftrag !== null && $auftrag['title'] === $releaseName, true);
pruefe('Und hängt am richtigen Eintrag', (int) ($auftrag['item_id'] ?? 0), $itemId);
pruefe('In der Filmkategorie', $griff->fake->submitted[0]['category'] ?? '', 'filme');

// Der Client meldet den Auftrag als fertig, samt Ablageordner.
$ablage = '/tmp/downloads/' . $releaseName;
@mkdir($ablage, 0o775, true);
copy('/tmp/muster/hd.mkv', $ablage . '/' . $releaseName . '.mkv');

final class TestbarerAbgleich extends CheckDownloadsTask
{
    public FakeUsenetHttp $fake;

    protected function httpClient(): HttpClientInterface
    {
        return $this->fake ??= new FakeUsenetHttp();
    }
}

final class TestbarerImport extends ProcessImportsTask
{
    public FakeUsenetHttp $fake;

    protected function httpClient(): HttpClientInterface
    {
        return $this->fake ??= new FakeUsenetHttp();
    }
}

$abgleich = new TestbarerAbgleich($database, $config, new Logger($database, 'test', false));
$abgleich->fake = new FakeUsenetHttp();
$abgleich->fake->reportCompleted(
    (string) $auftrag['download_id'], $releaseName, 9_500_000_000, $ablage
);

$abgleichId = $database->insert('command', ['name' => 'CheckDownloads', 'status' => 'started']);
$abgleich->run([], new TaskProgress($database, $abgleichId));

pruefe('Der Download gilt als fertig',
    (string) $database->scalar('SELECT status FROM queue_item WHERE id = ?', [$auftrag['id']]),
    'completed');
pruefe('Solange ist der Eintrag noch im Zulauf',
    (int) $database->scalar('SELECT im_zulauf FROM media_item WHERE id = ?', [$itemId]), 1);

$importId = $database->insert('command', ['name' => 'ProcessImports', 'status' => 'started']);
$import   = new TestbarerImport($database, $config, new Logger($database, 'test', false));
$import->run([], new TaskProgress($database, $importId));

$datei = $database->one('SELECT * FROM media_file WHERE item_id = ?', [$itemId]);
$pfad  = (string) $database->scalar('SELECT path FROM media_item WHERE id = ?', [$itemId]);

pruefe('Eine Datei ist angekommen', $datei !== null, true);
pruefe('Sie liegt im Filmordner', str_starts_with($pfad, '/tmp/medien/filme/'), true);
pruefe('Und wirklich auf der Platte',
    $datei !== null && is_file($pfad . '/' . $datei['relative_path']), true);
pruefe('Der Ordner trägt Titel und Jahr', basename($pfad), 'The A-Crew (2010)');

// Das war der Punkt: erst jetzt gehoert der Eintrag in den Bestand.
pruefe('Jetzt erst ist der Zulauf zu Ende',
    (int) $database->scalar('SELECT im_zulauf FROM media_item WHERE id = ?', [$itemId]), 0);

// --- 6b Zwei Indexer, ein Beitrag -------------------------------------------

echo "\n== 6b Zwei Indexer arbeiten zusammen\n";

/**
 * Zwei Indexer, die sich teils ueberschneiden.
 *
 * Der erste hat Vorrang, kennt aber keine Sprache. Der zweite fuehrt denselben
 * Beitrag — mit abweichenden Trennzeichen, wie es in der Praxis vorkommt — und
 * weiss die Sprache. Dazu einen eigenen Beitrag und einen, der nur zufaellig
 * gleich heisst.
 */
final class ZweiIndexerHttp extends \App\Testing\NurGetHttp
{
    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        $beitraege = str_contains($url, 'eins.test')
            ? [
                ['Film.2010.German.DL.2160p.UHD.BluRay.x265-GRP', 48_000_000_000, null],
                ['Film.2010.1080p.BluRay.x264-STUMM',              8_000_000_000, null],
              ]
            : [
                ['Film 2010 German DL 2160p UHD BluRay x265-GRP', 48_000_000_000, 'German, English'],
                ['Film.2010.MULTi.1080p.BluRay.x264-NUR2',         9_000_000_000, 'German, French'],
                // Gleicher Name, ganz andere Groesse: ein anderer Beitrag.
                ['Film.2010.1080p.BluRay.x264-STUMM',                700_000_000, 'English'],
              ];

        $items = '';

        foreach ($beitraege as $i => [$titel, $groesse, $sprache]) {
            $items .= \App\Testing\NewznabRss::eintrag($titel, 'g' . $i, $url . '/n/' . $i, $groesse,
                $sprache === null ? [] : ['language' => $sprache], '-30 days');
        }

        return \App\Testing\NewznabRss::feed($items);
    }
}

$database->execute('DELETE FROM indexer');
$database->insert('indexer', ['name' => 'Erster', 'implementation' => 'newznab', 'priority' => 10,
    'settings' => json_encode(['url' => 'https://eins.test', 'api_key' => 'a'])]);
$database->insert('indexer', ['name' => 'Zweiter', 'implementation' => 'newznab', 'priority' => 20,
    'settings' => json_encode(['url' => 'https://zwei.test', 'api_key' => 'b'])]);

$zusammen = (new ReleaseSuche($database, $config, new ZweiIndexerHttp()))->frei('Film', null)['treffer'];
$nachTitel = static function (string $teil) use ($zusammen): ?array {
    foreach ($zusammen as $t) {
        if (str_contains($t['titel'], $teil) && $t['groesse'] > 1_000_000_000) {
            return $t;
        }
    }

    return null;
};

// Fuenf Meldungen, aber nur vier Beitraege: einer liegt bei beiden.
pruefe('Der doppelte Beitrag steht nur einmal', count($zusammen), 4);

$doppelt = $nachTitel('GRP');
pruefe('Er nennt den Indexer mit Vorrang', $doppelt['indexer'], 'Erster');
pruefe('Und den zweiten dazu', $doppelt['auch_bei'], ['Zweiter']);
// Der Kern: nicht der erste gewinnt, sondern der vollstaendigste Stand. Der
// erste Indexer kannte die Sprache nicht, der zweite schon.
pruefe('Die Sprache kommt vom zweiten', $doppelt['sprachen'], ['de', 'en']);
pruefe('Und gilt nicht mehr als unbekannt', $doppelt['sprache_geraten'], false);
// Die Adresse zum Holen muss beim ersten bleiben: sie funktioniert nur mit
// dessen Zugang.
pruefe('Geholt wird beim ersten', str_contains($doppelt['download'], 'eins.test'), true);

pruefe('Was nur einer hat, steht trotzdem da',
    $nachTitel('NUR2') !== null, true);
pruefe('Und ohne Zweitfundstelle',
    $nachTitel('NUR2')['auch_bei'], []);

// Gleicher Name, ganz andere Groesse: zwei verschiedene Beitraege, beide
// gehoeren in die Liste. Ohne Groessenpruefung waere der kleinere verschwunden.
$stumm = array_values(array_filter($zusammen,
    static fn (array $t): bool => str_contains($t['titel'], 'STUMM')));
pruefe('Verschiedene Grössen bleiben getrennt', count($stumm), 2);

// --- 7a Titel mit fuehrendem Artikel ---------------------------------------

echo "\n== 7a Titel, die mit einem Artikel beginnen\n";

// Der Fehler, der «The A-Crew» unbrauchbar machte: der bereinigte Titel wurde
// beim Anlegen nach einer anderen Regel gebildet als beim Abgleich. Der Artikel
// blieb stehen ("theacrew"), gesucht wurde ohne ("acrew") — und der Griff
// scheiterte mit «Der Name weicht zu stark ab».
$parser = new \App\Parser\ReleaseParser();

foreach (['The A-Crew', 'A Perfect Detour', 'Das Boot', 'Die Hard', 'An American Tail'] as $titel) {
    $probeId = $database->insert('media_item', [
        'media_type' => 'movie', 'title' => $titel,
        'sort_title' => mb_strtolower($titel, 'UTF-8'),
        'clean_title' => $parser->normaliseForMatching($titel),
        'quality_profile_id' => $profilId, 'monitored' => 1,
    ]);
    $database->insert('media_unit', ['item_id' => $probeId, 'monitored' => 1]);

    $abgelegt = (string) $database->scalar('SELECT clean_title FROM media_item WHERE id = ?', [$probeId]);

    pruefe(
        sprintf('«%s» wird so abgelegt, wie der Abgleich sucht', $titel),
        $abgelegt,
        $parser->normaliseForMatching($titel)
    );

    $database->execute('DELETE FROM media_item WHERE id = ?', [$probeId]);
}

// «Answer» beginnt mit "an", ist aber kein Artikel: ohne Leerzeichen dahinter
// darf nichts abgeschnitten werden.
pruefe('«Answer» bleibt unangetastet', $parser->normaliseForMatching('Answer'), 'answer');
pruefe('«Anna» auch', $parser->normaliseForMatching('Anna'), 'anna');
pruefe('«Theodore» auch', $parser->normaliseForMatching('Theodore'), 'theodore');

// --- 7  Ein Fehlschlag darf nicht unsichtbar bleiben ------------------------

echo "\n== 7  Fehlgeschlagener Download macht den Eintrag sichtbar\n";

$database->execute('UPDATE media_item SET im_zulauf = 1 WHERE id = ?', [$itemId]);
$database->execute("UPDATE queue_item SET status = 'downloading' WHERE id = ?", [$auftrag['id']]);

$zweiter = new TestbarerAbgleich($database, $config, new Logger($database, 'test', false));
$zweiter->fake = new FakeUsenetHttp();
$zweiter->fake->reportFailed((string) $auftrag['download_id'], $releaseName, 'Kaputte Beitraege');

$fehlId = $database->insert('command', ['name' => 'CheckDownloads', 'status' => 'started']);
$zweiter->run([], new TaskProgress($database, $fehlId));

pruefe('Der Auftrag gilt als fehlgeschlagen',
    (string) $database->scalar('SELECT status FROM queue_item WHERE id = ?', [$auftrag['id']]),
    'failed');
pruefe('Und der Eintrag ist wieder sichtbar',
    (int) $database->scalar('SELECT im_zulauf FROM media_item WHERE id = ?', [$itemId]), 0);

// Aufraeumen: der Testeintrag darf den naechsten Lauf nicht stoeren.
$database->execute('DELETE FROM media_item WHERE id = ?', [$itemId]);
exec('rm -rf /tmp/downloads ' . escapeshellarg($pfad));


// --- 8  Staffelauswahl ------------------------------------------------------

echo "\n== 8  Eine Serie mit ausgewählten Folgen aufnehmen\n";

// Der Kern: geholt wird nicht das angeklickte Release, sondern es entsteht ein
// Eintrag, in dem genau die gewaehlten Folgen ueberwacht sind. Danach sucht
// Foyer selbst — damit greifen Qualitaetsprofil, Sprachfilter und
// Staffelpakete, was beim Griff nach einem einzelnen Release nicht der Fall
// waere.
final class AbgleichMitDoppel extends \App\Task\Handler\RefreshMetadataTask
{
    protected function httpClient(): \App\Core\HttpClientInterface
    {
        return new \App\Testing\FakeTmdbHttp();
    }
}

$config->saveSetting('tmdb_api_key', 'test');
$config->saveSetting('metadata_provider_series', 'tmdb');
$config->saveSetting('metadata_fallback_series', '');

// Die vorhandene Serie benutzen: eine zweite mit derselben Kennung liefe in
// die Eindeutigkeitsregel auf tvdb_id — und das waere ein Fehler im Test, der
// wie einer im Programm aussaehe.
$serieId = (int) $database->scalar(
    "SELECT id FROM media_item WHERE media_type = 'series' AND metadata_id = '70523' LIMIT 1"
);

if ($serieId === 0) {
    $serieId = $database->insert('media_item', [
        'media_type' => 'series', 'title' => 'Damm', 'sort_title' => 'damm',
        'clean_title' => 'damm', 'year' => 2017,
        'metadata_source' => 'tmdb', 'metadata_id' => '70523',
        'quality_profile_id' => 1, 'root_folder_id' => 1, 'monitored' => 1,
        'added_at' => date('Y-m-d H:i:s'),
    ]);
}

$auftragId = $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started']);

(new AbgleichMitDoppel($database, $config, new \App\Core\Logger($database, 'test', false)))
    ->run(['item_id' => $serieId, 'ueberwache' => ['1:1', '1:3']],
          new \App\Task\TaskProgress($database, $auftragId));

$stand = [];

foreach ($database->all(
    'SELECT g.number AS s, u.number AS f, u.monitored
       FROM media_unit u JOIN media_group g ON g.id = u.group_id
      WHERE u.item_id = ? ORDER BY g.number, u.number',
    [$serieId]
) as $z) {
    $stand[$z['s'] . ':' . $z['f']] = (int) $z['monitored'];
}

pruefe('Die Folgenstruktur entsteht', count($stand) > 5, true, count($stand) . ' Folgen');
pruefe('Die gewählten Folgen sind überwacht',
    [$stand['1:1'] ?? null, $stand['1:3'] ?? null], [1, 1]);
// Ohne dieses Ausschalten liefe die Suche ueber alles, was die Serie hergibt —
// die Auswahl waere dann eine Zierde.
pruefe('Die übrigen sind es nicht',
    [$stand['1:2'] ?? null, $stand['1:4'] ?? null], [0, 0]);
// Extras kommen bei TMDB als Staffel 0 und sind fast nie gemeint.
pruefe('Extras bleiben aus', $stand['0:1'] ?? 0, 0);

pruefe('Die Suche wird angestossen',
    (int) $database->scalar(
        "SELECT COUNT(*) FROM command
          WHERE name = 'SearchWanted' AND JSON_EXTRACT(body, '$.item_id') = ?",
        [$serieId]
    ), 1);

// Ein planmaessiger Lauf ohne Auswahl darf die Ueberwachung nicht anfassen.
$auftragId = $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started']);

(new AbgleichMitDoppel($database, $config, new \App\Core\Logger($database, 'test', false)))
    ->run(['item_id' => $serieId], new \App\Task\TaskProgress($database, $auftragId));

pruefe('Ein Lauf ohne Auswahl ändert nichts daran',
    (int) $database->scalar(
        'SELECT u.monitored FROM media_unit u JOIN media_group g ON g.id = u.group_id
          WHERE u.item_id = ? AND g.number = 1 AND u.number = 2',
        [$serieId]
    ), 0);

$database->execute("DELETE FROM command WHERE name = 'SearchWanted'");

echo "\n";

// --- 9  Trefferliste mit Urteil und Rückfallprofil --------------------------

echo "\n== 9  Die Trefferliste beurteilt, was sie zeigt\n";

// Die Liste zeigte, WAS es gibt, aber nicht, was davon taugt — dabei weiss
// Foyer das genau: es entscheidet ja selbst, wenn es automatisch sucht.
$beurteile = new ReflectionMethod(\App\Web\Controller\QueueController::class, 'beurteile');

$leer = (new ReflectionClass(\App\Web\Controller\QueueController::class))->newInstanceWithoutConstructor();
$dbFeld = (new ReflectionClass(\App\Web\Controller\QueueController::class))
    ->getParentClass()->getProperty('database');
$dbFeld->setValue($leer, $database);

$uhd = new \App\Domain\QualityProfile(
    $database->one("SELECT * FROM quality_profile WHERE name = 'Ultra-HD'"), $database
);

// WICHTIG: 'erkannt' traegt den BEREINIGTEN Titel, also «Test» — nicht
// «Test S03E01». Staffel und Folge stehen in eigenen Feldern. Der erste
// Anlauf dieses Tests schrieb «Test S03E01» in 'erkannt', weil die
// Gruppierung es von dort las; mit echten Daten traf sie nie, und jedes
// Serienrelease landete unter «Komplettpakete». Ein Test, der sich seine
// Eingabe passend macht, prueft nichts.
$mach = static fn (string $q, int $rang, array $spr, ?int $staffel, array $folgen): array => [
    'titel' => sprintf('Test.%s%s.%s', $staffel === null ? '' : 'S' . sprintf('%02d', $staffel),
        $folgen === [] ? '' : 'E' . sprintf('%02d', $folgen[0]), $q),
    'erkannt' => 'Test', 'media_type' => 'series',
    'staffel' => $staffel, 'folgen_nr' => $folgen, 'volle_staffel' => $staffel !== null && $folgen === [],
    'qualitaet' => $q, 'qualitaet_rang' => $rang, 'revision' => 1, 'sprachen' => $spr,
    'qualitaet_id' => (int) $database->scalar('SELECT quality_id FROM quality_definition WHERE title = ?', [$q]),
    'sprache_passt' => true,
    'groesse' => 5_000_000_000, 'alter' => 9, 'indexer' => 'A', 'auch_bei' => [],
    'im_bestand' => false, 'jahr' => 2022, 'guid' => 'g', 'download' => 'd', 'indexer_id' => 1,
];

$beurteilt = $beurteile->invoke($leer, [
    $mach('WEBDL-1080p', 21, ['de'], 3, [1]),    // nicht im Profil
    $mach('WEBDL-2160p', 28, ['de'], 3, [2]),    // erlaubt, unter der Schwelle
    $mach('Remux-2160p', 30, ['de'], 3, [3]),    // erfüllt das Profil
    $mach('Remux-2160p', 30, ['de'], 2, []),     // Staffelpaket
    $mach('Remux-2160p', 30, ['de'], null, []),  // Komplettpaket
], $uhd);

pruefe('Was das Profil nicht erlaubt, heisst «aus»', $beurteilt[0]['urteil'], 'aus');
// Erlaubt, aber noch nicht die Wunschqualitaet: genau der Fall, den ein
// Rueckfallprofil erzeugt.
pruefe('Erlaubt, aber unter der Schwelle', $beurteilt[1]['urteil'], 'unter');
pruefe('Und was passt, heisst «gut»', $beurteilt[2]['urteil'], 'gut');

// Ohne Gruppierung stehen Komplettpakete, Staffeln und Einzelfolgen
// durcheinander, und man scrollt an allem vorbei.
pruefe('Einzelfolgen kommen in ihre Staffelgruppe',
    $beurteilt[0]['abschnitt'], 'Staffel 3 · Einzelfolgen');
pruefe('Staffelpakete in ihre eigene', $beurteilt[3]['abschnitt'], 'Staffel 2 · Staffelpakete');
pruefe('Und Komplettpakete nach oben', $beurteilt[4]['abschnitt'], 'Komplettpakete');
// Der Inhaltsblock heisst 'abschnitt' und nicht 'gruppe': unter 'gruppe' steht
// die Releasegruppe, und die war eine Fassung lang ueberschrieben.
pruefe('Die Releasegruppe bleibt unangetastet',
    array_key_exists('gruppe', $beurteilt[0]) && $beurteilt[0]['gruppe'] === 'Staffel 3 · Einzelfolgen',
    false);
pruefe('Eine Folge trägt ihre Kennung', $beurteilt[0]['folge'], 'S03E01');
pruefe('Ein Paket nicht', $beurteilt[3]['folge'], null);

// Genau eines wird empfohlen — und zwar das beste, das das Profil erfüllt.
$empfohlen = array_filter($beurteilt, static fn (array $t): bool => $t['empfohlen'] ?? false);

pruefe('Genau ein Treffer wird empfohlen', count($empfohlen), 1);
pruefe('Und er erfüllt das Profil', reset($empfohlen)['urteil'], 'gut');

echo "\n== 9b Ein Profil mit Rückfall braucht kein zweites\n";

// «Ich will UHD, aber wenn es keins gibt, nimm 1080p» fuehrt regelmaessig zu
// zwei Profilen, zwischen denen man dann eine Rangfolge sucht. Die braucht es
// nicht: EIN Profil, das beide Bereiche erlaubt.
$stufen = [];

foreach ($database->all('SELECT quality_id, rank FROM quality_definition ORDER BY rank') as $z) {
    $stufen[(int) $z['quality_id']] = (int) $z['rank'];
}

$items = [];

foreach ($stufen as $id => $rang) {
    $items[] = ['quality_id' => $id, 'allowed' => $rang >= $stufen[14] && $rang <= $stufen[21]];
}

$rfId = $database->insert('quality_profile', [
    'name' => 'Prüfprofil mit Rückfall', 'cutoff_quality_id' => 21,
    'upgrade_allowed' => 1, 'items' => json_encode($items),
]);

$rf = new \App\Domain\QualityProfile(
    $database->one('SELECT * FROM quality_profile WHERE id = ?', [$rfId]), $database
);

pruefe('1080p ist erlaubt', $rf->isAllowed(14), true);
pruefe('2160p auch', $rf->isAllowed(21), true);
// Ohne Aufwertung bliebe es bei der ersten Fassung — dann waere der ganze
// Rueckfall sinnlos.
pruefe('Aufwertung ist an', $rf->upgradeAllowed(), true);
// Der entscheidende Punkt: 1080p gilt als noch nicht am Ziel.
pruefe('1080p erreicht die Wunschqualität nicht', $rf->cutoffMet(14), false);
pruefe('2160p schon', $rf->cutoffMet(21), true);

$database->execute('DELETE FROM quality_profile WHERE id = ?', [$rfId]);


// --- 9c Sprache: beide Quellen, und nichts verschwindet stillschweigend -----

echo "\n== 9c Die Sprache kommt aus beiden Quellen\n";

// Manche Indexer tragen bei sehr vielen Beitraegen «English» ein — die Sprache des
// Originals —, waehrend der Name «German.DL» sagt, also eine deutsche Tonspur
// dazu. Solange der Indexer Vorrang hatte und der Name nur einsprang, wenn er
// schwieg, flog jedes deutsche Release raus, sobald im Profil Deutsch
// zwingend war. Die Seite meldete dann «Kein Indexer hat etwas geliefert».
$vereint = \App\Parser\Sprache::zusammen(['en'], 'Rancher.S03E01.German.DL.2160p.WEB.h265-FOO');

pruefe('Indexer und Name werden vereint', $vereint['sprachen'], ['en', 'de']);
pruefe('Und die Herkunft steht dabei', $vereint['herkunft'], 'beide');
pruefe('Nur der Name reicht auch',
    \App\Parser\Sprache::zusammen([], 'Rancher.S03E01.German.DL.1080p')['herkunft'], 'name');
pruefe('Sagt keiner etwas, bleibt es unbekannt',
    \App\Parser\Sprache::zusammen([], 'Rancher.S03E01.1080p.WEB.h264')['sprachen'], []);

// Und der Fall, um den es geht: Deutsch zwingend, Indexer sagt Englisch.
pruefe('Ein «German.DL» erfüllt ein deutsches Profil',
    \App\Parser\Sprache::passt($vereint['sprachen'], ['de']), true);
pruefe('Ein französisches Release nicht',
    \App\Parser\Sprache::passt(
        \App\Parser\Sprache::zusammen(['en'], 'Rancher.S03E02.FRENCH.1080p')['sprachen'], ['de']),
    false);

// Was die Sprache verfehlt, bleibt in der Liste stehen und traegt seinen
// Grund. Frueher wurde es vor der Anzeige weggeworfen — und wer nur solche
// Treffer hatte, sah eine leere Seite und keinen Hinweis, woran es lag.
$mitSprache = static function (array $t, bool $passt): array {
    $t['sprache_passt'] = $passt;

    return $t;
};

$deutsch = new \App\Domain\QualityProfile(
    ['id' => 0, 'name' => 'Deutschpflicht', 'cutoff_quality_id' => 21,
     'upgrade_allowed' => 1, 'languages' => 'de', 'language_required' => 1,
     'items' => $database->scalar("SELECT items FROM quality_profile WHERE name = 'Ultra-HD'")],
    $database
);

$mitUrteil = $beurteile->invoke($leer, [
    $mitSprache($mach('Remux-2160p', 30, ['en', 'de'], 3, [1]), true),
    $mitSprache($mach('Remux-2160p', 30, ['en', 'fr'], 3, [2]), false),
], $deutsch);

pruefe('Das deutsche Release wird nicht bemängelt', $mitUrteil[0]['urteil'], 'gut');
pruefe('Das französische bleibt stehen', count($mitUrteil), 2);
pruefe('Und traegt das Urteil «sprache»', $mitUrteil[1]['urteil'], 'sprache');
pruefe('Mit einem Grund, der beide Seiten nennt',
    str_contains($mitUrteil[1]['urteiltext'], 'verlangt'), true);

echo "\n== 9d Der Datenblock der Seite haelt auch kaputte Namen aus\n";

// Zwei Fallen, die sich nur bei echten Daten zeigen: ein ungueltiges Byte im
// Releasenamen laesst json_encode false zurueckgeben — der Block ist dann
// leer, JSON.parse bricht ab, und die Seite meldet «60 Treffer» und zeigt
// nichts. Und ein «</script>» im Namen beendet den Block mitten im JSON.
$alsJson = new ReflectionMethod(\App\Web\Controller\QueueController::class, 'alsJson');

$kaputt = $alsJson->invoke($leer, [['titel' => "Rancher.S03E01.Gr\xFCn.German"]]);

pruefe('Ein ungültiges Byte macht die Liste nicht unlesbar',
    is_array(json_decode($kaputt, true)), true);

$skript = $alsJson->invoke($leer, [['titel' => 'Rancher</script><script>böse()']]);

pruefe('Und «</script>» im Namen bricht den Block nicht auf',
    str_contains($skript, '</script>'), false);
pruefe('Der Name bleibt dabei erhalten',
    json_decode($skript, true)[0]['titel'], 'Rancher</script><script>böse()');


// --- 9e Auch die selbsttaetige Suche fragt beide Quellen --------------------

echo "\n== 9e Die selbsttätige Suche lehnt kein «German.DL» mehr ab\n";

// Derselbe Fehler steckte im Entscheidungsweg: dort hatte der Indexer
// ebenfalls Vorrang. Wer Deutsch zwingend verlangte, bekam von der
// selbsttaetigen Suche nichts mehr geholt, sobald der Indexer «English» meldet.
// Hier faellt es noch weniger auf als unter Entdecken: es sieht ja niemand zu.
$spracheStimmt = new ReflectionMethod(\App\Decision\Specifications::class, 'spracheStimmt');

$spezifikationen = new \App\Decision\Specifications($database, $config);

$kandidat = static function (string $name, array $ausIndexer): \App\Decision\ReleaseCandidate {
    return new \App\Decision\ReleaseCandidate(
        new \App\Indexer\ReleaseInfo(
            title: $name, downloadUrl: 'd', guid: 'g', size: 5_000_000_000,
            publishedAt: new DateTimeImmutable('-3 days'), indexerId: 1, indexerName: 'A',
            sprachen: $ausIndexer,
        ),
        (new \App\Parser\ReleaseParser())->parse($name),
        ['id' => 1, 'media_type' => 'series'],
        [],
        [],
    );
};

$deutschPflicht = new \App\Domain\QualityProfile(
    ['id' => 0, 'name' => 'Deutschpflicht', 'cutoff_quality_id' => 21,
     'upgrade_allowed' => 1, 'languages' => 'de', 'language_required' => 1,
     'items' => $database->scalar("SELECT items FROM quality_profile WHERE name = 'Ultra-HD'")],
    $database
);

pruefe('Indexer sagt Englisch, Name sagt German.DL: kein Einwand',
    $spracheStimmt->invoke($spezifikationen,
        $kandidat('Rancher.S03E01.German.DL.2160p.WEB.h265-FOO', ['en']), $deutschPflicht),
    null);

$einwand = $spracheStimmt->invoke($spezifikationen,
    $kandidat('Rancher.S03E02.FRENCH.1080p.WEB.h264-FOO', ['en']), $deutschPflicht);

pruefe('Ein französisches Release wird weiter abgelehnt', $einwand !== null, true);

// Unbekannt bleibt hier ein Ablehnungsgrund: es sieht niemand zu.
pruefe('Und ohne jede Angabe ebenfalls',
    $spracheStimmt->invoke($spezifikationen,
        $kandidat('Rancher.S03E03.1080p.WEB.h264-FOO', []), $deutschPflicht) !== null,
    true);


// --- 9f Ein Profil loeschen heisst, seine Eintraege mitzunehmen -------------

echo "\n== 9f Ein benutztes Profil lässt sich entfernen\n";

// Vorher endete das mit «Dieses Profil benutzen noch 42 Eintraege», und danach
// stand man genauso da wie davor: wer sein Profil ersetzt hatte, musste jeden
// Eintrag von Hand umstellen, bevor er das alte loswurde.
$alt = $database->insert('quality_profile', [
    'name' => 'Zu ersetzen', 'cutoff_quality_id' => 21, 'upgrade_allowed' => 1,
    'items' => $database->scalar("SELECT items FROM quality_profile WHERE name = 'Ultra-HD'"),
]);
$neu = $database->insert('quality_profile', [
    'name' => 'Nachfolger', 'cutoff_quality_id' => 21, 'upgrade_allowed' => 1,
    'items' => $database->scalar("SELECT items FROM quality_profile WHERE name = 'Ultra-HD'"),
]);

// Der Ausgangszustand wird gemerkt, sonst laesst sich das Aufraeumen nicht
// zurueckdrehen: der Fremdschluessel auf quality_profile ist RESTRICT, ein
// Profil mit Eintraegen laesst sich gar nicht loeschen.
$vorher = $database->all('SELECT id, quality_profile_id FROM media_item LIMIT 2');

$database->execute(
    'UPDATE media_item SET quality_profile_id = ? WHERE id IN (?, ?)',
    [$alt, (int) $vorher[0]['id'], (int) $vorher[1]['id']]
);

$benutzt = (int) $database->scalar(
    'SELECT COUNT(*) FROM media_item WHERE quality_profile_id = ?', [$alt]);

pruefe('Zwei Einträge hängen am alten Profil', $benutzt, 2);

// Die Uebernahme ist der eigentliche Punkt: die Eintraege duerfen nicht ohne
// Profil dastehen, sonst sucht Foyer fuer sie nach nichts mehr.
$database->execute(
    'UPDATE media_item SET quality_profile_id = ? WHERE quality_profile_id = ?', [$neu, $alt]);
$database->execute('DELETE FROM quality_profile WHERE id = ?', [$alt]);

pruefe('Nach der Übernahme hängen sie am neuen',
    (int) $database->scalar('SELECT COUNT(*) FROM media_item WHERE quality_profile_id = ?', [$neu]),
    2);
pruefe('Und keiner steht ohne Profil da',
    (int) $database->scalar('SELECT COUNT(*) FROM media_item WHERE quality_profile_id IS NULL'), 0);
pruefe('Das alte Profil ist weg',
    $database->one('SELECT id FROM quality_profile WHERE id = ?', [$alt]), null);

// Zurueck auf den Ausgangszustand, sonst haengen die Eintraege an einem
// Profil, das gleich verschwinden soll.
foreach ($vorher as $zeile) {
    $database->execute('UPDATE media_item SET quality_profile_id = ? WHERE id = ?',
        [(int) $zeile['quality_profile_id'], (int) $zeile['id']]);
}

$database->execute('DELETE FROM quality_profile WHERE id = ?', [$neu]);

pruefe('Und das Aufräumen hinterlässt keine Reste',
    (int) $database->scalar('SELECT COUNT(*) FROM quality_profile WHERE name IN (?, ?)',
        ['Zu ersetzen', 'Nachfolger']), 0);

echo "\n== 9g Die Suche sagt, wer wie viel geliefert hat\n";

// «Kein Indexer hat etwas geliefert» sah genauso aus wie «alles
// herausgefiltert». Wer den Unterschied nicht sieht, sucht den Fehler an der
// falschen Stelle — erst beim Indexer, dann bei den Kategorien, dabei lag es
// am Sprachfilter.
// Dieselben zwei Indexer wie oben: einer liefert drei Meldungen, der andere
// zwei, einer davon liegt bei beiden.
$mitAuskunft = (new ReleaseSuche($database, $config, new ZweiIndexerHttp()))->frei('Film', null);

pruefe('Die Suche gibt eine Auskunft je Indexer', count($mitAuskunft['auskunft']), 2);
pruefe('Sie nennt den ersten', $mitAuskunft['auskunft'][0]['indexer'], 'Erster');
// Die Zahl ist die der gelieferten Beitraege, nicht die der angezeigten
// Treffer: genau der Unterschied, um den es geht. Fuenf Meldungen, vier
// Treffer, weil einer doppelt liegt.
pruefe('Und was er geschickt hat', $mitAuskunft['auskunft'][0]['beitraege'], 2);
pruefe('Der zweite ebenso', $mitAuskunft['auskunft'][1]['beitraege'], 3);
pruefe('Angezeigt werden trotzdem vier', count($mitAuskunft['treffer']), 4);
// Ohne Einschraenkung auf eine Art wird auch keine Kategorie gefragt.
pruefe('Ohne gewählte Art steht «alle» als Kategorie',
    $mitAuskunft['auskunft'][0]['kategorien'], 'alle');


// --- 9h Die Oberkategorie allein genuegt nicht -----------------------------

echo "\n== 9h Unterkategorien werden mitgeschickt\n";

/*
 * Der Grund, warum «Rancher» nichts fand, obwohl beide Indexer die Serie
 * fuehren: Foyer fragte «cat=5000» und bekam null Beitraege.
 *
 * Viele Newznab-Gegenstellen loesen eine Oberkategorie nicht auf. Ein Beitrag
 * in 5045 (UHD) liegt fuer sie nicht in 5000, und der Filter trifft nichts.
 * Dieses Doppel verhaelt sich genauso: es antwortet nur, wenn eine
 * Unterkategorie mitgeschickt wurde.
 */
final class OhneAufloesungHttp extends \App\Testing\NurGetHttp
{
    public array $gefragt = [];

    public function __construct(private readonly bool $mitCaps = true)
    {
    }

    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        if (($query['t'] ?? '') === 'caps') {
            if (!$this->mitCaps) {
                return new \App\Core\HttpResponse(404, '', 'text/plain');
            }

            return new \App\Core\HttpResponse(200,
                '<?xml version="1.0"?><caps><server title="Doppel"/><categories>'
                . '<category id="5000" name="TV"><subcat id="5040" name="HD"/>'
                . '<subcat id="5045" name="UHD"/></category></categories></caps>',
                'application/xml');
        }

        $this->gefragt[] = (string) ($query['cat'] ?? '');
        $kategorien      = explode(',', (string) ($query['cat'] ?? ''));
        $items           = '';

        if (in_array('5045', $kategorien, true)) {
            $items = \App\Testing\NewznabRss::eintrag('Rancher.S03E01.German.DL.2160p.WEB.h265-FOO', 'g1', 'http://x/1',
                9_000_000_000, [], '-10 days');
        }

        return \App\Testing\NewznabRss::feed($items);
    }
}

$database->execute('DELETE FROM indexer');
$database->insert('indexer', ['name' => 'Ohne Auflösung', 'implementation' => 'newznab',
    'priority' => 10, 'settings' => json_encode(['url' => 'https://drei.test', 'api_key' => 'c'])]);

$mitCaps  = new OhneAufloesungHttp();
$befundKat = (new ReleaseSuche($database, $config, $mitCaps))
    ->frei('Rancher', \App\Domain\MediaType::Series);

pruefe('Die Unterkategorien aus caps werden gefragt',
    $befundKat['auskunft'][0]['kategorien'], '5000,5040,5045');
pruefe('Und damit kommt der Beitrag an', count($befundKat['treffer']), 1);

// Antwortet der Indexer nicht auf caps, bleibt die uebliche Aufteilung — und
// die enthaelt 5045 ebenfalls. Eine Suche darf an einem fehlenden
// caps-Dokument nicht scheitern.
$ohneCaps = new OhneAufloesungHttp(false);
$befundOhne = (new ReleaseSuche($database, $config, $ohneCaps))
    ->frei('Rancher', \App\Domain\MediaType::Series);

pruefe('Ohne caps greift die übliche Aufteilung',
    str_contains($befundOhne['auskunft'][0]['kategorien'], '5045'), true);
pruefe('Und der Beitrag kommt trotzdem an', count($befundOhne['treffer']), 1);
pruefe('Die Oberkategorie bleibt dabei',
    str_starts_with($befundOhne['auskunft'][0]['kategorien'], '5000'), true);


// --- 9h2 Filme nach Sprache getrennt ---------------------------------------

echo "\n== 9h2 Filme nach Sprache getrennt: alle Hauptkategorien im Tausend\n";

/*
 * Manche Indexer fuehren Filme in eigenen Baeumen je Sprache: «2000 Movies»,
 * «2100 Movies - DE», «2200 Movies - ES». Ein rein deutsches Release liegt nur
 * in 2140 und kam nie an, solange Foyer nur 2000 samt Unterkategorien fragte.
 * Dieses Doppel antwortet nur, wenn 2140 mitgeschickt wird.
 */
final class SprachbaumHttp extends \App\Testing\NurGetHttp
{
    public int $capsAbrufe = 0;

    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        if (($query['t'] ?? '') === 'caps') {
            $this->capsAbrufe++;

            return new \App\Core\HttpResponse(200,
                '<?xml version="1.0"?><caps><categories>'
                . '<category id="2000" name="Movies"><subcat id="2040" name="HD"/></category>'
                . '<category id="2100" name="Movies - DE"><subcat id="2140" name="HD"/><subcat id="2145" name="UHD"/></category>'
                . '<category id="3000" name="Audio"><subcat id="3010" name="MP3"/></category>'
                . '<category id="5000" name="TV"><subcat id="5040" name="HD"/></category>'
                . '<category id="5100" name="TV - DE"><subcat id="5140" name="HD"/></category>'
                . '</categories></caps>',
                'application/xml');
        }

        $items = '';

        if (in_array('2140', explode(',', (string) ($query['cat'] ?? '')), true)) {
            $items = \App\Testing\NewznabRss::eintrag('Stormy.Night.2-Eine.eisige.Ueberraschung.2026.German.MIC.Dubbed.1080p.TS.x264-GRP',
                'vn2', 'http://x/vn2', 6_260_000_000, ['category' => 2140], '-2 days');
        }

        return \App\Testing\NewznabRss::feed($items);
    }
}

array_map('unlink', glob(dirname(__DIR__) . '/var/cache/caps-*.json') ?: []);
$database->execute('DELETE FROM indexer');
$baumId = (int) $database->insert('indexer', ['name' => 'Sprachbaum', 'implementation' => 'newznab',
    'priority' => 10, 'settings' => json_encode(['url' => 'https://vier.test', 'api_key' => 'd'])]);

$baum      = new SprachbaumHttp();
$befundBaum = (new ReleaseSuche($database, $config, $baum))->frei('Stormy Night 2', \App\Domain\MediaType::Movie);

pruefe('Filme: auch die deutschen Kategorien werden gefragt',
    $befundBaum['auskunft'][0]['kategorien'], '2000,2040,2100,2140,2145');
pruefe('Und das rein deutsche Release kommt an', count($befundBaum['treffer']), 1);
pruefe('Audio gehört nicht dazu', str_contains($befundBaum['auskunft'][0]['kategorien'], '3010'), false);

$befundSerie = (new ReleaseSuche($database, $config, $baum))->frei('Irgendwas', \App\Domain\MediaType::Series);
pruefe('Serien ebenso: 5000 und 5100 samt Unterkategorien',
    $befundSerie['auskunft'][0]['kategorien'], '5000,5040,5100,5140');

// So stand ein caps-Eintrag bis 0.8.27 in der Ablage: nur 2000, ohne Stand.
file_put_contents(dirname(__DIR__) . "/var/cache/caps-$baumId.json",
    json_encode(['kategorien' => ['movie' => [2000, 2040]], 'wege' => [], 'max' => 100]));
$neuGeholt = new SprachbaumHttp();
$befundAlt = (new ReleaseSuche($database, $config, $neuGeholt))->frei('Stormy Night 2', \App\Domain\MediaType::Movie);
pruefe('Ein gemerkter Eintrag von vorher wird einmal neu geholt',
    [$neuGeholt->capsAbrufe, $befundAlt['auskunft'][0]['kategorien']], [1, '2000,2040,2100,2140,2145']);
$befundDanach = (new ReleaseSuche($database, $config, $neuGeholt))->frei('Stormy Night 2', \App\Domain\MediaType::Movie);
pruefe('Danach gilt der neue Eintrag, ohne neuen Abruf',
    [count($befundDanach['treffer']), $neuGeholt->capsAbrufe], [1, 1]);
array_map('unlink', glob(dirname(__DIR__) . '/var/cache/caps-*.json') ?: []);


// --- 9i Ein Fehler des Indexers ist kein leeres Ergebnis -------------------

echo "\n== 9i Was der Indexer meldet, steht auch da\n";

/*
 * Newznab meldet Fehler als Wurzelelement:
 *
 *     <error code="100" description="Incorrect user credentials"/>
 *
 * Foyer suchte nur nach einem Kindelement dieses Namens. Damit fiel die
 * haeufigste Form durch: kein Fehler erkannt, keine Meldung, keine Beitraege
 * — und in der Anzeige stand «0 Beitraege», genau wie bei einem Indexer, der
 * zum Begriff nichts hat. Ein abgelehnter Schluessel sah aus wie ein leeres
 * Suchergebnis, und man sucht dann tagelang am falschen Ende.
 */
final class MeldenderIndexerHttp extends \App\Testing\NurGetHttp
{
    public function __construct(private readonly string $form)
    {
    }

    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        if (($query['t'] ?? '') === 'caps') {
            return new \App\Core\HttpResponse(404, '', 'text/plain');
        }

        $koerper = $this->form === 'wurzel'
            ? '<?xml version="1.0"?><error code="100" description="Incorrect user credentials"/>'
            : '<?xml version="1.0"?><rss version="2.0"><error code="500" description="Request limit reached"/></rss>';

        return new \App\Core\HttpResponse(200, $koerper, 'application/xml');
    }
}

$database->execute('DELETE FROM indexer');
$database->insert('indexer', ['name' => 'Meldender', 'implementation' => 'newznab',
    'priority' => 10, 'settings' => json_encode(['url' => 'https://vier.test', 'api_key' => 'x'])]);

$abgelehnt = (new ReleaseSuche($database, $config, new MeldenderIndexerHttp('wurzel')))
    ->frei('Rancher', \App\Domain\MediaType::Series);

pruefe('Der abgelehnte Schlüssel steht in der Auskunft',
    $abgelehnt['auskunft'][0]['meldung'], 'Incorrect user credentials');
pruefe('Und nicht als «0 Beiträge» getarnt',
    count($abgelehnt['fehler']) === 1
        && str_contains($abgelehnt['fehler'][0], 'Incorrect user credentials')
        && str_contains($abgelehnt['fehler'][0], 'API-Schlüssel'), true);
pruefe('Eine Absage legt den Indexer still',
    (int) $database->scalar('SELECT COUNT(*) FROM indexer WHERE disabled_till > NOW()'), 1);

// Die Absage oben hat ihn stillgelegt; fuer die zweite Form wieder frei.
$database->execute('UPDATE indexer SET disabled_till = NULL');

// Die andere Form, als Kindelement, wurde schon vorher erkannt und muss es
// bleiben.
$erschoepft = (new ReleaseSuche($database, $config, new MeldenderIndexerHttp('kind')))
    ->frei('Rancher', \App\Domain\MediaType::Series);

pruefe('Auch die Form als Kindelement wird gelesen',
    $erschoepft['auskunft'][0]['meldung'], 'Request limit reached, ausgesetzt');

// Der Weg eines NNTmux-Indexers: er schickt den Fehler mit HTTP 401. Frueher
// kam davon nur «HTTP 401» an, und der Indexer galt danach als gesund.
$database->execute('UPDATE indexer SET disabled_till = NULL');
$mitStatus = new class extends \App\Testing\NurGetHttp {
    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        return ($query['t'] ?? '') === 'caps'
            ? new \App\Core\HttpResponse(404, '', 'text/plain')
            : new \App\Core\HttpResponse(401,
                '<?xml version="1.0"?><error code="100" description="Invalid API key"/>', 'application/xml');
    }
};
$mit401 = (new ReleaseSuche($database, $config, $mitStatus))->frei('Rancher', \App\Domain\MediaType::Series);

pruefe('HTTP 401 mit Fehlerdokument: der Grund kommt an',
    str_contains($mit401['fehler'][0] ?? '', 'Fehler 100: Invalid API key'), true);
pruefe('Und steht in der Auskunft', $mit401['auskunft'][0]['meldung'] ?? null, 'Invalid API key');
pruefe('Und der Indexer wird stillgelegt',
    (int) $database->scalar('SELECT COUNT(*) FROM indexer WHERE disabled_till > NOW()'), 1);
$database->execute('UPDATE indexer SET disabled_till = NULL');


// --- 9j Die Protokollstufe ------------------------------------------------

echo "\n== 9j Wie viel ins Protokoll geht, ist einstellbar\n";

// Drei Stufen: Betrieb haelt nur fest, was schiefging; Ausfuehrlich dazu, was
// Foyer getan hat; Debug jede Abfrage samt Antwort. Letzteres ist zum
// Fehlersuchen da — ohne die abgeschickte Abfrage laesst sich von aussen nicht
// nachvollziehen, warum ein Indexer nichts liefert.
$stufenProbe = static function (?string $stufe) use ($database): array {
    $database->execute('DELETE FROM app_log');
    $database->execute('DELETE FROM config WHERE name = ?', ['log_level']);

    if ($stufe !== null) {
        $database->execute('INSERT INTO config (name, value) VALUES (?, ?)', ['log_level', $stufe]);
    }

    // Im Betrieb setzt Config die Schwelle beim Lesen der Einstellungen; hier
    // wird sie unmittelbar gesetzt, weil die Config in diesem Test schon
    // geladen ist und nicht noch einmal nachsieht.
    \App\Core\Logger::setzeSchwelle($stufe);

    $log = new \App\Core\Logger($database, 'probe');
    $log->debug('D');
    $log->info('I');
    $log->warn('W');
    $log->error('E');

    return array_column($database->all('SELECT level FROM app_log ORDER BY id'), 'level');
};

pruefe('Betrieb schreibt nur Warnungen und Fehler',
    $stufenProbe('betrieb'), ['warn', 'error']);
pruefe('Ausführlich nimmt dazu, was Foyer tut',
    $stufenProbe('ausfuehrlich'), ['info', 'warn', 'error']);
pruefe('Debug schreibt alles',
    $stufenProbe('debug'), ['debug', 'info', 'warn', 'error']);
pruefe('Ohne Einstellung gilt die mittlere Stufe',
    $stufenProbe(null), ['info', 'warn', 'error']);

// Auf der Debug-Stufe steht die Abfrage im Protokoll — aber ohne den
// Schluessel. Der gehoert nicht dorthin: das Protokoll wird kopiert und
// weitergereicht, wenn jemand bei einem Fehler hilft.
$database->execute('DELETE FROM app_log');
$database->execute('DELETE FROM config WHERE name = ?', ['log_level']);
$database->execute('INSERT INTO config (name, value) VALUES (?, ?)', ['log_level', 'debug']);
\App\Core\Logger::setzeSchwelle('debug');

$database->execute('DELETE FROM indexer');
$database->insert('indexer', ['name' => 'Redselig', 'implementation' => 'newznab',
    'priority' => 10, 'settings' => json_encode(['url' => 'https://fuenf.test', 'api_key' => 'geheim123'])]);

(new ReleaseSuche($database, $config, new OhneAufloesungHttp()))
    ->frei('Rancher', \App\Domain\MediaType::Series);

$zeilen = implode("\n", array_column(
    $database->all("SELECT message FROM app_log WHERE level = 'debug'"), 'message'));

pruefe('Die abgeschickte Abfrage steht im Protokoll',
    str_contains($zeilen, 'q=Rancher'), true);
pruefe('Mit den Kategorien, die gefragt wurden',
    str_contains($zeilen, 'cat=5000%2C5040%2C5045'), true);
pruefe('Und die Antwort mit ihrer Zahl',
    str_contains($zeilen, 'antwortete mit 1 Beitrag'), true);
pruefe('Der Schlüssel steht nirgends darin',
    str_contains($zeilen, 'geheim123'), false);

// Der Logger schlaegt die Stufe nicht selbst nach. Damit sie im Betrieb
// wirklich gilt, muessen Worker und Weboberflaeche sie beim Start setzen —
// ohne das bliebe es bei der mittleren Stufe, obwohl jemand ausdruecklich
// Debug eingestellt hat, und genau die gesuchten Zeilen fehlten.
foreach (['bin/worker.php', 'public/index.php'] as $einstieg) {
    pruefe(
        sprintf('%s setzt die Stufe beim Start', $einstieg),
        str_contains(
            (string) file_get_contents(dirname(__DIR__) . '/' . $einstieg),
            "setzeSchwelle(\$config->setting('log_level'))"
        ),
        true
    );
}

// Zurueck auf die Vorgabe, sonst schreiben die folgenden Pruefungen mit.
$database->execute('DELETE FROM config WHERE name = ?', ['log_level']);
\App\Core\Logger::setzeSchwelle(null);


// --- 9k Reihen und die Vorschau -------------------------------------------

echo "\n== 9k Ein Film weiss, zu welcher Reihe er gehört\n";

// Wer «Dorn» im Bestand hat, will meistens auch «Dorn: Part Two» — und ohne
// diese Angabe muesste er selbst darauf kommen, dass es ihn gibt.
$reiheClient = new \App\Metadata\TmdbClient(new \App\Testing\FakeTmdbHttp(), 'k');
$teilZwei    = $reiheClient->movie('693134');

// Die Zugehoerigkeit kommt aus dem Metadatenabgleich, und der laeuft alle
// zwoelf Stunden. Ein Film, der vor der Einfuehrung der Reihen aufgenommen
// wurde, haette sie erst nach dem naechsten Lauf — bis dahin fehlte das Band
// ohne jede Erklaerung.
$controllerQuelle = (string) file_get_contents(
    dirname(__DIR__) . '/src/Web/Controller/LibraryController.php'
);
$abReihe = substr($controllerQuelle, (int) strpos($controllerQuelle, 'private function reihe('), 6000);

pruefe('Ohne gespeicherte Reihe wird einmal nachgefragt',
    str_contains($abReihe, "\$this->filmdetails((int) \$item['tmdb_id'])"), true);
pruefe('Und das Ergebnis gleich eingetragen',
    str_contains($abReihe, 'UPDATE media_item SET collection_id = ?, collection_name = ?'), true);
// Nur fuer Filme: TMDB fuehrt fuer Serien keine Reihen.
pruefe('Nur für Filme',
    str_contains($abReihe, "(\$item['media_type'] ?? '') === 'movie'"), true);

// Ein Eintrag, der ueber Plex zugeordnet wurde, hat manchmal gar keine
// TMDB-Nummer: Plex nennt seinen eigenen Schluessel. Solche Eintraege galten im
// Band als «fehlt», obwohl die Datei danebenliegt — und es bot an, etwas
// aufzunehmen, das man laengst hat.
pruefe('Teile werden auch über Titel und Jahr erkannt',
    str_contains($abReihe, "clean_title = ? AND year = ?"), true);
pruefe('Und die fehlende Nummer wird nachgetragen',
    str_contains($abReihe, 'UPDATE media_item SET tmdb_id = ? WHERE id = ? AND tmdb_id IS NULL'), true);

pruefe('Die Reihe kommt aus dem Filmabruf mit',
    $teilZwei->reihe['name'] ?? null, 'Dorn Filmreihe');
pruefe('Ein Film ohne Reihe bleibt ohne',
    $reiheClient->movie('872585')->reihe, null);

$teile = $reiheClient->reihe(726871);

pruefe('Die Reihe nennt ihre Teile', count($teile), 3);
// Sortiert wird in Foyer, nicht von TMDB: das Doppel liefert sie absichtlich
// durcheinander.
pruefe('Nach Jahr sortiert', array_column($teile, 'year'), [2021, 2024, null]);
pruefe('Ein angekündigter Teil ohne Termin steht hinten',
    $teile[2]['title'], 'Dorn: Part Three');

// Und der Weg, einen fehlenden Teil aufzunehmen. Er legt den Eintrag an, holt
// die Metadaten und sucht — derselbe Weg wie beim Vormerken aus dem Kalender,
// nur ohne den Umweg ueber einen Termin.
$database->execute('DELETE FROM media_item WHERE tmdb_id = ?', [710113]);

$aufnehmen = new ReflectionMethod(\App\Web\Controller\QueueController::class, 'reiheAufnehmen');

pruefe('Es gibt einen Weg, einen Teil aufzunehmen', $aufnehmen->isPublic(), true);

$quelltext = (string) file_get_contents(
    dirname(__DIR__) . '/src/Web/Controller/QueueController.php'
);
$abAufnehmen = substr($quelltext, (int) strpos($quelltext, 'function reiheAufnehmen'), 3600);

pruefe('Zweimal geklickt ist kein Fehler',
    str_contains($abAufnehmen, '$schonDa[$tmdbId]'), true);

// Wer «Dorn» entdeckt, will selten genau einen der drei Teile. Deshalb nimmt
// derselbe Weg auch eine Liste entgegen — fuenf Anfragen hintereinander
// bleiben bei der dritten haengen, und dann weiss niemand, was durchging.
pruefe('Mehrere Teile gehen in einer Anfrage',
    str_contains($abAufnehmen, "\$_POST['tmdb_ids']"), true);
pruefe('Und die Antwort sagt, was davon neu war',
    str_contains($abAufnehmen, "'aufgenommen' => \$aufgenommen")
    && str_contains($abAufnehmen, "'schon_da'    => \$schonDa"), true);

// Das Band steht an drei Stellen. Zweimal dasselbe Markup zu pflegen heisst,
// dass es auseinanderlaeuft — dieselbe Lehre wie bei der Besetzung.
foreach (['media.twig', 'vorschau.twig'] as $vorlage) {
    pruefe(
        sprintf('%s nimmt dasselbe Reihenstück', $vorlage),
        str_contains(\App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/' . $vorlage),
            "include '_reihe.twig'"),
        true
    );
}

$reihenstueck = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/_reihe.twig');

// Voll da ist, was liegt oder gerade kommt; alles andere steht blasser. So
// sieht man mit einem Blick, was der Reihe noch fehlt, ohne jede Kachel zu
// lesen.
$stilReihe = (string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css');

pruefe('Fehlende und nur vorgemerkte Teile stehen blasser',
    str_contains($stilReihe, '.reihenteil--fehlt .reihenteil__bild,')
    && str_contains($stilReihe, '.reihenteil--vorgemerkt .reihenteil__bild { opacity: .68; }'), true);
pruefe('Ein laufender Download zählt zu «da»',
    !str_contains($stilReihe, '.reihenteil--laedt .reihenteil__bild { opacity'), true);
pruefe('Und bekommt einen eigenen Chip',
    str_contains($reihenstueck, "teil.zustand == 'laedt'"), true);

pruefe('Nur fehlende Teile lassen sich auswählen',
    str_contains($reihenstueck, "elseif is_manager"), true);
pruefe('Und der Sammelknopf bleibt aus, solange nichts gewählt ist',
    str_contains($reihenstueck, 'knopf.disabled    = gewaehlt === 0'), true);

// Die Auswahl ist dieselbe Form wie «im Bestand» und «wird gesucht»: die Zeile
// unter dem Titel spricht in jedem Zustand dieselbe Sprache.
pruefe('Ausgewählt wird über eine Pille, nicht über ein Kästchen',
    str_contains($reihenstueck, 'chip chip--wahl')
    && !str_contains($reihenstueck, 'type="checkbox"'), true);
pruefe('Ihr Zustand steht im Markup, nicht nur in der Farbe',
    str_contains($reihenstueck, 'aria-pressed'), true);

// Was noch fehlt, steht blasser da; beim Auswählen kommt das Poster zurück.
$stil = (string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css');

pruefe('Fehlende Poster sind leicht durchscheinend',
    str_contains($stil, '.reihenteil--fehlt .reihenteil__bild,'), true);
pruefe('Und kommen beim Auswählen zurück',
    str_contains($stil, '.reihenteil--gewaehlt .reihenteil__bild { opacity: 1; }'), true);
pruefe('Nach dem Aufnehmen wird gesucht',
    str_contains($abAufnehmen, "push('SearchWanted'"), true);

// Was am Schreibtisch dazukam, muss auch am Telefon ankommen. Beide Fassungen
// der Suchseite werden getrennt gepflegt; jede Neuerung, die nur in einer
// landet, faellt erst auf, wenn jemand am Telefon danach sucht.
$handySuche = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/handy/discover_indexer.twig');

pruefe('Am Telefon steht die Auskunft je Indexer ebenfalls',
    str_contains($handySuche, 'class="auskunft"'), true);
pruefe('Und das Urteil zu jedem Treffer',
    str_contains($handySuche, 't.urteiltext'), true);

// «im Bestand» heisst: den TITEL gibt es schon — nicht diese Folge und nicht
// diese Fassung. Der Knopf verschwand deshalb genau dann, wenn man ihn
// braucht: bei einer Serie, von der eine Folge fehlt, oder bei einem Film,
// den man aufwerten will. Am Schreibtisch steht der Hinweis seit 0.8.17 im
// Kopf des Werkblocks, der Knopf an jedem Release ohne Bedingung.
foreach (['discover_indexer.twig', 'handy/discover_indexer.twig'] as $vorlage) {
    $quelle = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/' . $vorlage);

    pruefe(
        sprintf('%s: der Knopf bleibt auch bei vorhandenem Titel', $vorlage),
        str_contains($quelle, "'<span class=\"trf__tun\">' + knopf(x) + '</span>'")
        || str_contains($quelle, "{% if t.zustand|default(null) == 'vorhanden' %}\n                        <span"),
        true
    );
}

echo "\n== 9l Ein Termin ohne Bestandseintrag hat eine Seite\n";

// Im Kalender liess sich ein solcher Eintrag nur vormerken; anklicken ging
// nicht, weil es keine Seite gab, auf die man haette zeigen koennen.
$kalendervorlage = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/calendar.twig');

pruefe('Das Poster führt auf die Vorschau',
    str_contains($kalendervorlage, "url('/vorschau/')"), true);
pruefe('Und der kurze Weg bleibt daneben',
    str_contains($kalendervorlage, 'kal__vormerken'), true);

$vorschau = new ReflectionMethod(\App\Web\Controller\LibraryController::class, 'vorschau');

pruefe('Die Seite gibt es', $vorschau->isPublic(), true);

$controller = (string) file_get_contents(
    dirname(__DIR__) . '/src/Web/Controller/LibraryController.php'
);
$abVorschau = substr($controller, (int) strpos($controller, 'function vorschau'), 4200);

// Steht der Film inzwischen im Bestand, gehoert der Benutzer dorthin.
pruefe('Ist der Film inzwischen da, wird weitergeleitet',
    str_contains($abVorschau, "redirect('/eintrag/'"), true);

// Anfangs war die Terminliste die einzige Quelle dieser Seite — sie war ja fuer
// den Kalender gebaut. Seit die Reihen auf sie verweisen, kommt man aber auch
// bei einem Film von 2015 hier heraus, und der hat keinen Termin mehr. Das gab
// einen 404 fuer einen Film, den es sehr wohl gibt.
pruefe('Ohne Termin gibt es trotzdem eine Seite',
    str_contains($abVorschau, '$details === null && $termine === []'), true);
pruefe('Dann steht dort das Erscheinungsdatum',
    str_contains($abVorschau, "'art'   => 'Erschienen'"), true);
pruefe('Und der Knopf nimmt auf, statt vorzumerken',
    str_contains($abVorschau, "'kommt_noch' => \$termine !== []"), true);

$vorschauVorlage = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/vorschau.twig');

pruefe('Ohne Termin führt der Knopf auf den Aufnahmeweg',
    str_contains($vorschauVorlage, "url('/reihe/aufnehmen')"), true);
// Und nichts wird dafuer nachgeladen: die Angaben stehen in der Tabelle.
// Titel, Termin und Poster stehen in der Tabelle. Besetzung, Laufzeit, Genres
// und Freigabe stehen dort nicht — die kommen aus dem Filmabruf und liegen
// drei Tage im Zwischenspeicher. Eine Seite, die bei jedem Aufruf einen
// Netzabruf macht, ist bei einem Kalender voller Termine schnell laestig.
pruefe('Die Termine kommen aus der Tabelle',
    str_contains($abVorschau, 'upcoming_release'), true);
pruefe('Besetzung und Eckdaten kommen dazu',
    str_contains($abVorschau, 'filmdetails') && str_contains($abVorschau, "'besetzung'"), true);

$details = new ReflectionMethod(\App\Web\Controller\LibraryController::class, 'filmdetails');
$controllerText = substr($controller, (int) strpos($controller, 'function filmdetails'), 2000);

pruefe('Sie werden zwischengespeichert',
    str_contains($controllerText, "'/var/cache/film-'"), true);
pruefe('Und die Seite scheitert nicht daran',
    str_contains($controllerText, 'catch (\\Throwable)'), true);

// Die Besetzung steht an zwei Stellen; zweimal dasselbe Markup zu pflegen
// heisst, dass es frueher oder spaeter auseinanderlaeuft.
foreach (['media.twig', 'vorschau.twig'] as $vorlage) {
    pruefe(
        sprintf('%s nimmt dasselbe Besetzungsstück', $vorlage),
        str_contains(\App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/' . $vorlage),
            "include '_besetzung.twig'"),
        true
    );
}


// --- 9m Eine Suche kostet eine Anfrage --------------------------------------

echo "\n== 9m Sparsam mit dem Kontingent\n";

/*
 * Indexer zaehlen Anfragen, und manche knapp. Eine Suche von Hand darf deshalb
 * nicht mehr kosten als noetig — sonst steht nach zwei Suchen «zu viele
 * Anfragen» da, und niemand versteht warum.
 *
 * Der Kategorienabruf war so ein Aufschlag: jede Suche fragte erst «caps» und
 * dann die Suche selbst. Das ist eine Anfrage mehr je Suche und Indexer, fuer
 * etwas, das sich im Jahr kaum aendert.
 */
class ZaehlenderHttp extends \App\Testing\NurGetHttp
{
    /** @var list<string> */
    public array $arten = [];

    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        $this->arten[] = (string) ($query['t'] ?? '?');

        if (($query['t'] ?? '') === 'caps') {
            return new \App\Core\HttpResponse(200,
                '<?xml version="1.0"?><caps><categories>'
                . '<category id="5000" name="TV"><subcat id="5040" name="HD"/></category>'
                . '</categories></caps>', 'application/xml');
        }

        return \App\Testing\NewznabRss::feed();
    }
}

$database->execute('DELETE FROM indexer');
$sparId = $database->insert('indexer', ['name' => 'Sparsam', 'implementation' => 'newznab',
    'priority' => 10, 'enable_interactive_search' => 1,
    'settings' => json_encode(['url' => 'https://sparsam.test', 'api_key' => 'k'])]);

// Der Zwischenspeicher liegt auf der Platte; fuer den Test faengt er leer an.
array_map('unlink', glob(dirname(__DIR__) . '/var/cache/caps-*.json') ?: []);

$erste = new ZaehlenderHttp();
(new ReleaseSuche($database, $config, $erste))->frei('Rancher', \App\Domain\MediaType::Series);

pruefe('Die erste Suche fragt die Kategorien ab', $erste->arten, ['caps', 'search', 'tvsearch']);

$zweite = new ZaehlenderHttp();
(new ReleaseSuche($database, $config, $zweite))->frei('Rancher', \App\Domain\MediaType::Series);

// Beim zweiten Mal steht die Antwort auf der Platte — auch in einem neuen
// Ablauf, denn jede Suche von Hand ist einer.
pruefe('Die zweite nicht mehr', in_array('caps', $zweite->arten, true), false);

echo "\n== 9n Eine Absage merkt sich Foyer\n";

// Bisher lernte die Handsuche aus einem 429 gar nichts: wer zweimal suchte,
// klopfte zweimal an derselben verschlossenen Tuer — und verlaengerte die
// Sperre, statt sie abzuwarten.
$database->execute('UPDATE indexer SET disabled_till = NULL WHERE id = ?', [$sparId]);

$absage = new class extends \App\Testing\NurGetHttp {
    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        if (($query['t'] ?? '') === 'caps') {
            return new \App\Core\HttpResponse(404, '', 'text/plain');
        }

        return new \App\Core\HttpResponse(429, 'Request limit reached', 'text/plain');
    }
};

$befundAbsage = (new ReleaseSuche($database, $config, $absage))
    ->frei('Rancher', \App\Domain\MediaType::Series);

pruefe('Die Absage steht in der Auskunft',
    str_contains($befundAbsage['auskunft'][0]['meldung'] ?? '', 'ausgesetzt'), true);
pruefe('Und der Indexer ist ausgesetzt',
    $database->scalar('SELECT disabled_till FROM indexer WHERE id = ?', [$sparId]) !== null, true);

// Was ausgesetzt ist, wird nicht wieder gefragt.
$danach = new ZaehlenderHttp();
$stiller = (new ReleaseSuche($database, $config, $danach))
    ->frei('Rancher', \App\Domain\MediaType::Series);

pruefe('Und wird nicht erneut behelligt', $danach->arten, []);
pruefe('Stattdessen sagt die Seite, dass keiner übrig ist',
    str_contains($stiller['fehler'][0] ?? '', 'kein Indexer'), true);

$database->execute('UPDATE indexer SET disabled_till = NULL WHERE id = ?', [$sparId]);

// Und das Merkmal fuer die Handsuche wird beachtet — es stand seit dem
// Grundschema in der Tabelle und wurde nie gelesen.
$database->execute('UPDATE indexer SET enable_interactive_search = 0 WHERE id = ?', [$sparId]);

$ohne = new ZaehlenderHttp();
(new ReleaseSuche($database, $config, $ohne))->frei('Rancher', \App\Domain\MediaType::Series);

pruefe('Ein Indexer ohne Handsuche bleibt aussen vor', $ohne->arten, []);

$database->execute('UPDATE indexer SET enable_interactive_search = 1 WHERE id = ?', [$sparId]);
array_map('unlink', glob(dirname(__DIR__) . '/var/cache/caps-*.json') ?: []);


// --- 9o Anfragen zaehlen und begrenzen ------------------------------------

echo "\n== 9o Was ein Indexer heute gekostet hat\n";

// «Zu viele Anfragen» kam bisher immer als Ueberraschung: niemand wusste, wie
// viele es waren. Und weil eine Absage beim Anbieter selbst wieder als Anfrage
// zaehlt, wird die Lage durch Nachfragen schlimmer statt besser.
$database->execute('DELETE FROM indexer_usage');
$database->execute('DELETE FROM indexer');
$zaehlId = $database->insert('indexer', ['name' => 'Knapp', 'implementation' => 'newznab',
    'priority' => 10, 'enable_interactive_search' => 1,
    'settings' => json_encode(['url' => 'https://knapp.test', 'api_key' => 'k'])]);

array_map('unlink', glob(dirname(__DIR__) . '/var/cache/caps-*.json') ?: []);

$zaehler = new \App\Indexer\Anfragezaehler($database);

pruefe('Am Anfang steht der Zähler auf null', $zaehler->stand($zaehlId), 0);

// Abfragen und Zugriffe zaehlen getrennt, weil die Anbieter zwei Grenzen
// ziehen: bei einem etwa hundert Abfragen und fuenf Zugriffe. Ohne die
// Trennung waere die knappere der beiden die unsichtbare.
$zaehler->zaehle($zaehlId, \App\Indexer\Anfragezaehler::ZUGRIFF);

pruefe('Ein Zugriff zählt nicht als Abfrage', $zaehler->stand($zaehlId), 0);
pruefe('Sondern für sich',
    $zaehler->stand($zaehlId, \App\Indexer\Anfragezaehler::ZUGRIFF), 1);

$zaehler->zaehle($zaehlId);
$zaehler->zaehle($zaehlId);

pruefe('Zwei Anfragen werden zwei', $zaehler->stand($zaehlId), 2);
// Ein zweiter Ablauf liest denselben Stand: gezaehlt wird in der Datenbank,
// nicht im Arbeitsspeicher.
pruefe('Und ein neuer Ablauf sieht sie auch',
    (new \App\Indexer\Anfragezaehler($database))->stand($zaehlId), 2);

$ohneGrenze = $database->one('SELECT * FROM indexer WHERE id = ?', [$zaehlId]);

pruefe('Ohne eigene Grenze ist nie Schluss', $zaehler->erschoepft($ohneGrenze), false);

$database->execute('UPDATE indexer SET api_limit = 2 WHERE id = ?', [$zaehlId]);
$mitGrenze = $database->one('SELECT * FROM indexer WHERE id = ?', [$zaehlId]);

pruefe('Mit Grenze schon',
    (new \App\Indexer\Anfragezaehler($database))->erschoepft($mitGrenze), true);

// Und die Suche fragt dann gar nicht erst.
$stumm = new ZaehlenderHttp();
$befundGrenze = (new ReleaseSuche($database, $config, $stumm))
    ->frei('Rancher', \App\Domain\MediaType::Series);

pruefe('Die Suche klopft nicht mehr an', $stumm->arten, []);
pruefe('Und sagt, warum',
    str_contains($befundGrenze['auskunft'][0]['meldung'] ?? '', 'Grenze erreicht'), true);

$database->execute('UPDATE indexer SET api_limit = NULL WHERE id = ?', [$zaehlId]);
$database->execute('DELETE FROM indexer_usage');

// Rollierend heisst rollierend: eine Buchung von vor 25 Stunden zaehlt nicht
// mehr mit. Ein Zaehler, der um Mitternacht auf null springt, waere morgens zu
// optimistisch und abends zu pessimistisch.
$database->execute(
    "INSERT INTO indexer_usage (indexer_id, stunde, art, anfragen)
     VALUES (?, DATE_SUB(NOW(), INTERVAL 25 HOUR), 'api', 50)",
    [$zaehlId]
);

pruefe('Was älter als 24 Stunden ist, zählt nicht mehr',
    (new \App\Indexer\Anfragezaehler($database))->stand($zaehlId), 0);

$database->execute(
    "INSERT INTO indexer_usage (indexer_id, stunde, art, anfragen)
     VALUES (?, DATE_SUB(NOW(), INTERVAL 2 HOUR), 'api', 7)",
    [$zaehlId]
);

pruefe('Was jünger ist, schon',
    (new \App\Indexer\Anfragezaehler($database))->stand($zaehlId), 7);
// «Morgen» waere geraten: bei einem rollierenden Fenster wird die aelteste
// Buchung 24 Stunden nach sich selbst wieder frei.
pruefe('Und Foyer sagt, wann es weitergeht',
    (new \App\Indexer\Anfragezaehler($database))->naechsteFreigabe($zaehlId)
        === date('H:i', strtotime('+22 hours')),
    true);

$database->execute('DELETE FROM indexer_usage');

// Jede hinausgehende Anfrage wird gezaehlt — auch die nach den Kategorien.
$mitZaehlung = new ZaehlenderHttp();
(new ReleaseSuche($database, $config, $mitZaehlung))
    ->frei('Rancher', \App\Domain\MediaType::Series);

pruefe('Gezählt wird, was wirklich hinausgeht',
    (int) $database->scalar('SELECT anfragen FROM indexer_usage WHERE indexer_id = ?', [$zaehlId]),
    count($mitZaehlung->arten));

// «tvsearch» nur, wenn der Indexer den Weg anbietet. Eine Anfrage, die nur
// eine Absage einbringen kann, ist die teuerste von allen.
$nurSuche = new class extends ZaehlenderHttp {
    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        $this->arten[] = (string) ($query['t'] ?? '?');

        if (($query['t'] ?? '') === 'caps') {
            return new \App\Core\HttpResponse(200,
                '<?xml version="1.0"?><caps><searching>'
                . '<search available="yes"/><tv-search available="no"/>'
                . '</searching><categories/></caps>', 'application/xml');
        }

        return \App\Testing\NewznabRss::feed();
    }
};

array_map('unlink', glob(dirname(__DIR__) . '/var/cache/caps-*.json') ?: []);

(new ReleaseSuche($database, $config, $nurSuche))->frei('Rancher', \App\Domain\MediaType::Series);

pruefe('Ohne tv-search wird es gar nicht erst versucht',
    in_array('tvsearch', $nurSuche->arten, true), false);

array_map('unlink', glob(dirname(__DIR__) . '/var/cache/caps-*.json') ?: []);


// --- 9p Ein Releasename ist kein Titel -------------------------------------

echo "\n== 9p Ein Releasename ist kein Titel\n";

/*
 * Schickt der Knopf in «Entdecken» den Releasenamen als Titel, hiesse der
 * Eintrag danach
 * «Die.Erfindung.Nebelwerk.2014.German.DTSHD.Dubbed.DL.2160p.UHD.BluRay.
 * DV.HDR.HEVC.Remux-GrB».
 *
 * Das ist nicht nur haesslich. TMDB findet dazu nichts, der Eintrag bleibt
 * ohne Poster und Beschreibung — und der naechste Suchlauf sucht beim Indexer
 * genau diese Zeichenkette. Er koennte also nie fertig werden.
 */
$anlegen = new ReflectionMethod(\App\Web\Controller\QueueController::class, 'eintragAnlegen');

$leererController = (new ReflectionClass(\App\Web\Controller\QueueController::class))
    ->newInstanceWithoutConstructor();

// Die Datenbank braucht der Riegel nicht; geprueft wird die Zerlegung selbst.
$parser = new \App\Parser\ReleaseParser();
$roh    = 'Die.Erfindung.Nebelwerk.2014.German.DTSHD.Dubbed.DL.2160p.UHD.BluRay.DV.HDR.HEVC.Remux-GrB';

pruefe('Der Parser liest den Titel heraus', $parser->parse($roh)?->title, 'Die Erfindung Nebelwerk');
pruefe('Und das Jahr dazu', $parser->parse($roh)?->year, 2014);

// Der Riegel steht dort, wo JEDER Eintrag entsteht — nicht am Knopf.
$controllerText = (string) file_get_contents(
    dirname(__DIR__) . '/src/Web/Controller/QueueController.php'
);
$abAnlegen = substr($controllerText, (int) strpos($controllerText, 'function eintragAnlegen'), 1600);

pruefe('Der Riegel sitzt im Anlegen', str_contains($abAnlegen, 'ReleaseParser())->parse($titel)'), true);
pruefe('Und ergänzt auch das Jahr', str_contains($abAnlegen, '$jahr ??= $zerlegt->year'), true);

// Und die Oberflaeche schickt gar nicht erst den Releasenamen.
foreach (['discover_indexer.twig', 'handy/discover_indexer.twig'] as $vorlage) {
    $quelle = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/' . $vorlage);

    pruefe(
        sprintf('%s schickt den erkannten Titel', $vorlage),
        str_contains($quelle, 'x.erkannt || x.titel')
        || str_contains($quelle, 't.erkannt|default(t.titel)'),
        true
    );
}

// --- Kennungen vom Indexer ----------------------------------------------------
// Was Entdecken aufnimmt, heisst wie der Releasename. «Selbst ist der Koch - The
// Recipe» ist kein Katalogtitel; der Metadatenabgleich fand dazu nichts, und
// der Film blieb ohne Poster. Viele Indexer nennen aber die IMDb- oder TMDB-
// Kennung, und die gehen jetzt mit.
echo "\n== Kennungen vom Indexer\n";

final class KennungIndexerHttp extends \App\Testing\NurGetHttp
{
    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        $koch = 'Selbst.ist.der.Koch.-.The.Recipe.2009.German.DL.1080p.BluRay.x264-GRP';
        $beitraege = str_contains($url, 'eins.test')
            ? [[$koch, 9_000_000_000, ['imdb' => '1041829', 'tmdbid' => '18240']]]
            : [[$koch, 9_000_000_000, []],
               ['Selbst.ist.der.Koch.2009.German.DL.720p.WEB.x264-ABC', 3_000_000_000,
                ['imdb' => 'tt1041829', 'tmdbid' => '0']]];
        $items = '';

        foreach ($beitraege as $i => [$titel, $groesse, $merkmale]) {
            $items .= \App\Testing\NewznabRss::eintrag($titel, 'k' . $i, $url . '/n/' . $i, $groesse, $merkmale, '-3 days');
        }

        return \App\Testing\NewznabRss::feed($items);
    }
}

$database->execute('DELETE FROM indexer_usage');
$database->execute('DELETE FROM indexer');
$database->insert('indexer', ['name' => 'Erster', 'implementation' => 'newznab', 'priority' => 10,
    'settings' => json_encode(['url' => 'https://eins.test', 'api_key' => 'a'])]);
$database->insert('indexer', ['name' => 'Zweiter', 'implementation' => 'newznab', 'priority' => 20,
    'settings' => json_encode(['url' => 'https://zwei.test', 'api_key' => 'b'])]);

$mitKennung = (new ReleaseSuche($database, $config, new KennungIndexerHttp()))->frei('Selbst ist der Koch', null)['treffer'];
$teilTitel = static function (string $teil) use (&$mitKennung): ?array {
    foreach ($mitKennung as $t) {
        if (str_contains($t['titel'], $teil)) {
            return $t;
        }
    }

    return null;
};
pruefe('Treffer trägt die IMDb-Kennung, einheitlich mit «tt»', $teilTitel('1080p')['imdb_id'] ?? null, 'tt1041829');
pruefe('… und die TMDB-Nummer', $teilTitel('1080p')['tmdb_id'] ?? null, 18240);
pruefe('Kennt sie nur ein Indexer, gilt sie für den Beitrag', $teilTitel('1080p')['auch_bei'] ?? null, ['Zweiter']);
pruefe('«0» vom Indexer heisst keine Nummer',
    array_key_exists('tmdb_id', $teilTitel('720p') ?? []) ? $teilTitel('720p')['tmdb_id'] : 'fehlt', null);

$koch = $database->insert('media_item', [
    'media_type' => 'movie', 'title' => 'Selbst ist der Koch', 'sort_title' => 'selbst ist der koch',
    'clean_title' => 'selbstistderkoch', 'year' => 2009, 'imdb_id' => 'tt1041829',
    'quality_profile_id' => (int) $database->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1'),
]);
$mitKennung = (new ReleaseSuche($database, $config, new KennungIndexerHttp()))->frei('Selbst ist der Koch', null)['treffer'];
pruefe('«im Bestand» auch dann, wenn der Releasename anders lautet',
    $teilTitel('1080p')['im_bestand'] ?? null, $koch);
$database->execute('DELETE FROM media_item WHERE id = ?', [$koch]);

foreach (['discover_indexer.twig', 'handy/discover_indexer.twig'] as $vorlage) {
    $quelle = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/' . $vorlage);

    pruefe(sprintf('%s schickt die Kennungen mit', $vorlage),
        substr_count($quelle, 'tmdb_id: d.tmdb, imdb_id: d.imdb, tvdb_id: d.tvdb'), 2);
}

pruefe('Kennung::imdb vereinheitlicht', [
    \App\Domain\Kennung::imdb('0133093'), \App\Domain\Kennung::imdb('tt0133093'),
    \App\Domain\Kennung::imdb('133093'), \App\Domain\Kennung::imdb('tt10612922'),
    \App\Domain\Kennung::imdb('0'), \App\Domain\Kennung::imdb(''), \App\Domain\Kennung::imdb('abc'),
], ['tt0133093', 'tt0133093', 'tt0133093', 'tt10612922', null, null, null]);

// ---------------------------------------------------------------------------
echo "\n== 10 Ein Poster je Werk, einmal geholt, mit Titel und Jahr\n";

// Welche Treffer dasselbe Werk sind.
$werkTreffer = static fn (string $titel, string $erkannt, ?int $jahr, string $art = 'movie', array $mehr = []): array => [
    'titel' => $titel, 'erkannt' => $erkannt, 'jahr' => $jahr, 'media_type' => $art,
    'tmdb_id' => null, 'imdb_id' => null, 'tvdb_id' => null, 'im_bestand' => null, ...$mehr,
];

$werke = \App\Indexer\Werke::aus([
    $werkTreffer('Dorn.Part.Two.2024.German.DL.2160p.UHD.BluRay.x265-A', 'Dorn Part Two', 2024),
    $werkTreffer('Dorn.Part.Two.2024.German.DL.1080p.WEB.x264-B', 'Dorn Part Two', 2024, 'movie', ['tmdb_id' => 693134]),
    $werkTreffer('Dorn.2021.German.DL.1080p.BluRay.x264-C', 'Dorn', 2021, 'movie', ['im_bestand' => 15]),
    $werkTreffer('Dorn.1984.German.DL.1080p.BluRay.x264-D', 'Dorn', 1984, 'movie', ['imdb_id' => 'tt0087182']),
    $werkTreffer('Dorn.Vorabend.S01.German.DL.2160p.WEB.H265-E', 'Dorn Vorabend', null, 'series', ['imdb_id' => 'tt10466872']),
    $werkTreffer('Dorn.Vorabend.S01E01.German.DL.1080p.WEB.H264-E', 'Dorn Vorabend', null, 'series', ['tvdb_id' => 403573]),
]);
[$p2a, $p2b, $d21, $d84, $proPaket, $proFolge] = $werke['je_treffer'];

pruefe('Zwei Releases desselben Films sind ein Werk', $p2a === $p2b, true);
pruefe('Die TMDB-Nummer, die nur einer nennt, gilt für das Werk', $werke['werke'][$p2a]['tmdb_id'], 693134);
pruefe('«Dorn» von 2021 und von 1984 sind zwei Werke', $d21 !== $d84, true);
pruefe('Der Eintrag im Bestand geht mit', $werke['werke'][$d21]['item_id'], 15);
pruefe('Staffelpaket und Folge sind ein Werk, mit beiden Kennungen',
    [$proPaket === $proFolge, $werke['werke'][$proPaket]['imdb_id'], $werke['werke'][$proPaket]['tvdb_id']],
    [true, 'tt10466872', 403573]);
pruefe('Der Schlüssel taugt für data-werk', (bool) preg_match('/^w[0-9a-f]{12}$/', $p2a), true);
pruefe('«im Bestand» ohne Nummer ist kein Eintrag',
    array_column(\App\Indexer\Werke::aus([$werkTreffer('X.2020-Y', 'X', 2020, 'movie', ['im_bestand' => true])])['werke'],
        'item_id'), [null]);

// Woher das Poster kommt, und dass jedes Werk nur einmal gefragt wird.
$posterAblage = sys_get_temp_dir() . '/foyer-poster-' . getmypid();
@mkdir($posterAblage);
$tmdbHttp = new \App\Testing\FakeTmdbHttp();
$suche    = new \App\Metadata\PosterSuche($database, new \App\Metadata\TmdbClient($tmdbHttp, 'test', 'de-DE'), $posterAblage);
$werk     = static fn (string $art, string $titel, ?int $jahr, array $mehr = []): array => [
    'art' => $art, 'titel' => $titel, 'jahr' => $jahr, 'tmdb_id' => null, 'imdb_id' => null,
    'tvdb_id' => null, 'item_id' => null, ...$mehr,
];
$abrufe = static fn (int $seit): array => array_slice($tmdbHttp->calls, $seit);

$imBestand = $database->insert('media_item', [
    'media_type' => 'movie', 'title' => 'Bestandsfilm', 'sort_title' => 'bestandsfilm', 'clean_title' => 'bestandsfilm',
    'year' => 2019, 'tmdb_id' => 990001, 'images' => json_encode(['poster' => '/bestand.jpg']),
    'quality_profile_id' => (int) $database->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1'),
]);

$seit     = count($tmdbHttp->calls);
$gefunden = $suche->suchen([
    'wa' => $werk('movie', 'Bestandsfilm', 2019, ['item_id' => $imBestand]),
    'wb' => $werk('movie', 'Bestandsfilm', 2019, ['tmdb_id' => 990001]),
]);
pruefe('Aus dem Bestand, über den Eintrag und über die Nummer', [$gefunden['wa'], $gefunden['wb']], ['/bestand.jpg', '/bestand.jpg']);
pruefe('Dafür fragt niemand TMDB', $abrufe($seit), []);
pruefe('Titel und Jahr nennt dann der Bestand', [$suche->angaben()['wa'] ?? null, $suche->angaben()['wb'] ?? null],
    [['titel' => 'Bestandsfilm', 'jahr' => 2019], ['titel' => 'Bestandsfilm', 'jahr' => 2019]]);

$seit = count($tmdbHttp->calls);
pruefe('Über die TMDB-Nummer', $suche->suchen(['w1' => $werk('movie', 'Der Wolkenfischer', 2007, ['tmdb_id' => 2270])])['w1'], '/poster.jpg');
pruefe('Mit einem schlanken Abruf', $abrufe($seit), ['/movie/2270']);
pruefe('Der bringt Titel und Jahr mit', $suche->angaben()['w1'] ?? null, ['titel' => 'Der Wolkenfischer', 'jahr' => 2007]);

$seit   = count($tmdbHttp->calls);
$zweite = $suche->suchen([
    'w2' => $werk('movie', 'Der Wolkenfischer', 2007, ['tmdb_id' => 2270]),
    'w3' => $werk('movie', 'Cloudburst', 2007, ['tmdb_id' => 2270]),
]);
pruefe('Dasselbe Werk, auch unter anderem Namen: aus dem Zwischenspeicher', [$zweite['w2'], $zweite['w3']], ['/poster.jpg', '/poster.jpg']);
pruefe('Ohne neuen Abruf', $abrufe($seit), []);
pruefe('Titel und Jahr liegen mit im Zwischenspeicher', $suche->angaben()['w3'] ?? null,
    ['titel' => 'Der Wolkenfischer', 'jahr' => 2007]);

$seit = count($tmdbHttp->calls);
pruefe('Über die IMDb-Kennung', $suche->suchen(['w4' => $werk('movie', 'The Mantel', 1999, ['imdb_id' => 'tt0133093'])])['w4'], '/poster.jpg');
pruefe('Mit einem Abruf bei /find', $abrufe($seit), ['/find/tt0133093']);
pruefe('Auch /find nennt Titel und Jahr', $suche->angaben()['w4'] ?? null, ['titel' => 'Mantel', 'jahr' => 1999]);
pruefe('Danach kennt der Zwischenspeicher auch die TMDB-Nummer',
    $suche->bekannt(['w5' => $werk('movie', 'Mantel', 1999, ['tmdb_id' => 603])]), ['w5' => '/poster.jpg']);
pruefe('Eine Serie über die TVDB-Kennung',
    $suche->suchen(['w6' => $werk('series', 'The Exilant', null, ['tvdb_id' => 12345])])['w6'], '/poster.jpg');
pruefe('Mit dem Jahr der ersten Ausstrahlung, das der Releasename nicht nennt',
    $suche->angaben()['w6'] ?? null, ['titel' => 'The Exilant', 'jahr' => 2015]);

pruefe('Ohne Kennung über Titel und Jahr, wenn eindeutig',
    $suche->suchen(['w7' => $werk('movie', 'Ottenhofer', 2023)])['w7'], '/otto.jpg');
pruefe('Den Titel nennt dann die Suche', $suche->angaben()['w7'] ?? null, ['titel' => 'Ottenhofer', 'jahr' => 2023]);
pruefe('Zwei gleichen Titels aus demselben Jahr: kein Poster',
    $suche->suchen(['w8' => $werk('movie', 'Zwilling', 2001)])['w8'], false);
pruefe('Und auch kein Titel, es bleibt der aus dem Release', isset($suche->angaben()['w8']), false);
pruefe('Ein Jahr, das nicht passt, auch nicht',
    $suche->suchen(['w9' => $werk('movie', 'Ottenhofer', 2010)])['w9'], false);

$seit = count($tmdbHttp->calls);
pruefe('«Keins» merkt sich Foyer auch', $suche->suchen(['w8' => $werk('movie', 'Zwilling', 2001)])['w8'], false);
pruefe('Ohne neuen Abruf', $abrufe($seit), []);
touch($posterAblage . '/poster-' . sha1('titel:movie:zwilling:2001') . '.json', time() - 2 * 86400);
$suche->suchen(['w8' => $werk('movie', 'Zwilling', 2001)]);
pruefe('Nach einem Tag wird «keins» neu gefragt', count($abrufe($seit)), 1);

$seit = count($tmdbHttp->calls);
pruefe('Nennt ein Indexer heute die Nummer, zählt «keins» unter dem Titel nicht',
    [$suche->suchen(['w10' => $werk('movie', 'Zwilling', 2001, ['tmdb_id' => 11130])])['w10'], $abrufe($seit)],
    ['/poster.jpg', ['/movie/11130']]);

// Ein Bild aus 0.8.16 kennt den Titel noch nicht. Es wird einmal neu geholt,
// sonst stuende sechzig Tage lang der Releasename ueber dem Poster.
file_put_contents($posterAblage . '/poster-' . sha1('tmdb:movie:18240') . '.json',
    (string) json_encode(['pfad' => '/alt.jpg', 'tmdb_id' => 18240]));
$koch2 = static fn (): array => ['w15' => $werk('movie', 'Selbst ist der Koch', 2009, ['tmdb_id' => 18240])];
$seit   = count($tmdbHttp->calls);
pruefe('Ein Bild aus 0.8.16 ohne Titel gilt als nicht gemerkt', $suche->bekannt($koch2()), []);
pruefe('… und kommt einmal neu, mit Titel',
    [$suche->suchen($koch2())['w15'], $suche->angaben()['w15'] ?? null, $abrufe($seit)],
    ['/poster.jpg', ['titel' => 'Selbst ist der Koch', 'jahr' => 2009], ['/movie/18240']]);
pruefe('Danach gilt es wieder', $suche->bekannt($koch2()), ['w15' => '/poster.jpg']);

$stumm = new class extends \App\Testing\NurGetHttp {
    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        return new \App\Core\HttpResponse(500, '{}', 'application/json');
    }
};
$gestoert = new \App\Metadata\PosterSuche($database, new \App\Metadata\TmdbClient($stumm, 'test', 'de-DE'), $posterAblage);
$antwort  = $gestoert->suchen([
    'w11' => $werk('movie', 'Unbekannt', 2020, ['tmdb_id' => 4711]),
    'w12' => $werk('movie', 'Auch unbekannt', 2021),
]);
pruefe('TMDB stumm: offen statt «keins»', [$antwort['w11'], $antwort['w12']], [null, null]);
pruefe('Und als Störung gemeldet', $gestoert->gestoert(), true);
pruefe('Gemerkt wird dabei nichts', is_file($posterAblage . '/poster-' . sha1('tmdb:movie:4711') . '.json'), false);

$ohne = new \App\Metadata\PosterSuche($database, null, $posterAblage);
pruefe('Ohne TMDB bleibt Unbekanntes offen, ohne Frage', [$ohne->suchen(['w13' => $werk('movie', 'Ganz neu', 2022)]), $ohne->gefragt()],
    [['w13' => null], false]);

// Die Trefferliste: Werk, Poster und Stand an jedem Treffer.
$mitPostern = new ReflectionMethod(\App\Web\Controller\QueueController::class, 'mitPostern');
(new ReflectionClass(\App\Web\Controller\QueueController::class))->getParentClass()->getProperty('urlBase')->setValue($leer, '');

$keinsDatei = dirname(__DIR__) . '/var/cache/poster-' . sha1('titel:movie:keinbild:2018') . '.json';
file_put_contents($keinsDatei, json_encode(['pfad' => null, 'tmdb_id' => null]));
[$mitWerk, $offen] = $mitPostern->invoke($leer, [
    $werkTreffer('Bestandsfilm.2019.1080p.WEB.x264-A', 'Bestandsfilm', 2019, 'movie', ['im_bestand' => $imBestand]),
    $werkTreffer('Bestandsfilm.2019.2160p.WEB.x265-B', 'Bestandsfilm', 2019),
    $werkTreffer('Ganz.Neu.2022.1080p.WEB.x264-C', 'Ganz Neu', 2022),
    $werkTreffer('Kein.Bild.2018.1080p.WEB.x264-D', 'Kein Bild', 2018),
]);
@unlink($keinsDatei);

pruefe('Was im Bestand steht, hat sein Poster gleich, am Schreibtisch in w342',
    [$mitWerk[0]['poster_stand'], $mitWerk[0]['poster']], ['da', 'https://image.tmdb.org/t/p/w342/bestand.jpg']);
pruefe('Auch das zweite Release desselben Films', [$mitWerk[1]['werk'] === $mitWerk[0]['werk'], $mitWerk[1]['poster_stand']], [true, 'da']);
pruefe('Unbekanntes lädt der Browser nach, nur das', [$mitWerk[2]['poster_stand'], array_keys($offen)], ['offen', [$mitWerk[2]['werk']]]);
pruefe('«Keins» steht gleich fest', $mitWerk[3]['poster_stand'], 'keins');
pruefe('Zum Nachladen nur, was eine Suche braucht',
    array_keys($offen[$mitWerk[2]['werk']]), ['art', 'titel', 'jahr', 'tmdb_id', 'imdb_id', 'tvdb_id']);
pruefe('Titel und Jahr des Werks an jedem Treffer, soweit schon bekannt',
    [$mitWerk[0]['werk_titel'], $mitWerk[0]['werk_jahr'], $mitWerk[1]['werk_titel'], $mitWerk[2]['werk_titel']],
    ['Bestandsfilm', 2019, 'Bestandsfilm', null]);

$_COOKIE[\App\Web\Anfrage::ANSICHT] = 'handy';
[$amTelefon] = $mitPostern->invoke($leer, [
    $werkTreffer('Bestandsfilm.2019.1080p.WEB.x264-A', 'Bestandsfilm', 2019, 'movie', ['im_bestand' => $imBestand]),
]);
unset($_COOKIE[\App\Web\Anfrage::ANSICHT]);
pruefe('Am Telefon bleibt das Poster klein (w154)', $amTelefon[0]['poster'], 'https://image.tmdb.org/t/p/w154/bestand.jpg');

$database->execute('DELETE FROM media_item WHERE id = ?', [$imBestand]);
array_map('unlink', glob($posterAblage . '/*') ?: []);
@rmdir($posterAblage);

// «Schon im Bestand» braucht auch das passende Jahr.
final class JahrIndexerHttp extends \App\Testing\NurGetHttp
{
    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        $items = '';

        foreach (['Sandmeer.2021.German.DL.1080p.BluRay.x264-AAA', 'Sandmeer.1984.German.DL.1080p.BluRay.x264-BBB',
                  'Sandmeer.Chronik.S01E01.German.DL.1080p.WEB.x264-CCC'] as $i => $titel) {
            $items .= \App\Testing\NewznabRss::eintrag($titel, 'j' . $i, $url . '/n/' . $i, 9000);
        }

        return \App\Testing\NewznabRss::feed($items);
    }
}

$jahrProfil = (int) $database->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');
$sand2021   = $database->insert('media_item', ['media_type' => 'movie', 'title' => 'Sandmeer', 'sort_title' => 'sandmeer',
    'clean_title' => 'sandmeer', 'year' => 2021, 'quality_profile_id' => $jahrProfil]);
$chronik    = $database->insert('media_item', ['media_type' => 'series', 'title' => 'Sandmeer: Chronik', 'sort_title' => 'sandmeer chronik',
    'clean_title' => 'sandmeerchronik', 'year' => 2024, 'quality_profile_id' => $jahrProfil]);

$jahrTreffer = [];

foreach ((new ReleaseSuche($database, $config, new JahrIndexerHttp()))->frei('Sandmeer', null)['treffer'] as $t) {
    $jahrTreffer[explode('.German', $t['titel'])[0]] = $t['im_bestand'];
}

$imBestandNach = static fn (string $name): mixed => array_key_exists($name, $jahrTreffer) ? $jahrTreffer[$name] : 'fehlt';
pruefe('«Sandmeer.2021» ist im Bestand', $imBestandNach('Sandmeer.2021'), $sand2021);
pruefe('«Sandmeer.1984» nicht, auch wenn «Sandmeer» von 2021 dort steht', $imBestandNach('Sandmeer.1984'), null);
pruefe('Ohne Jahr im Namen zählt der Titel, wie bei Serien', $imBestandNach('Sandmeer.Chronik.S01E01'), $chronik);
$database->execute('DELETE FROM media_item WHERE id IN (?, ?)', [$sand2021, $chronik]);

// «Schon im Bestand» braucht auch die Datei. Ein Film ohne Datei stand auf
// seiner Seite als «fehlt», und unter Entdecken hiess er «schon im Bestand»:
// dort genuegte der Eintrag. Verdeckt hat das
// den Grund, warum Foyer nichts holt: ein Kinomitschnitt ist nicht erlaubt.
echo "\n== 10a Im Bestand ist, was eine Datei hat\n";

final class MitschnittIndexerHttp extends \App\Testing\NurGetHttp
{
    public function get(string $url, array $query = [], array $headers = []): \App\Core\HttpResponse
    {
        $items = '';

        foreach ([['Sandnacht.2.Eine.toedliche.Duene.2026.German.MIC.Dubbed.1080p.TS.x264-AAA', ['tmdbid' => 880002]],
                  ['Sandnacht.2.Eine.toedliche.Duene.2026.German.DL.1080p.WEB.x264-AAA', ['tmdbid' => 880002]],
                  ['Sandnacht.2022.German.DL.1080p.BluRay.x264-BBB', ['tmdbid' => 880001]],
                  ['Ganz.Fremd.2025.German.DL.720p.WEB.x264-CCC', []]] as $i => [$titel, $merkmale]) {
            $items .= \App\Testing\NewznabRss::eintrag($titel, 'm' . $i, $url . '/n/' . $i, 6_000_000_000, $merkmale);
        }

        return \App\Testing\NewznabRss::feed($items);
    }
}

$nurHd = new \App\Domain\QualityProfile(['id' => 0, 'name' => 'Ab 1080p', 'cutoff_quality_id' => 21, 'upgrade_allowed' => 1,
    'items' => json_encode([['quality_id' => 14, 'allowed' => true], ['quality_id' => 15, 'allowed' => true],
        ['quality_id' => 21, 'allowed' => true]])], $database);
$sandfilm = static fn (string $titel, int $jahr, int $tmdb): int => $database->insert('media_item', [
    'media_type' => 'movie', 'title' => $titel, 'sort_title' => mb_strtolower($titel),
    'clean_title' => (new \App\Parser\ReleaseParser())->normaliseForMatching($titel), 'year' => $jahr, 'tmdb_id' => $tmdb,
    'quality_profile_id' => $jahrProfil]);
$teil1 = $sandfilm('Sandnacht', 2022, 880001);
$teil2 = $sandfilm('Sandnacht - Eine tödliche Düne', 2026, 880002);
$database->insert('media_file', ['item_id' => $teil1, 'relative_path' => 'Sandnacht (2022)/Sandnacht.mkv', 'size' => 1, 'quality_id' => 15]);

/** @return array<string, array<string, mixed>> Treffer nach dem Anfang ihres Namens */
$sandUrteile = static function () use ($database, $config, $nurHd, $beurteile, $leer): array {
    $nach = [];

    foreach ($beurteile->invoke($leer, (new ReleaseSuche($database, $config, new MitschnittIndexerHttp()))
        ->frei('Sandnacht', null, $nurHd)['treffer'], $nurHd) as $t) {
        $nach[$t['qualitaet'] . ' ' . explode('.', $t['titel'])[0] . ' ' . $t['jahr']] = $t;
    }

    return $nach;
};
$sand = $sandUrteile();

pruefe('Der Eintrag wird gefunden, und er heisst «vorgemerkt»',
    [$sand['TELESYNC Sandnacht 2026']['im_bestand'] ?? null, $sand['TELESYNC Sandnacht 2026']['zustand'] ?? null], [$teil2, 'vorgemerkt']);
pruefe('Ohne Datei steht dort nicht «schon im Bestand», sondern der Grund',
    [$sand['TELESYNC Sandnacht 2026']['urteil'] ?? null, $sand['TELESYNC Sandnacht 2026']['urteiltext'] ?? null],
    ['aus', 'diese Qualität ist in deinem Profil nicht erlaubt']);
pruefe('Ein brauchbares Release desselben Films ist erlaubt', $sand['WEBDL-1080p Sandnacht 2026']['urteil'] ?? null, 'unter');
pruefe('Mit Datei bleibt es bei «schon im Bestand»',
    [$sand['Bluray-1080p Sandnacht 2022']['zustand'] ?? null, $sand['Bluray-1080p Sandnacht 2022']['urteiltext'] ?? null],
    ['vorhanden', 'schon im Bestand']);
pruefe('720p in einem Profil ab 1080p heisst nicht «erlaubt»', $sand['WEBDL-720p Ganz 2025']['urteil'] ?? null, 'aus');
pruefe('Was nicht im Bestand steht, hat keinen Zustand',
    array_key_exists('zustand', $sand['WEBDL-720p Ganz 2025'] ?? []) ? $sand['WEBDL-720p Ganz 2025']['zustand'] : 'fehlt', null);

$sandClient  = $database->insert('download_client', ['name' => 'Sandclient', 'implementation' => 'nzbget', 'settings' => '{}']);
$sandAuftrag = $database->insert('queue_item', ['item_id' => $teil2, 'download_client_id' => $sandClient, 'title' => 'Sandnacht.2',
    'download_id' => 'sandnacht', 'quality_id' => 14, 'status' => 'downloading']);
pruefe('Läuft der Download, heisst es «lädt»', $sandUrteile()['TELESYNC Sandnacht 2026']['zustand'] ?? null, 'laedt');
$database->execute('DELETE FROM queue_item WHERE id = ?', [$sandAuftrag]);
$database->execute('DELETE FROM download_client WHERE id = ?', [$sandClient]);
$database->execute('UPDATE media_item SET monitored = 0 WHERE id = ?', [$teil2]);
pruefe('Pausiert heisst nicht «wird gesucht»', $sandUrteile()['TELESYNC Sandnacht 2026']['zustand'] ?? null, 'pausiert');
$database->execute('UPDATE media_item SET monitored = 1 WHERE id = ?', [$teil2]);

$tvWerke = (new ReflectionMethod(\App\Web\Controller\QueueController::class, 'werke'))->invoke(null, array_map(
    static fn (array $t): array => [...$t, 'werk' => (string) $t['im_bestand']], array_values($sandUrteile())));
pruefe('Am Fernseher derselbe Zustand je Werk',
    array_column($tvWerke, 'zustand', 'werk')[(string) $teil2] ?? null, 'vorgemerkt');

foreach (['handy/discover_indexer.twig' => "t.zustand|default(null) == 'vorgemerkt'", 'tv/discover_indexer.twig' => "w.zustand == 'vorgemerkt'",
          'discover_indexer.twig' => "vorgemerkt: '<span class=\"chip\">wird gesucht</span>'"] as $vorlage => $stelle) {
    pruefe("$vorlage nennt Gesuchtes «wird gesucht»",
        str_contains(\App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/' . $vorlage), $stelle), true);
}
$database->execute('DELETE FROM media_item WHERE id IN (?, ?)', [$teil1, $teil2]);

// «Anfragen» und «Holen» geben die Nummer des Indexers an den Auftrag weiter:
// ohne sie scheitert er am Namen, obwohl der Film feststeht.
$releaseSeite = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/releases.twig');
pruefe('Die Seite «Releases» schickt die Nummern mit',
    [str_contains($releaseSeite, 'data-tmdb="{{ t.tmdb_id }}" data-imdb="{{ t.imdb_id }}"'),
     str_contains($releaseSeite, 'tmdb_id: knopf.dataset.tmdb, imdb_id: knopf.dataset.imdb')], [true, true]);

// Ein langer Name ragte am Telefon samt Grund aus der Karte und schob am
// Schreibtisch «Holen» aus dem Fenster.
pruefe('Name und Grund dürfen dort umbrechen',
    [str_contains($releaseSeite, "<td class=\"list__frei\">\n                        <span class=\"release\">{{ t.titel }}</span>"),
     str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css'),
         '.list--eng td.list__frei .release { overflow-wrap: anywhere; }')], [true, true]);

foreach (['QueueController.php' => 'hinzufuegen', 'LibraryController.php' => 'releaseHolen'] as $datei => $methode) {
    $quelle = (string) file_get_contents(dirname(__DIR__) . '/src/Web/Controller/' . $datei);
    $ab     = substr($quelle, (int) strpos($quelle, "public function $methode("), 5200);

    pruefe("$methode() reicht sie weiter", str_contains($ab, "'tmdb_id'  => \\App\\Domain\\Kennung::nummer(\$this->param('tmdb_id'))")
        && str_contains($ab, "'imdb_id'  => \\App\\Domain\\Kennung::imdb(\$this->param('imdb_id'))"), true);
}

// Beide Ansichten zeigen das Poster und laden es auf dieselbe Weise nach.
$posterLader = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/_entdecken_poster.twig');
$schreibtisch = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/discover_indexer.twig');
$handySuche   = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/handy/discover_indexer.twig');

pruefe('Am Schreibtisch ein Block je Werk, mit dem Poster einmal darin',
    [str_contains($schreibtisch, "'<div class=\"werkblock__bild\">' + werkbild(x) + '</div>'"),
     substr_count($schreibtisch, 'werkbild(x)'), str_contains($schreibtisch, "include '_entdecken_poster.twig'")],
    [true, 1, true]);
pruefe('Im Kopf Titel und Jahr, die der Nachlader ersetzen kann',
    str_contains($schreibtisch, 'data-werk-titel="') && str_contains($schreibtisch, 'data-werk-jahr="')
    && str_contains($schreibtisch, 'x.werk_titel || x.erkannt || x.titel'), true);
pruefe('Drei Einträge je Werk, der Rest klappt auf',
    str_contains($schreibtisch, 'const SICHTBAR    = 3;') && str_contains($schreibtisch, 'class="werkblock__mehr"')
    && str_contains($schreibtisch, "' ist-weiter'"), true);
pruefe('Was nichts mehr bietet, steht am Ende',
    str_contains($schreibtisch, '(a.fertig - b.fertig) || vergleich(a.liste[0], b.liste[0])'), true);
pruefe('Der Nachlader setzt Titel und Jahr, nur als Text',
    str_contains($posterLader, "querySelectorAll('[data-werk-titel]')") && str_contains($posterLader, 'daten.angaben')
    && str_contains($posterLader, 'el.textContent = text'), true);
pruefe('Am Telefon jede Karte', str_contains($handySuche, 'werkbild treffer__poster')
    && str_contains($handySuche, "include '_entdecken_poster.twig'"), true);
pruefe('Das Urteil steht am Telefon als Zeile', str_contains($handySuche, 'treffer__warum treffer__warum--'), true);
pruefe('Nachgeladen wird in Schüben, still im Fehlerfall',
    str_contains($posterLader, "url('/entdecken/poster')") && str_contains($posterLader, 'i += 6')
    && !str_contains($posterLader, 'alert('), true);
$stil = (string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css');
pruefe('Das Raster: Poster im Block, Zahlen in festen Spalten, im schmalen Block darunter',
    [str_contains($stil, '.werkblock__bild { flex: none; width: 150px;'),
     str_contains($stil, 'grid-template-columns: 5px minmax(0, 1fr) 8rem 3.8rem 5.8rem 6.6rem 8.8rem'),
     str_contains($stil, '@container werk (max-width: 900px)'),
     str_contains($stil, '.werkblock:not(.werkblock--offen) .ist-weiter { display: none; }'),
     str_contains($stil, '.trf__poster')],
    [true, true, true, true, false]);

echo "\n== 10b Eine Nummer ist nur, was in die Spalte passt\n";

// Die Spalten fuer TMDB- und TVDB-Nummern fassen 32 Bit ohne Vorzeichen. Eine
// erfundene Riesenzahl ging bis 0.8.18 als Nummer durch und scheiterte erst
// am INSERT: ein Antrag damit endete als Fehlerseite statt als Hinweis.
pruefe('Eine gewöhnliche Nummer bleibt', \App\Domain\Kennung::nummer('603'), 603);
pruefe('Auch als Zahl mit Nachkommastellen', \App\Domain\Kennung::nummer('603.0'), 603);
pruefe('Null heisst unbekannt', \App\Domain\Kennung::nummer('0'), null);
pruefe('Negatives ist keine Nummer', \App\Domain\Kennung::nummer(-5), null);
pruefe('Die grösste, die die Spalte fasst', \App\Domain\Kennung::nummer('4294967295'), 4294967295);
pruefe('Eine mehr ist keine mehr', \App\Domain\Kennung::nummer('4294967296'), null);
pruefe('Zwanzig Neunen erst recht nicht', \App\Domain\Kennung::nummer('99999999999999999999'), null);
pruefe('Text ist keine Nummer', \App\Domain\Kennung::nummer('abc'), null);
pruefe('Und eine Liste auch nicht', \App\Domain\Kennung::nummer(['603']), null);

echo "\n== 11 Die Adresse zum Abholen bleibt auf dem Server\n";

// Die Adresse einer NZB traegt den Schluessel des Indexers. Bis 0.8.18 stand
// sie mit jedem Treffer im Quelltext von «Entdecken», lesbar fuer jeden
// Angemeldeten, und kam beim Holen aus der Anfrage zurueck.
$angebote = new \App\Indexer\Angebote($database);
$geheim   = 'https://indexer.test/getnzb/abc.nzb?apikey=GEHEIMER-SCHLUESSEL';

$abgelegt = $angebote->ablegen([
    ['titel' => 'Film.Eins.2020.1080p.WEB-DL-GRP', 'download' => $geheim, 'guid' => 'guid-eins',
     'indexer_id' => 7, 'qualitaet' => 'WEBDL-1080p'],
    ['titel' => 'Film.Zwei.2020.1080p.WEB-DL-GRP', 'download' => '', 'guid' => 'guid-zwei', 'indexer_id' => 7],
]);

pruefe('Abgelegt: die Adresse geht nicht mit zurück',
    [array_key_exists('download', $abgelegt[0]), array_key_exists('guid', $abgelegt[0])], [false, false]);
pruefe('Dafür eine Kennung aus 32 Hexzeichen',
    preg_match('/^[0-9a-f]{32}$/', (string) $abgelegt[0]['angebot']), 1);
pruefe('Alles Übrige bleibt, wie es war', $abgelegt[0]['qualitaet'], 'WEBDL-1080p');
pruefe('Ohne Adresse gibt es nichts zu holen und keine Kennung', $abgelegt[1]['angebot'], null);
pruefe('Die Kennung verrät nichts', str_contains(json_encode($abgelegt), 'GEHEIM'), false);

$geholt = $angebote->holen((string) $abgelegt[0]['angebot']);

pruefe('Unter der Kennung liegt, was die Suche fand',
    [$geholt['titel'] ?? null, $geholt['download'] ?? null, $geholt['guid'] ?? null, $geholt['indexer_id'] ?? null],
    ['Film.Eins.2020.1080p.WEB-DL-GRP', $geheim, 'guid-eins', 7]);
pruefe('Eine erfundene Kennung führt zu nichts', $angebote->holen(str_repeat('a', 32)), null);
pruefe('Eine Adresse statt einer Kennung ebenso', $angebote->holen($geheim), null);
pruefe('Und eine leere', $angebote->holen(''), null);

// Wer nur beantragen darf, bekommt weder Adresse noch Kennung, und abgelegt
// wird fuer ihn nichts.
$vorher = (int) $database->scalar('SELECT COUNT(*) FROM release_angebot');
$ohne   = \App\Indexer\Angebote::ohneAdresse([
    ['titel' => 'Film.Drei.2020.1080p.WEB-DL-GRP', 'download' => $geheim, 'guid' => 'g', 'indexer_id' => 7],
]);

pruefe('Antragsteller: keine Adresse, keine Kennung',
    [array_key_exists('download', $ohne[0]), array_key_exists('guid', $ohne[0]), $ohne[0]['angebot']],
    [false, false, null]);
pruefe('Und nichts in der Ablage',
    (int) $database->scalar('SELECT COUNT(*) FROM release_angebot'), $vorher);

// Nach einem Tag ist ein Angebot verfallen, und die naechste Suche raeumt es weg.
$database->execute(
    'UPDATE release_angebot SET angelegt = DATE_SUB(NOW(), INTERVAL 25 HOUR) WHERE kennung = ?',
    [(string) $abgelegt[0]['angebot']]
);

pruefe('Nach einem Tag gilt die Kennung nicht mehr', $angebote->holen((string) $abgelegt[0]['angebot']), null);

$angebote->ablegen([]);

pruefe('Die nächste Suche räumt Verfallenes weg',
    (int) $database->scalar('SELECT COUNT(*) FROM release_angebot WHERE kennung = ?', [(string) $abgelegt[0]['angebot']]), 0);

// Viele Treffer in einem Zug: eine Suche bringt leicht ein paar hundert.
$viele = [];

for ($i = 0; $i < 1203; $i++) {
    $viele[] = ['titel' => "Film.$i.2020.1080p.WEB-DL-GRP", 'download' => "https://indexer.test/nzb/$i", 'guid' => "g$i", 'indexer_id' => 7];
}

$vielAbgelegt = $angebote->ablegen($viele);
$kennungen    = array_column($vielAbgelegt, 'angebot');

pruefe('1203 Treffer: jeder bekommt seine eigene Kennung', count(array_unique($kennungen)), 1203);
pruefe('Und der letzte liegt unter seiner', $angebote->holen((string) end($kennungen))['download'] ?? null,
    'https://indexer.test/nzb/1202');

$database->execute('DELETE FROM release_angebot');

// Die Vorlagen nennen die Adresse nirgends mehr, und die Controller lesen sie
// nicht mehr aus der Anfrage.
$vorlagen = \App\Testing\Vorlage::lesen($root . '/templates/discover_indexer.twig')
    . \App\Testing\Vorlage::lesen($root . '/templates/handy/discover_indexer.twig')
    . \App\Testing\Vorlage::lesen($root . '/templates/releases.twig');
$controller = (string) file_get_contents($root . '/src/Web/Controller/QueueController.php')
    . (string) file_get_contents($root . '/src/Web/Controller/LibraryController.php');

pruefe('Keine Vorlage gibt die Adresse aus',
    [str_contains($vorlagen, 'data-download'), str_contains($vorlagen, 't.download'), str_contains($vorlagen, 'd.download'),
     str_contains($vorlagen, 'x.download')],
    [false, false, false, false]);
pruefe('Alle drei reichen die Kennung weiter', substr_count($vorlagen, 'data-angebot='), 3);
pruefe('Kein Controller liest eine Adresse aus der Anfrage',
    [str_contains($controller, "param('download')"), str_contains($controller, "param('guid')")], [false, false]);
pruefe('Entdecken legt nur für Verwalter ab',
    str_contains($controller, "\$this->auth->hasRole('manager')\n            ? (new \\App\\Indexer\\Angebote(\$this->database))->ablegen(\$beurteilt)\n            : \\App\\Indexer\\Angebote::ohneAdresse(\$beurteilt)"), true);

// Der Abruf selbst spricht nur HTTP: eine Adresse wie «file:///…» aus einer
// fremden Antwort darf keine Datei des Servers lesen.
$probedatei = sys_get_temp_dir() . '/foyer-protokoll-' . getmypid() . '.txt';
file_put_contents($probedatei, 'nicht für fremde Augen');

try {
    $antwort = (new \App\Core\HttpClient(5))->get('file://' . $probedatei);
    $gelesen = $antwort->body;
} catch (\Throwable $problem) {
    $gelesen = null;
}

@unlink($probedatei);

pruefe('file:// wird nicht abgerufen', $gelesen, null);

// Indexer lassen nur Werkzeuge zu, die sie kennen; der User-Agent nennt
// deshalb, wo der Quellcode liegt.
pruefe('Der User-Agent nennt Fassung und Quellcode', (new \ReflectionClass(\App\Core\HttpClient::class))
    ->getConstructor()?->getParameters()[1]->getDefaultValue(),
    'Foyer/' . \App\Core\Version::APP . ' (+https://github.com/CyrisID/Foyer)');

printf("%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);

exit($gescheitert === 0 ? 0 : 1);
