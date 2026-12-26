<?php

declare(strict_types=1);

/**
 * Die Darstellerseite: von der Besetzung zu allen Filmen und Serien einer
 * Person, und was davon im Bestand ist.
 *
 * Geprueft wird von unten nach oben: was TMDB liefert, was davon keine
 * Rolle und was nur ein kleiner Auftritt ist (Kurzauftritte im Film,
 * Gastauftritte in Serien); dass der Metadatenabgleich die Besetzung mit der Nummer der
 * Person verzeichnet; der Abgleich mit dem Bestand, auch fuer Eintraege ohne
 * TMDB-Nummer; dann die Seite selbst ueber HTTP, als Verwalter und als
 * Antragsteller, am Schreibtisch und am Telefon, mit dem Weg ueber den Namen,
 * den Fehlerseiten, dem Rueckfall ohne TMDB und dem Aufnehmen.
 *
 * Der eingebaute PHP-Server fragt TMDB nicht ueber das Testdoppel. Die
 * Personen liegen deshalb vorher im Zwischenspeicher, so wie ein frueherer
 * Abruf sie hinterlassen haette; erzeugt werden sie aus demselben Doppel.
 *
 * Aufruf: php tests/darsteller_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/doubles/Vorlage.php';
require __DIR__ . '/doubles/FakeTmdbHttp.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpClientInterface;
use App\Core\Logger;
use App\Core\Version;
use App\Library\Bestandsabgleich;
use App\Metadata\EintragUnbekannt;
use App\Metadata\TmdbClient;
use App\Task\Handler\RefreshMetadataTask;
use App\Task\TaskProgress;
use App\Testing\FakeTmdbHttp;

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
$cache    = $root . '/var/cache';
$tmdb     = new TmdbClient(new FakeTmdbHttp(), 'test', 'de-DE');

$profil = (int) $database->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');

/** Ein Eintrag mit allem, was die Tabelle verlangt. */
$eintrag = static fn (string $art, string $titel, ?int $jahr, ?int $nummer = null): int => $database->insert('media_item', [
    'media_type' => $art, 'title' => $titel, 'sort_title' => mb_strtolower($titel),
    'clean_title' => (new \App\Parser\ReleaseParser())->normaliseForMatching($titel),
    'year' => $jahr, 'tmdb_id' => $nummer, 'quality_profile_id' => $profil,
]);

$schluessel = static fn (array $titel): array => array_map(
    static fn (array $t): string => $t['art'] . ':' . $t['tmdb_id'],
    $titel
);

// ---------------------------------------------------------------------------
echo "== 1  Was TMDB liefert\n";

$person = $tmdb->person(9001);
$alle   = $schluessel($person['titel']);
$titel  = array_combine($alle, $person['titel']);

pruefe('Name und Bereich', [$person['name'], $person['bereich']], ['Erste Hauptrolle', 'Acting']);
pruefe('Geburtstag und Ort', [$person['geboren'], $person['ort']], ['1971-03-31', 'Musterstadt, Schottland']);
pruefe('Acht Titel bleiben übrig', count($alle), 8);
pruefe('Kein Auftritt als er selbst', in_array('movie:777001', $alle, true), false);
pruefe('Keine Talkshow', in_array('series:1220', $alle, true), false);
pruefe('Keine Nachrichtensendung', in_array('series:4130', $alle, true), false);
pruefe('Nichts für Erwachsene', in_array('movie:999001', $alle, true), false);
pruefe('Ohne Termin steht vorn', $alle[0], 'movie:710113');
pruefe('Danach die neuesten', $alle[1], 'movie:693134');
pruefe('Der älteste zuletzt', $alle[7], 'movie:603');
pruefe('Zwei Rollen in einer Serie sind eine Zeile', count(array_keys($alle, 'series:63639', true)), 1);
pruefe('Mit beiden Rollen', $titel['series:63639']['rolle'], 'Kommissar Berg / Berg (Erscheinung)');
pruefe('Und den Folgen zusammen', $titel['series:63639']['folgen'], 23);
pruefe('Ein Film hat keine Folgenzahl', $titel['movie:693134']['folgen'], null);
pruefe('«(voice)» wird deutsch', $titel['movie:27205']['rolle'], 'Held (Stimme)');
pruefe('Das Poster bleibt ein TMDB-Pfad', $titel['movie:18240']['poster'], '/koch.jpg');
pruefe('Ohne deutsche Beschreibung kommt die englische', $person['biografie_sprache'], 'en');
pruefe('Mit ihrem Text', str_starts_with((string) $person['biografie'], 'Born in Musterstadt'), true);

$zweite = $tmdb->person(9002);
pruefe('Mit deutscher Beschreibung bleibt es deutsch', $zweite['biografie_sprache'], 'de');
pruefe('Todestag und Geschlecht', [$zweite['gestorben'], $zweite['geschlecht']], ['2011-08-20', 1]);
pruefe('Ohne Foto kein Bildpfad', $zweite['bild'], null);

// Kleine Auftritte (Person 9003 im Doppel).
pruefe('Bei der ersten ist nichts klein', array_filter(array_column($person['titel'], 'klein')), []);
pruefe('Die Filmografie trägt ihren Stand', $person['stand'], TmdbClient::PERSON_STAND);

$dritte = $tmdb->person(9003);
$klein  = array_column($dritte['titel'], 'klein', 'tmdb_id');
$rollen = array_column($dritte['titel'], 'rolle', 'tmdb_id');
$folgen = array_column($dritte['titel'], 'folgen', 'tmdb_id');

pruefe('Elf Titel; die Rolle unter eigenem Namen fällt heraus', [count($dritte['titel']), isset($klein[930004])], [11, false]);
pruefe('Die Hauptrollen sind nicht klein', [$klein[930001], $klein[930101]], [false, false]);
pruefe('Ungenannt auf Platz 18: klein («Hafenstrasse 21»)', $klein[930002], true);
pruefe('Mit der Rolle deutsch', $rollen[930002], 'Officer Ben Krause (ungenannt)');
pruefe('Ungenannt auf Platz 2: eine Hauptrolle (die Puppen)', $klein[930003], false);
pruefe('«(Uncredited)» groß geschrieben wird auch deutsch', $rollen[930003], 'Frau Igel (ungenannt)');
pruefe('Cameo und Archivmaterial sind klein', [$klein[930005], $klein[930006]], [true, true]);
pruefe('Eine genannte Rolle neben der ungenannten: nicht klein', [$klein[930007], $rollen[930007]],
    [false, 'Bruder / Zwilling (ungenannt)']);
pruefe('Eine Folge ist ein Gastauftritt («Seestern Paul»)', $klein[930102], true);
pruefe('Zwei Folgen auch, drei nicht mehr', [$klein[930103], $klein[930104]], [true, false]);
pruefe('Zwei Rollen mit je einer Folge: zusammen zwei, klein', [$folgen[930105], $klein[930105]], [2, true]);
pruefe('«(Voice)» groß geschrieben wird «(Stimme)»', TmdbClient::figur('Held (Voice)'), 'Held (Stimme)');

$unbekannt = false;
try {
    $tmdb->person(4242);
} catch (EintragUnbekannt) {
    $unbekannt = true;
}
pruefe('Eine unbekannte Person ist kein Netzfehler', $unbekannt, true);

pruefe('«Self» ist keine Rolle', TmdbClient::figur('Self'), false);
pruefe('«Himself - Guest» auch nicht', TmdbClient::figur('Himself - Guest'), false);
pruefe('«Selfridge» schon', TmdbClient::figur('Selfridge'), 'Selfridge');
pruefe('Eine leere Rolle bleibt leer', TmdbClient::figur('  '), null);
pruefe('«(uncredited)» wird deutsch', TmdbClient::figur('Kellner (uncredited)'), 'Kellner (ungenannt)');

$treffer = $tmdb->personSuchen('Erste Hauptrolle');
pruefe('Gleicher Name: wer spielt, geht vor dem Bekannteren', TmdbClient::besterTreffer($treffer, 'Erste Hauptrolle'), 9001);
pruefe('Schreibweise und Leerraum zählen nicht', TmdbClient::besterTreffer($treffer, ' erste  HAUPTROLLE '), 9001);
pruefe('Mehrere ohne gleichen Namen: offen', TmdbClient::besterTreffer($tmdb->personSuchen('Hauptrolle'), 'Hauptrolle'), null);
pruefe('Ein einziger Treffer gilt', TmdbClient::besterTreffer($tmdb->personSuchen('Zweite Haupt'), 'Zweite Haupt'), 9002);
pruefe('Ohne Treffer keiner', TmdbClient::besterTreffer([], 'Niemand'), null);

// ---------------------------------------------------------------------------
echo "\n== 2  Die Besetzung im Bestand\n";

// Die Tabelle kam mit Schema 39; spaetere Fassungen zaehlen weiter.
pruefe('Schema ab 39 und Abgleichstand 6', [Version::SCHEMA >= 39, RefreshMetadataTask::STAND], [true, 6]);

$dorn    = (int) $database->scalar("SELECT id FROM media_item WHERE media_type = 'movie' AND tmdb_id = 693134");
$exilant = (int) $database->scalar("SELECT id FROM media_item WHERE media_type = 'series' AND tmdb_id = 63639");
$mantel  = (int) $database->scalar("SELECT id FROM media_item WHERE media_type = 'movie' AND title = 'Mantel'");

pruefe('Der Abgleich verzeichnet die Besetzung mit Nummer',
    (int) $database->scalar('SELECT COUNT(*) FROM media_person WHERE person_id = 9001'), 5);
pruefe('Mit Name, Rolle und Bild',
    $database->one('SELECT name, rolle, bild FROM media_person WHERE item_id = ? AND person_id = 9001', [$dorn]),
    ['name' => 'Erste Hauptrolle', 'rolle' => 'Held', 'bild' => '/a.jpg']);
pruefe('In der Reihenfolge des Abspanns',
    array_map('intval', array_column($database->all(
        'SELECT reihenfolge FROM media_person WHERE item_id = ? ORDER BY person_id', [$dorn]), 'reihenfolge')),
    [0, 1, 2]);
pruefe('Wer keine Nummer hat, steht nicht darin',
    (int) $database->scalar("SELECT COUNT(*) FROM media_person WHERE name = 'Nebenrolle'"), 0);
pruefe('Bei Serien die Rolle aus «roles»',
    $database->scalar('SELECT rolle FROM media_person WHERE item_id = ? AND person_id = 9001', [$exilant]),
    'Kommissar Berg');

// Ein neuer Abgleich ersetzt, was da stand.
$database->execute(
    "INSERT INTO media_person (item_id, person_id, name, reihenfolge) VALUES (?, 1, 'Veraltet', 9)", [$dorn]
);

$abgleich = new class ($database, $config, new Logger($database, 'test', false)) extends RefreshMetadataTask {
    protected function httpClient(): HttpClientInterface
    {
        return new FakeTmdbHttp();
    }
};
$abgleich->run(['item_id' => $dorn], new TaskProgress($database,
    $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started'])));

pruefe('Ein neuer Abgleich räumt Veraltetes weg',
    (int) $database->scalar('SELECT COUNT(*) FROM media_person WHERE item_id = ? AND person_id = 1', [$dorn]), 0);
pruefe('Und schreibt die Besetzung neu',
    (int) $database->scalar('SELECT COUNT(*) FROM media_person WHERE item_id = ?', [$dorn]), 3);

// Nach einem Paketupdate laeuft der neue Code einen Augenblick vor der
// Migration. Ein Abgleich in diesem Fenster darf den Eintrag nicht auf den
// neuen Stand setzen, solange die Besetzung nicht verzeichnet ist.
$database->execute('UPDATE media_item SET metadata_version = 5 WHERE id = ?', [$dorn]);
$database->execute('RENAME TABLE media_person TO media_person_spaeter');

try {
    $abgleich->run(['item_id' => $dorn], new TaskProgress($database,
        $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started'])));
} finally {
    $database->execute('RENAME TABLE media_person_spaeter TO media_person');
}

pruefe('Ohne Tabelle bleibt der alte Stand, der Eintrag kommt wieder dran',
    (int) $database->scalar('SELECT metadata_version FROM media_item WHERE id = ?', [$dorn]), 5);

$abgleich->run(['item_id' => $dorn], new TaskProgress($database,
    $database->insert('command', ['name' => 'RefreshMetadata', 'status' => 'started'])));
pruefe('Danach holt der nächste Lauf ihn nach',
    [(int) $database->scalar('SELECT metadata_version FROM media_item WHERE id = ?', [$dorn]),
     (int) $database->scalar('SELECT COUNT(*) FROM media_person WHERE item_id = ?', [$dorn])], [6, 3]);

$weg = $eintrag('movie', 'Zum Löschen', 2001);
$database->execute("INSERT INTO media_person (item_id, person_id, name) VALUES (?, 9001, 'Erste Hauptrolle')", [$weg]);
$database->execute('DELETE FROM media_item WHERE id = ?', [$weg]);
pruefe('Mit dem Eintrag geht seine Besetzung',
    (int) $database->scalar('SELECT COUNT(*) FROM media_person WHERE item_id = ?', [$weg]), 0);

// ---------------------------------------------------------------------------
echo "\n== 3  Abgleich mit dem Bestand\n";

$konrad = (int) $database->scalar("SELECT id FROM app_user WHERE username = 'konrad'");

// Ein offener Antrag, ein laufender Download, ein gesuchter Titel ohne Datei.
$database->insert('request', [
    'media_type' => 'movie', 'metadata_source' => 'tmdb', 'metadata_id' => '2270', 'tmdb_id' => 2270,
    'title' => 'Der Wolkenfischer', 'year' => 2007, 'status' => 'pending', 'requested_by' => $konrad,
]);
$laedt = $eintrag('movie', 'Lädt gerade', 2020, 555001);
$client = $database->insert('download_client', ['name' => 'Darstellertest', 'implementation' => 'nzbget', 'enabled' => 0, 'settings' => '{}']);
$database->insert('queue_item', ['item_id' => $laedt, 'download_client_id' => $client, 'download_id' => 'd-1',
    'title' => 'Laedt.Gerade.2020.1080p', 'quality_id' => 3, 'status' => 'downloading']);
$eintrag('movie', 'Wird gesucht', 2021, 555002);

$database->execute('UPDATE media_item SET tmdb_id = NULL WHERE id = ?', [$mantel]);

$liste = static fn (string $art, int $nummer, string $titel, ?int $jahr): array
    => ['art' => $art, 'tmdb_id' => $nummer, 'title' => $titel, 'year' => $jahr];

$zustaende = (new Bestandsabgleich($database))->zustaende([
    $liste('movie', 693134, 'Dorn: Part Two', 2024),
    $liste('movie', 603, 'Mantel', 1999),
    $liste('movie', 2270, 'Der Wolkenfischer', 2007),
    $liste('movie', 18240, 'Selbst ist der Koch', 2009),
    $liste('series', 63639, 'The Exilant', 2015),
    $liste('movie', 555001, 'Lädt gerade', 2020),
    $liste('movie', 555002, 'Wird gesucht', 2021),
    $liste('series', 693134, 'Dorn: Part Two', 2024),
]);
$nur = static fn (string $s): string => $zustaende[$s]['zustand'] ?? 'nichts';

pruefe('Im Bestand über die Nummer', $nur('movie:693134'), 'vorhanden');
pruefe('Mit dem Eintrag dazu', $zustaende['movie:693134']['item_id'] ?? null, $dorn);
pruefe('Ein Eintrag ohne Nummer über Titel und Jahr', $nur('movie:603'), 'vorhanden');
pruefe('Seine Nummer wird nachgetragen',
    (int) $database->scalar('SELECT tmdb_id FROM media_item WHERE id = ?', [$mantel]), 603);
pruefe('Ein offener Antrag ist «angefragt»', $nur('movie:2270'), 'angefragt');
pruefe('Was nirgends steht, fehlt', $nur('movie:18240'), 'fehlt');
pruefe('Eine Serie mit Dateien ist da', $nur('series:63639'), 'vorhanden');
pruefe('Ein laufender Download heisst «lädt»', $nur('movie:555001'), 'laedt');
pruefe('Ein Eintrag ohne Datei wird gesucht', $nur('movie:555002'), 'vorgemerkt');
pruefe('Dieselbe Nummer bei einer Serie ist ein anderer Titel', $nur('series:693134'), 'fehlt');

// Titel und Jahr muessen beide passen, und ein Eintrag zaehlt nur einmal.
$database->execute('UPDATE media_item SET tmdb_id = NULL WHERE id = ?', [$mantel]);
$zwei = (new Bestandsabgleich($database))->zustaende([
    $liste('movie', 604, 'Mantel', 2003),
    $liste('movie', 701, 'Mantel', 1999),
    $liste('movie', 702, 'Mantel', 1999),
]);
pruefe('Anderes Jahr, anderer Film', $zwei['movie:604']['zustand'], 'fehlt');
pruefe('Ein Eintrag passt zu höchstens einem Titel',
    [$zwei['movie:701']['zustand'], $zwei['movie:702']['zustand']], ['vorhanden', 'fehlt']);
pruefe('Ohne Titel kein Abgleich', (new Bestandsabgleich($database))->zustaende([]), []);
$database->execute('UPDATE media_item SET tmdb_id = 603 WHERE id = ?', [$mantel]);

// ---------------------------------------------------------------------------
echo "\n== 4  Die Seite\n";

foreach ([9001, 9002, 9003, 9005] as $id) {
    file_put_contents("$cache/person-$id.json", json_encode($tmdb->person($id), JSON_UNESCAPED_UNICODE));
}
@unlink("$cache/tmdb-pause");

file_put_contents($root . '/router.php', <<<'PHP'
<?php
$pfad = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($pfad !== '/' && is_file(__DIR__ . '/public' . $pfad)) { return false; }
require __DIR__ . '/public/index.php';
PHP);

$protokoll = tempnam(sys_get_temp_dir(), 'darsteller-server');
$server    = proc_open(
    ['php', '-S', '127.0.0.1:8216', '-t', 'public', 'router.php'],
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

for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', 8216) === false; $i++) {
    usleep(100_000);
}

/**
 * @param list<string> $kopf
 * @return array{code:int, text:string, ziel:string}
 */
function abruf(string $methode, string $pfad, ?string $dose, array $kopf = [], ?string $rumpf = null): array
{
    $c = curl_init('http://127.0.0.1:8216' . $pfad);
    curl_setopt_array($c, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $methode,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => $kopf,
    ]);

    if ($dose !== null) {
        curl_setopt($c, CURLOPT_COOKIEFILE, $dose);
        curl_setopt($c, CURLOPT_COOKIEJAR, $dose);
    }

    if ($rumpf !== null) {
        curl_setopt($c, CURLOPT_POSTFIELDS, $rumpf);
    }

    $text = (string) curl_exec($c);

    return ['code' => (int) curl_getinfo($c, CURLINFO_HTTP_CODE), 'text' => $text,
        'ziel' => (string) curl_getinfo($c, CURLINFO_REDIRECT_URL)];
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

function anmelden(string $name): string
{
    $dose = (string) tempnam(sys_get_temp_dir(), 'darsteller-keks');
    abruf('GET', '/login', $dose);
    abruf('POST', '/login', $dose, [], http_build_query(['_token' => merkmal($dose), 'username' => $name,
        'password' => 'einsehrlangespw']));

    return $dose;
}

/** @param array<string, mixed> $rumpf */
function senden(string $dose, string $pfad, array $rumpf = [], bool $mitMerkmal = true): array
{
    $kopf = ['Content-Type: application/json'];

    if ($mitMerkmal) {
        $kopf[] = 'X-CSRF-Token: ' . merkmal($dose);
    }

    $antwort = abruf('POST', $pfad, $dose, $kopf, (string) json_encode($rumpf));

    return [$antwort['code'], json_decode($antwort['text'], true) ?: []];
}

$zaehle = static fn (string $text, string $muster): int => substr_count($text, $muster);

$kennwort = password_hash('einsehrlangespw', PASSWORD_DEFAULT);
$database->insert('app_user', ['username' => 'lotte', 'display_name' => 'Lotte', 'role' => 'requester',
    'password_hash' => $kennwort, 'request_limit' => 2]);
$database->insert('app_user', ['username' => 'bruno', 'display_name' => 'Bruno', 'role' => 'requester',
    'password_hash' => $kennwort, 'auto_approve' => 1]);

$admin  = anmelden('konrad');
$lotte = anmelden('lotte');
$bruno  = anmelden('bruno');

$seite = abruf('GET', '/darsteller/9001', $admin);
$html  = \App\Testing\Vorlage::mitSkripten($seite['text']);
$alter = (new DateTimeImmutable('1971-03-31'))->diff(new DateTimeImmutable('today'))->y;

pruefe('Die Darstellerseite antwortet', $seite['code'], 200);
pruefe('Mit Name und Bezeichnung',
    str_contains($html, '<h1>Erste Hauptrolle</h1>') && str_contains($html, '>Darsteller</div>'), true);
pruefe('Geburtstag deutsch, mit Ort', str_contains($html, 'Geboren am 31. März 1971 in Musterstadt, Schottland'), true);
pruefe('Und dem Alter', str_contains($html, "<span>$alter Jahre</span>"), true);
pruefe('Der Bereich deutsch', str_contains($html, '<span>Schauspiel</span>'), true);
pruefe('Die englische Beschreibung ist als englisch markiert', $zaehle($html, 'id="darsteller-bio" lang="en"'), 1);
pruefe('Zehn Titel als Poster und als Zeile',
    [$zaehle($html, 'class="card darsteller__titel'), $zaehle($html, 'class="row darsteller__zeile"')], [10, 10]);
pruefe('Was keine Rolle ist, steht nicht da',
    preg_match('/Hinter den Kulissen|The Late Evening|Abendjournal|Nicht jugendfrei/', $html), 0);
pruefe('Was im Bestand steht, ist da',
    $zaehle($html, 'class="card darsteller__titel card--vorhanden"'), 6);
pruefe('Ein angefragter Titel ist «angefragt»',
    (bool) preg_match('/card--angefragt" data-schluessel="movie:2270"/', $html), true);
pruefe('Die Zahlen oben',
    str_contains($html, '6 im Bestand</span>') && str_contains($html, '8 Filme</span>') && str_contains($html, '2 Serien</span>'),
    true);
pruefe('Zum Eintrag, was im Bestand ist', str_contains($html, 'href="/eintrag/' . $dorn . '"'), true);
pruefe('«Mantel» über den nachgetragenen Eintrag', str_contains($html, 'href="/eintrag/' . $mantel . '"'), true);
pruefe('Ein fehlender Film zur Vorschau', str_contains($html, 'href="/vorschau/18240"'), true);
pruefe('Eine fehlende Serie ohne Verweis',
    (bool) preg_match('/data-schluessel="series:1399"[^>]*>\s*<div class="darsteller__bildlink">/', $html), true);
pruefe('Verwalter nehmen auf', $zaehle($html, 'data-text="+ aufnehmen"'), 6);
pruefe('Mit dem Posterpfad für den Antrag', str_contains($html, 'data-poster="/koch.jpg"'), true);
pruefe('Die Jahrzehnte für die Liste',
    str_contains($html, 'data-jahrzehnt="2020er"') && str_contains($html, 'data-jahrzehnt="Ohne Termin"'), true);
pruefe('Ohne Termin sortiert ganz oben ein', str_contains($html, 'data-jahr="9999"'), true);
pruefe('Die Ansicht folgt dem Bestand: Liste',
    str_contains($html, 'id="darsteller-poster" hidden') && !str_contains($html, 'id="darsteller-liste" hidden'), true);
pruefe('Die Auswahl schickt an die Aufnahme',
    str_contains($html, 'data-url-darsteller-aufnehmen="/darsteller/aufnehmen"')
    && str_contains($html, 'foyerPost(darstellerDaten.urlDarstellerAufnehmen'), true);
pruefe('Verwalter können die Angaben auffrischen', str_contains($html, 'darstellerAuffrischen(this)'), true);
pruefe('Die Quelle steht dabei',
    str_contains($html, 'https://www.themoviedb.org/person/9001') && str_contains($html, 'Angaben von'), true);
pruefe('Die Farbe kommt aus dem Porträt', str_contains($html, "querySelector('#detail .card__art img, #detail img[data-farbe]')"), true);

$database->execute("UPDATE app_user SET preferences = '{\"view\":\"poster\"}' WHERE id = ?", [$konrad]);
$poster = abruf('GET', '/darsteller/9001', $admin)['text'];
pruefe('Mit Postern im Bestand auch hier Poster',
    str_contains($poster, 'id="darsteller-liste" hidden') && !str_contains($poster, 'id="darsteller-poster" hidden'), true);

$zweiteSeite = abruf('GET', '/darsteller/9002', $admin)['text'];
pruefe('Eine Darstellerin heisst so', str_contains($zweiteSeite, '>Darstellerin</div>'), true);
pruefe('Mit Todestag und Alter beim Tod', str_contains($zweiteSeite, 'Gestorben am 20. August 2011 mit 71 Jahren'), true);
pruefe('Die deutsche Beschreibung ohne Sprachmarke',
    str_contains($zweiteSeite, 'id="darsteller-bio">') && !str_contains($zweiteSeite, 'lang="en"'), true);
pruefe('Ohne Foto der Name als Fläche', str_contains($zweiteSeite, '<div class="card__empty">Zweite Hauptrolle</div>'), true);
pruefe('Ohne Serien keine Serienzahl', preg_match('/class="chip">\d+ Serien?<\/span>/', $zweiteSeite), 0);

$antrag = abruf('GET', '/darsteller/9001', $lotte)['text'];
pruefe('Antragsteller fragen an', $zaehle($antrag, 'data-text="+ anfragen"'), 6);
pruefe('Und frischen nichts auf', str_contains($antrag, 'darstellerAuffrischen(this)'), false);

$handy = \App\Testing\Vorlage::mitSkripten(abruf('GET', '/darsteller/9001', $admin, ['Sec-CH-UA-Mobile: ?1'])['text']);
pruefe('Am Telefon die eigene Fassung', str_contains($handy, 'darsteller--handy'), true);
pruefe('Mit einem Plus je fehlendem Titel', $zaehle($handy, 'class="kachel__plus darsteller__wahl"'), 3);
pruefe('Ohne Liste und Sortierung',
    str_contains($handy, 'id="darsteller-zeilen"') || str_contains($handy, 'id="darsteller-sortierung"'), false);
pruefe('Die Auswahl über der Navigation', $zaehle($handy, 'class="h__auswahl"'), 1);
pruefe('Das Porträt färbt die Seite', $zaehle($handy, 'data-farbe'), 2);
pruefe('Ohne kleine Auftritte kein Schalter dafür',
    str_contains($html, 'id="darsteller-klein"') || str_contains($handy, 'id="darsteller-klein"'), false);

// Kleine Auftritte: in der Seite, aber erst auf Wunsch zu sehen.
$kurz = \App\Testing\Vorlage::mitSkripten(abruf('GET', '/darsteller/9003', $admin)['text']);
pruefe('Elf Titel als Poster und als Zeile',
    [$zaehle($kurz, 'class="card darsteller__titel'), $zaehle($kurz, 'class="row darsteller__zeile"')], [11, 11]);
pruefe('Sechs davon klein, in beiden Ansichten', $zaehle($kurz, 'data-klein="1"'), 12);
pruefe('Der Auftritt unter eigenem Namen steht nicht da', str_contains($kurz, 'Hans und Grete'), false);
pruefe('Der Schalter, aus, mit der Zahl',
    (bool) preg_match('/id="darsteller-klein" aria-pressed="false"[^>]*>Kurzauftritte <span class="toggle__zahl">6</', $kurz), true);
pruefe('Die Zahlen gelten den eigentlichen Rollen',
    str_contains($kurz, 'data-zahl="alle">5<') && str_contains($kurz, 'data-zahl="movie">3<')
    && str_contains($kurz, 'data-zahl="series">2<') && str_contains($kurz, 'data-zahl="fehlt">5<'), true);
pruefe('Oben genauso', str_contains($kurz, '3 Filme</span>') && str_contains($kurz, '2 Serien</span>'), true);
pruefe('Im Poster steht, was es ist',
    str_contains($kurz, '2012 · Kurzauftritt</div>') && str_contains($kurz, '1999 · Gastauftritt</div>'), true);
pruefe('In der Liste auch',
    str_contains($kurz, '>Film · Kurzauftritt</span>') && str_contains($kurz, '>Serie · Gastauftritt</span>'), true);
pruefe('Eine Serie mit drei Folgen bleibt eine Rolle', str_contains($kurz, '>Serie · 3 Folgen</span>'), true);
pruefe('Die Rolle sagt, dass sie ungenannt ist', str_contains($kurz, 'als Officer Ben Krause (ungenannt)'), true);
pruefe('Das Skript blendet sie aus und zählt um',
    str_contains($kurz, "el.dataset.klein === '1'") && str_contains($kurz, 'function zaehlen()'), true);

$kurzHandy = abruf('GET', '/darsteller/9003', $admin, ['Sec-CH-UA-Mobile: ?1'])['text'];
pruefe('Am Telefon derselbe Schalter',
    (bool) preg_match('/id="darsteller-klein" aria-pressed="false">Kurzauftritte <span class="toggle__zahl">6</', $kurzHandy), true);
pruefe('Mit sechs kleinen Kacheln, beschriftet',
    [$zaehle($kurzHandy, 'data-klein="1"'), str_contains($kurzHandy, '1999 · Gastauftritt</div>')], [6, true]);

$nurKlein = abruf('GET', '/darsteller/9005', $admin)['text'];
pruefe('Nur kleine Auftritte: der Schalter steht gleich an',
    str_contains($nurKlein, 'id="darsteller-klein" aria-pressed="true"'), true);

// ---------------------------------------------------------------------------
echo "\n== 5  Von der Besetzung hierher\n";

$detail = abruf('GET', '/eintrag/' . $dorn, $admin)['text'];
pruefe('Die Besetzung führt zur Darstellerseite', str_contains($detail, 'href="/darsteller/9001"'), true);
pruefe('Ohne Nummer über den Namen', str_contains($detail, 'href="/darsteller?name=Nebenrolle&amp;eintrag=' . $dorn . '"'), true);
pruefe('Die Zahl am Foto erst ab zwei Titeln', $zaehle($detail, 'class="besetzung__zahl"'), 3);
pruefe('Und sie stimmt', str_contains($detail, 'aria-label="5 Titel im Bestand">5</span>'), true);

$alles = (int) $database->scalar("SELECT id FROM media_item WHERE media_type = 'movie' AND tmdb_id = 545611");
$database->execute('UPDATE media_item SET people = ? WHERE id = ?', [json_encode(['cast' => [
    ['id' => 9001, 'name' => 'Erste Hauptrolle', 'rolle' => 'Yoda (voice)', 'bild' => null],
    ['name' => 'Er selbst', 'rolle' => 'Self', 'bild' => null],
]]), $alles]);
$stimme = abruf('GET', '/eintrag/' . $alles, $admin)['text'];
pruefe('Auch in der Besetzung heisst «(voice)» «(Stimme)»', str_contains($stimme, 'Yoda (Stimme)'), true);
pruefe('Was keine Rolle ist, bleibt dort, wie es kam', str_contains($stimme, '>Self</div>'), true);

$detailHandy = abruf('GET', '/eintrag/' . $dorn, $admin, ['Sec-CH-UA-Mobile: ?1'])['text'];
pruefe('Am Telefon genauso',
    str_contains($detailHandy, '<a class="kachel kachel--rund" href="/darsteller/9001">')
    && $zaehle($detailHandy, 'class="kachel__zahl"') === 3, true);

file_put_contents("$cache/film-424242.json", json_encode([
    'title' => 'Ein kommender Film', 'overview' => 'Kommt bald.', 'poster' => null, 'erschienen' => null,
    'runtime' => null, 'genres' => [], 'certification' => null, 'sprache' => 'en', 'reihe' => null, 'wertung' => null,
    'people' => ['cast' => [
        ['id' => 4242, 'name' => 'Gast im Film', 'rolle' => 'Gast', 'bild' => null],
        ['id' => null, 'name' => 'Ohne Nummer', 'rolle' => 'Zweiter Gast', 'bild' => null],
    ]],
], JSON_UNESCAPED_UNICODE));

$vorschau = abruf('GET', '/vorschau/424242', $admin)['text'];
pruefe('Auch aus der Vorschau eines Films',
    str_contains($vorschau, 'href="/darsteller/4242"')
    && str_contains($vorschau, 'href="/darsteller?name=Ohne+Nummer&amp;film=424242"'), true);

$weiter = abruf('GET', '/darsteller?name=' . rawurlencode('Erste Hauptrolle') . '&eintrag=' . $dorn, $admin);
pruefe('Ein bekannter Name führt über den Bestand', [$weiter['code'], parse_url($weiter['ziel'], PHP_URL_PATH)],
    [302, '/darsteller/9001']);

$weiter = abruf('GET', '/darsteller?name=' . rawurlencode('Gast im Film') . '&film=424242', $admin);
pruefe('Sonst über die Besetzung des Films', [$weiter['code'], parse_url($weiter['ziel'], PHP_URL_PATH)],
    [302, '/darsteller/4242']);

// TMDB pausiert: ohne Bestand und ohne Film bleibt nur die Personensuche.
file_put_contents("$cache/tmdb-pause", '600');
$weiter = abruf('GET', '/darsteller?name=Niemand', $admin);
pruefe('Ohne TMDB kein Raten', [$weiter['code'], str_contains($weiter['text'], 'braucht Foyer TMDB')], [503, true]);
pruefe('Ohne Namen kein Weg', abruf('GET', '/darsteller?name=', $admin)['code'], 404);

// ---------------------------------------------------------------------------
echo "\n== 6  Ohne TMDB\n";

$aus = abruf('GET', '/darsteller/4243', $admin);
pruefe('Unbekannt und TMDB stumm: 503 statt 404', $aus['code'], 503);

$config->saveSetting('tmdb_api_key', '');
$aus = abruf('GET', '/darsteller/4243', $admin);
pruefe('Ohne Schlüssel sagt die Seite, was fehlt',
    [$aus['code'], str_contains($aus['text'], 'TMDB-Schlüssel')], [503, true]);
$config->saveSetting('tmdb_api_key', 'test');

$lokal = abruf('GET', '/darsteller/9011', $admin);
pruefe('Wer im Bestand mitspielt, hat trotzdem eine Seite', $lokal['code'], 200);
pruefe('Mit dem Hinweis, dass TMDB fehlt', str_contains($lokal['text'], 'TMDB antwortet gerade nicht'), true);
pruefe('Und den Titeln aus dem Bestand', $zaehle($lokal['text'], 'class="card darsteller__titel card--vorhanden"'), 4);
pruefe('Ohne Quellenangabe, die nicht stimmte', str_contains($lokal['text'], 'Angaben von'), false);

touch("$cache/person-9001.json", time() - 8 * 86400);
$alt = abruf('GET', '/darsteller/9001', $admin)['text'];
pruefe('Nach einer Woche gilt der Zwischenspeicher nicht mehr', str_contains($alt, 'TMDB antwortet gerade nicht'), true);
touch("$cache/person-9001.json");

// Eine Ablage von vor 0.8.15 kennt «klein» nicht und wird neu geholt;
// hier antwortet TMDB nicht, also bleibt der Bestand.
$frisch = (string) file_get_contents("$cache/person-9001.json");
$vorher = json_decode($frisch, true);
unset($vorher['stand']);
file_put_contents("$cache/person-9001.json", json_encode($vorher, JSON_UNESCAPED_UNICODE));
$alt = abruf('GET', '/darsteller/9001', $admin)['text'];
pruefe('Eine Ablage ohne Stand gilt nicht mehr', str_contains($alt, 'TMDB antwortet gerade nicht'), true);
file_put_contents("$cache/person-9001.json", $frisch);
@unlink("$cache/tmdb-pause");

// ---------------------------------------------------------------------------
echo "\n== 7  Aufnehmen und anfragen\n";

$database->execute('DELETE FROM command');

[$code] = senden($admin, '/darsteller/aufnehmen', ['titel' => []], false);
pruefe('Ohne Merkmal gegen fremde Seiten nichts', $code, 403);
[$code] = senden($admin, '/darsteller/aufnehmen', ['titel' => []]);
pruefe('Ohne Auswahl nichts', $code, 422);

$film  = ['art' => 'movie', 'tmdb_id' => 18240, 'titel' => 'Selbst ist der Koch', 'jahr' => '2009', 'poster' => '/koch.jpg'];
$serie = ['art' => 'series', 'tmdb_id' => 1399, 'titel' => 'Garden of Thorns', 'jahr' => '2011', 'poster' => '/dornen.jpg'];

[$code, $antwort] = senden($admin, '/darsteller/aufnehmen', ['titel' => [$film, $serie], 'staffeln' => 'erste']);
pruefe('Verwalter nehmen auf', [$code, $antwort['status'] ?? null], [201, 'aufgenommen']);
pruefe('Beide Titel', array_keys($antwort['aufgenommen'] ?? []), ['movie:18240', 'series:1399']);

$filmId  = (int) ($antwort['aufgenommen']['movie:18240'] ?? 0);
$serieId = (int) ($antwort['aufgenommen']['series:1399'] ?? 0);

pruefe('Als Einträge mit TMDB-Nummer',
    array_map('strval', $database->one('SELECT title, year, tmdb_id, metadata_source FROM media_item WHERE id = ?', [$filmId]) ?? []),
    ['title' => 'Selbst ist der Koch', 'year' => '2009', 'tmdb_id' => '18240', 'metadata_source' => 'tmdb']);
pruefe('Die Serie mit der ersten Staffel',
    (int) $database->scalar("SELECT COUNT(*) FROM command WHERE name = 'RefreshMetadata'
        AND JSON_VALUE(body, '$.item_id') = ? AND JSON_EXTRACT(body, '$.ueberwache') = JSON_ARRAY('1:*')", [$serieId]), 1);
pruefe('Ein Suchlauf für den Film, die Serie sucht nach dem Abgleich',
    $database->scalar("SELECT JSON_EXTRACT(body, '$.item_ids') FROM command WHERE name = 'SearchWanted'"),
    '[' . $filmId . ']');
pruefe('Im Protokoll steht, woher',
    (int) $database->scalar("SELECT COUNT(*) FROM app_log WHERE message = '«Selbst ist der Koch» von der Darstellerseite aufgenommen.'"), 1);

[$code, $antwort] = senden($admin, '/darsteller/aufnehmen', ['titel' => [$film, $serie]]);
pruefe('Zweimal geklickt ist kein Fehler', [$code, array_keys($antwort['schon_da'] ?? [])], [200, ['movie:18240', 'series:1399']]);

$database->execute('DELETE FROM command');
[, $antwort] = senden($admin, '/darsteller/aufnehmen', ['staffeln' => 'neueste',
    'titel' => [['art' => 'series', 'tmdb_id' => 777001, 'titel' => 'Neueste Serie', 'jahr' => '']]]);
pruefe('Die neueste Staffel',
    (int) $database->scalar("SELECT COUNT(*) FROM command WHERE name = 'RefreshMetadata'
        AND JSON_EXTRACT(body, '$.ueberwache') = JSON_ARRAY('neueste:*')"), 1);

[, $antwort] = senden($admin, '/darsteller/aufnehmen', ['staffeln' => 'alle',
    'titel' => [['art' => 'series', 'tmdb_id' => 777002, 'titel' => 'Ganze Serie', 'jahr' => '2019']]]);
$ganz = (int) ($antwort['aufgenommen']['series:777002'] ?? 0);
pruefe('Alle Staffeln: gesucht wird gleich',
    $database->scalar("SELECT JSON_EXTRACT(body, '$.item_ids') FROM command WHERE name = 'SearchWanted'"), '[' . $ganz . ']');

[, $antwort] = senden($admin, '/darsteller/aufnehmen', ['titel' => [
    ['art' => 'film', 'tmdb_id' => 1, 'titel' => 'Falsche Art'],
    ['art' => 'movie', 'tmdb_id' => 0, 'titel' => 'Ohne Nummer'],
    ['art' => 'movie', 'tmdb_id' => 5, 'titel' => '  '],
]]);
pruefe('Ungültiges wird übergangen', $antwort['error'] ?? null, 'Es ist nichts ausgewählt.');

$anfragen = [
    ['art' => 'movie', 'tmdb_id' => 11130, 'titel' => 'Plötzlich Professor 2', 'jahr' => '2004', 'poster' => '/p.jpg'],
    ['art' => 'series', 'tmdb_id' => 98765, 'titel' => 'Andere Serie', 'jahr' => '2020', 'poster' => 'https://fremd.example/x.jpg'],
    ['art' => 'movie', 'tmdb_id' => 643882, 'titel' => 'Professorentausch 2', 'jahr' => '2020'],
];

[$code, $antwort] = senden($lotte, '/darsteller/aufnehmen', ['titel' => $anfragen, 'staffeln' => 'neueste']);
pruefe('Antragsteller stellen Anträge, im Rahmen ihres Kontingents',
    [$code, $antwort['angefragt'] ?? null], [201, ['movie:11130', 'series:98765']]);
pruefe('Wo es endet, sagt die Antwort', str_contains((string) ($antwort['fehler'] ?? ''), 'Kontingent'), true);

$antraege = $database->all("SELECT r.media_type, r.tmdb_id, r.poster_path, r.seasons, r.status, r.metadata_source
                              FROM request r JOIN app_user u ON u.id = r.requested_by
                             WHERE u.username = 'lotte' ORDER BY r.id");
pruefe('Offen, mit Quelle TMDB', array_column($antraege, 'status'), ['pending', 'pending']);
pruefe('Das Poster nur als TMDB-Pfad', array_column($antraege, 'poster_path'), ['/p.jpg', null]);
pruefe('Die Serie mit der neuesten Staffel, der Film ohne', array_column($antraege, 'seasons'), [null, '["neueste:*"]']);

[$code, $antwort] = senden($lotte, '/darsteller/aufnehmen', ['titel' => [$anfragen[2]]]);
pruefe('Ist das Kontingent erschöpft, geht nichts mehr', [$code, str_contains((string) ($antwort['error'] ?? ''), 'Kontingent')], [429, true]);

[$code, $antwort] = senden($bruno, '/darsteller/aufnehmen', ['titel' => [
    ['art' => 'movie', 'tmdb_id' => 2270, 'titel' => 'Der Wolkenfischer', 'jahr' => '2007'],
    ['art' => 'movie', 'tmdb_id' => 11111, 'titel' => 'Gleich freigegeben', 'jahr' => '2015'],
]]);
pruefe('Ein offener Antrag ist «schon da»', $antwort['schon_da'] ?? null, ['movie:2270']);
pruefe('Wer ohne Freigabe darf, bekommt sie gleich', [$code, $antwort['freigegeben'] ?? null], [201, ['movie:11111']]);
pruefe('Und der Titel steht im Bestand',
    (int) $database->scalar("SELECT COUNT(*) FROM media_item WHERE media_type = 'movie' AND tmdb_id = 11111"), 1);

$nachher = abruf('GET', '/darsteller/9001', $admin)['text'];
pruefe('Danach steht der Film als «wird gesucht» da',
    (bool) preg_match('/card--vorgemerkt" data-schluessel="movie:18240"/', $nachher), true);

[$code] = senden($lotte, '/darsteller/9001/auffrischen');
pruefe('Auffrischen dürfen nur Verwalter', $code, 403);
[$code, $antwort] = senden($admin, '/darsteller/9001/auffrischen');
pruefe('Auffrischen verwirft den Zwischenspeicher',
    [$code, $antwort['status'] ?? null, is_file("$cache/person-9001.json")], [200, 'verworfen', false]);

// ---------------------------------------------------------------------------
echo "\n== 8  Sauberkeit\n";

$meldungen = preg_grep('/PHP (Warning|Notice|Deprecated|Fatal|Parse)/', file($protokoll) ?: []);
pruefe('Keine PHP-Meldung im Serverprotokoll', array_values($meldungen ?: []), []);

foreach ([$admin, $lotte, $bruno, $protokoll] as $datei) {
    @unlink($datei);
}

@unlink("$cache/film-424242.json");
@unlink("$cache/person-9002.json");

printf("\n%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);
exit($gescheitert === 0 ? 0 : 1);
