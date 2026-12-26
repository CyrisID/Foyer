<?php

declare(strict_types=1);

/**
 * Prueft die Plex-Anbindung gegen ein Doppel: Bibliotheksauffrischung samt
 * Zuordnung und Pfaduebersetzung, Zugangspruefung und die Merkliste.
 *
 * Aufruf: php tests/plex_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/doubles/FakePlexHttp.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpClientInterface;
use App\Core\Logger;
use App\Plex\PlexServerClient;
use App\Plex\PlexSettings;
use App\Plex\PlexTvClient;
use App\Task\Handler\PlexWatchlistTask;
use App\Task\TaskProgress;
use App\Testing\FakePlexHttp;

$settings = require __DIR__ . '/../config/config.php';
$database = new Database($settings['db']);
$config   = new Config($database, __DIR__ . '/../config/config.php');
$logger   = new Logger($database, 'test', false);

$bestanden = 0;
$gescheitert = 0;

function pruefe(string $was, mixed $ist, mixed $soll): void
{
    global $bestanden, $gescheitert;

    if ($ist === $soll) {
        printf("  %-56s ok\n", $was);
        $bestanden++;

        return;
    }

    printf("  %-56s FEHLGESCHLAGEN (erwartet %s, war %s)\n", $was,
        var_export($soll, true), var_export($ist, true));
    $gescheitert++;
}

// --- 1  Bibliotheken und Zuordnung ----------------------------------------

echo "\n== 1  Bibliothek auffrischen\n";

$plex = new PlexSettings(
    aktiv: true, host: '127.0.0.1', port: 32400, ssl: false, urlBase: '',
    token: 'gutes-merkmal', machineId: 'abc123', bibliothekAktualisieren: true,
    anmeldung: true, watchlist: true, mapFrom: '', mapTo: '', clientId: 'test'
);

$http   = new FakePlexHttp();
$client = new PlexServerClient($http, $plex, $logger);

pruefe('Drei Bibliotheken gefunden', count($client->bibliotheken()), 3);
pruefe('Serverkennung gelesen', $client->machineId(), 'abc123');

$client->auffrischen(['/tmp/medien/filme/Dorn (2021)']);
pruefe('Film der Filmbibliothek zugeordnet', $http->aufgefrischt[0]['bibliothek'] ?? '', '1');

$http = new FakePlexHttp();
(new PlexServerClient($http, $plex, $logger))->auffrischen(['/tmp/medien/serien/Damm']);
pruefe('Serie der Serienbibliothek zugeordnet', $http->aufgefrischt[0]['bibliothek'] ?? '', '2');

// Die verschachtelte Bibliothek muss gewinnen, sonst frischte Foyer den
// falschen Bereich auf und Plex saehe die Folge nicht.
$http = new FakePlexHttp();
(new PlexServerClient($http, $plex, $logger))->auffrischen(['/tmp/medien/serien/doku/Planet Erde']);
pruefe('Genauere Unterbibliothek gewinnt', $http->aufgefrischt[0]['bibliothek'] ?? '', '3');

// Je Bibliothek nur ein Anstoss, auch bei zehn Dateien.
$http = new FakePlexHttp();
(new PlexServerClient($http, $plex, $logger))->auffrischen([
    '/tmp/medien/serien/Damm', '/tmp/medien/serien/Damm', '/tmp/medien/serien/Chronisten',
    '/tmp/medien/filme/Dorn (2021)',
]);
pruefe('Je Bibliothek nur ein Anstoss', count($http->aufgefrischt), 2);

$http = new FakePlexHttp();
$angestossen = (new PlexServerClient($http, $plex, $logger))->auffrischen(['/woanders/kram']);
pruefe('Unbekannter Pfad stoesst nichts an', $angestossen, 0);

// --- 2  Pfaduebersetzung ---------------------------------------------------

echo "\n== 2  Pfaduebersetzung\n";

$uebersetzt = new PlexSettings(
    aktiv: true, host: '127.0.0.1', port: 32400, ssl: false, urlBase: '',
    token: 'gutes-merkmal', machineId: 'abc123', bibliothekAktualisieren: true,
    anmeldung: false, watchlist: false,
    mapFrom: 'D:\\Medien', mapTo: '/tmp/medien', clientId: 'test'
);

pruefe('Windows-Pfad wird uebersetzt',
    $uebersetzt->uebersetze('D:\\Medien\\serien\\Damm'), '/tmp/medien/serien/Damm');
pruefe('Fremder Pfad bleibt unberuehrt',
    $uebersetzt->uebersetze('E:\\Anderes\\X'), 'E:\\Anderes\\X');

$http = new FakePlexHttp();
(new PlexServerClient($http, $uebersetzt, $logger))->auffrischen(['D:\\Medien\\serien\\Damm']);
pruefe('Plex bekommt den uebersetzten Pfad',
    $http->aufgefrischt[0]['pfad'] ?? '', '/tmp/medien/serien/Damm');
pruefe('Und die richtige Bibliothek', $http->aufgefrischt[0]['bibliothek'] ?? '', '2');

// --- 3  plex.tv: Anmeldung und Zugang -------------------------------------

echo "\n== 3  Anmeldung und Zugang\n";

$tv = new PlexTvClient(new FakePlexHttp(), 'test-geraet');

$pin = $tv->pinAnfordern();
pruefe('Anmeldekennung angefordert', $pin['code'], 'ABCD');
pruefe('Kennung eingeloest', $tv->pinEinloesen($pin['id']), 'gutes-merkmal');

$adresse = $tv->anmeldeAdresse('ABCD', 'http://foyer.test/login/plex/rueckkehr');
pruefe('Adresse enthaelt die Geraetekennung', str_contains($adresse, 'test-geraet'), true);
pruefe('Adresse enthaelt die Rueckkehr', str_contains($adresse, 'rueckkehr'), true);

$konto = $tv->konto('gutes-merkmal');
pruefe('Konto gelesen', $konto['username'], 'konrad');

try {
    $tv->konto('falsches-merkmal');
    pruefe('Falsches Merkmal wird abgelehnt', 'kein Fehler', 'Fehler erwartet');
} catch (\RuntimeException $fehler) {
    pruefe('Falsches Merkmal wird abgelehnt', str_contains($fehler->getMessage(), 'abgelehnt'), true);
}

$konten = $tv->freigegebeneKonten('gutes-merkmal', 'abc123');
pruefe('Drei Konten bei plex.tv', count($konten), 3);
pruefe('Anna hat Zugang', $tv->hatZugang('gutes-merkmal', 'abc123', 8801), true);
pruefe('Fremder hat keinen Zugang', $tv->hatZugang('gutes-merkmal', 'abc123', 8803), false);
pruefe('Unbekannte Kennung hat keinen Zugang', $tv->hatZugang('gutes-merkmal', 'abc123', 9999), false);
// Der Besitzer steht in keiner Freigabeliste, auch nicht in seiner eigenen.
pruefe('Der Besitzer hat Zugang', $tv->hatZugang('gutes-merkmal', 'abc123', 4711), true);

$fremd = new PlexTvClient(new FakePlexHttp(freigegeben: false), 'test-geraet');
pruefe('Anderer Server zaehlt nicht', $fremd->hatZugang('gutes-merkmal', 'abc123', 8801), false);
pruefe('Der Besitzer braucht keine Freigabe', $fremd->hatZugang('gutes-merkmal', 'abc123', 4711), true);

// --- 4  Merkliste ----------------------------------------------------------

echo "\n== 4  Merkliste als Antragsquelle\n";

$liste = $tv->merkliste('gutes-merkmal');
pruefe('Drei Eintraege gelesen', count($liste), 3);
pruefe('TMDB-Nummer aus den Kennungen', $liste[0]['tmdb'], 329865);
pruefe('Serie als Serie erkannt', $liste[1]['art'], 'series');
pruefe('Eintrag ohne TMDB-Nummer bleibt leer', $liste[2]['tmdb'], null);

// Aufgabe gegen die echte Datenbank laufen lassen. Voraussetzung ist ein
// sauberer Ausgangszustand: bleiben Einträge aus einem früheren Lauf stehen,
// gilt die Merkliste beim nächsten Mal als bereits bekannt.
$database->execute('DELETE FROM request WHERE tmdb_id IN (?, ?)', [329865, 95396]);
$database->execute('DELETE FROM media_unit WHERE item_id IN (SELECT id FROM media_item WHERE tmdb_id IN (?, ?))', [329865, 95396]);
$database->execute('DELETE FROM media_item WHERE tmdb_id IN (?, ?)', [329865, 95396]);
$database->execute("DELETE FROM command WHERE name IN ('SearchWanted', 'RefreshMetadata')");
$database->execute('UPDATE app_user SET plex_token = NULL');

$konto = $database->one('SELECT id FROM app_user WHERE role = ? LIMIT 1', ['admin']);
$database->update('app_user', ['plex_token' => 'gutes-merkmal'], 'id = ?', [$konto['id']]);

$config->saveSetting('plex_enabled', '1');
$config->saveSetting('plex_watchlist', '1');

final class TestWatchlist extends PlexWatchlistTask
{
    protected function httpClient(): HttpClientInterface
    {
        return new FakePlexHttp();
    }
}

$auftrag = $database->insert('command', ['name' => 'PlexWatchlist', 'status' => 'started']);
(new TestWatchlist($database, $config, $logger))->run([], new TaskProgress($database, $auftrag));

pruefe('Zwei Antraege angelegt',
    (int) $database->scalar('SELECT COUNT(*) FROM request WHERE tmdb_id IN (?, ?)', [329865, 95396]), 2);
pruefe('Administrator gibt sich selbst frei',
    $database->scalar('SELECT status FROM request WHERE tmdb_id = ?', [329865]), 'approved');
pruefe('Eintrag wurde angelegt',
    (int) $database->scalar('SELECT COUNT(*) FROM media_item WHERE tmdb_id = ?', [329865]), 1);
pruefe('Suche eingereiht',
    (int) $database->scalar("SELECT COUNT(*) FROM command WHERE name = 'SearchWanted' AND body LIKE ?",
        ['%' . $database->scalar('SELECT id FROM media_item WHERE tmdb_id = ?', [329865]) . '%']) > 0, true);

// Eine Serie aus der Merkliste meint nicht mehr alles. Bis 0.8.12 wurde jede
// Staffel ueberwacht und gesucht, samt Extras.
$serieAusListe = (int) $database->scalar('SELECT id FROM media_item WHERE tmdb_id = ?', [95396]);
pruefe('Die Serie meint die erste Staffel (Vorgabe)',
    $database->scalar('SELECT seasons FROM request WHERE tmdb_id = ?', [95396]), '["1:*"]');
pruefe('Der Abgleich bringt die Auswahl mit', (int) $database->scalar(
    "SELECT COUNT(*) FROM command WHERE name = 'RefreshMetadata' AND JSON_VALUE(body, '$.item_id') = ?
        AND JSON_EXTRACT(body, '$.ueberwache') = JSON_ARRAY('1:*')", [$serieAusListe]), 1);
pruefe('Gesucht wird erst, wenn die Auswahl steht', (int) $database->scalar(
    "SELECT COUNT(*) FROM command WHERE name = 'SearchWanted' AND JSON_VALUE(body, '$.item_id') = ?", [$serieAusListe]), 0);

// Zweiter Lauf darf nichts doppeln.
$auftrag2 = $database->insert('command', ['name' => 'PlexWatchlist', 'status' => 'started']);
(new TestWatchlist($database, $config, $logger))->run([], new TaskProgress($database, $auftrag2));

pruefe('Zweiter Lauf legt nichts doppelt an',
    (int) $database->scalar('SELECT COUNT(*) FROM request WHERE tmdb_id IN (?, ?)', [329865, 95396]), 2);

// --- 4b Kontingent und Staffelvorgabe -----------------------------------------

echo "\n== 4b Die Merkliste hält das Kontingent ein\n";

$merklisteNeu = static function () use ($database): void {
    $database->execute('DELETE FROM request WHERE tmdb_id IN (?, ?)', [329865, 95396]);
    $database->execute('DELETE FROM media_item WHERE tmdb_id IN (?, ?)', [329865, 95396]);
    $database->execute("DELETE FROM command WHERE name IN ('SearchWanted', 'RefreshMetadata')");
};
$merklisteLauf = static function () use ($database, $config, $logger): void {
    (new TestWatchlist($database, $config, $logger))->run([], new TaskProgress($database,
        $database->insert('command', ['name' => 'PlexWatchlist', 'status' => 'started'])));
};
$antraege = static fn (): int => (int) $database->scalar('SELECT COUNT(*) FROM request WHERE tmdb_id IN (?, ?)', [329865, 95396]);

// Bis 0.8.12 legte die Merkliste Antraege an, so viele darauf standen,
// waehrend derselbe Nutzer in Foyer nach dem Kontingent abgewiesen wurde.
$merklisteNeu();
$database->execute('DELETE FROM request WHERE requested_by = ?', [$konto['id']]);
$database->update('app_user', ['request_limit' => 1], 'id = ?', [$konto['id']]);
$merklisteLauf();
pruefe('Mit einem Antrag im Monat: einer', $antraege(), 1);
pruefe('Und einmal gesagt, dass einer wartet', (int) $database->scalar(
    "SELECT COUNT(*) FROM app_log WHERE message LIKE '%Kontingent von 1 Anträgen%1 Eintrag wartet%'"), 1);
$merklisteLauf();
pruefe('Beim nächsten Abruf nicht noch einmal', (int) $database->scalar(
    "SELECT COUNT(*) FROM app_log WHERE message LIKE '%Kontingent von 1 Anträgen%'"), 1);
$database->update('app_user', ['request_limit' => null], 'id = ?', [$konto['id']]);
$merklisteLauf();
pruefe('Ist wieder Platz, kommt der Rest', $antraege(), 2);
pruefe('Und der Vermerk ist weg', $config->setting('merkliste_kontingent_' . $konto['id']), null);

$merklisteNeu();
$config->saveSetting('plex_watchlist_staffeln', 'alle');
$merklisteLauf();
pruefe('Auf «alle Staffeln» gestellt: ohne Auswahl, wie bisher',
    $database->scalar('SELECT seasons FROM request WHERE tmdb_id = ?', [95396]), null);
pruefe('Und gleich gesucht', (int) $database->scalar(
    "SELECT COUNT(*) FROM command WHERE name = 'SearchWanted' AND JSON_VALUE(body, '$.item_id') = ?",
    [(int) $database->scalar('SELECT id FROM media_item WHERE tmdb_id = ?', [95396])]), 1);
$merklisteNeu();
$config->saveSetting('plex_watchlist_staffeln', 'neueste');
$merklisteLauf();
pruefe('«Die neueste Staffel» wird als solche übergeben',
    $database->scalar('SELECT seasons FROM request WHERE tmdb_id = ?', [95396]), '["neueste:*"]');
$config->loeschen('plex_watchlist_staffeln');

// --- 5  Abgeschaltet heisst abgeschaltet ----------------------------------

echo "\n== 5  Schalter greifen\n";

$config->saveSetting('plex_watchlist', '0');
$database->execute('DELETE FROM request WHERE tmdb_id = ?', [95396]);

$auftrag3 = $database->insert('command', ['name' => 'PlexWatchlist', 'status' => 'started']);
(new TestWatchlist($database, $config, $logger))->run([], new TaskProgress($database, $auftrag3));

pruefe('Abgeschaltete Merkliste tut nichts',
    (int) $database->scalar('SELECT COUNT(*) FROM request WHERE tmdb_id = ?', [95396]), 0);

$aus = new PlexSettings(
    aktiv: false, host: '127.0.0.1', port: 32400, ssl: false, urlBase: '',
    token: 'gutes-merkmal', machineId: '', bibliothekAktualisieren: true,
    anmeldung: false, watchlist: false, mapFrom: '', mapTo: '', clientId: 'test'
);
pruefe('Ohne Host gilt der Server als unerreichbar',
    (new PlexSettings(true, '', 32400, false, '', 'x', '', true, false, false, '', '', 'x'))->serverErreichbar(), false);
pruefe('Ohne Merkmal ebenfalls',
    (new PlexSettings(true, 'host', 32400, false, '', '', '', true, false, false, '', '', 'x'))->serverErreichbar(), false);

// Aufraeumen
$config->saveSetting('plex_enabled', '0');
$database->execute('UPDATE app_user SET plex_token = NULL');
// --- Bilder werden verkleinert geholt --------------------------------------

echo "\n== Plex verkleinert selbst\n";

// Bis 0.53 verwarf der poster-Filter die Groesse fuer Plex-Pfade und holte das
// Bild in Originalgroesse: bei Plex typisch 1000x1500 und mehrere hundert
// Kilobyte, fuer eine Kachel von hundert Pixeln Breite. Ueber eine
// VPN-Verbindung laeuft jedes davon ueber die heimische Upload-Leitung.
$einstieg = (string) file_get_contents(dirname(__DIR__) . '/public/index.php');
$steuer   = (string) file_get_contents(dirname(__DIR__) . '/src/Web/Controller/PlexController.php');

pruefe('Der Filter gibt die Breite mit',
    str_contains($einstieg, 'Bildadresse::fuer(')
    && \App\Web\Bildadresse::fuer('s:/library/metadata/7/thumb/1', 'w185', '/foyer')
        === '/foyer/plex-bild?pfad=s%3A%2Flibrary%2Fmetadata%2F7%2Fthumb%2F1&breite=185', true);
pruefe('Und die Weiterreichung nimmt sie an', str_contains($steuer, "\$_GET['breite']"), true);
pruefe('Plex wird zum Verkleinern gebeten',
    str_contains($steuer, 'photo/:/transcode'), true);

// Auf Stufen festgelegt: sonst legte jede krumme Zahl eine eigene Datei an.
$stufe = static function (int $b): int {
    return match (true) {
        $b <= 0 => 0, $b <= 185 => 185, $b <= 342 => 342, $b <= 500 => 500, default => 780,
    };
};

pruefe('Krumme Werte fallen auf eine Stufe', [$stufe(120), $stufe(200), $stufe(9999)], [185, 342, 780]);
pruefe('Ohne Angabe bleibt es beim Original', $stufe(0), 0);

// Der Schluessel muss die Breite enthalten, sonst ueberschreiben sich die
// Fassungen desselben Bildes gegenseitig. Seit 0.8.11 bilden beide Wege ihn
// an derselben Stelle (App\Plex\PlexBild::ablage).
$bild = (string) file_get_contents(dirname(__DIR__) . '/src/Plex/PlexBild.php');

pruefe('Der Schlüssel unterscheidet die Größen',
    \App\Plex\PlexBild::ablage('/x', 's:/library/metadata/1/thumb/2', 185)
        !== \App\Plex\PlexBild::ablage('/x', 's:/library/metadata/1/thumb/2', 342), true);
pruefe('Controller und kurze Bahn legen gleich ab',
    str_contains($steuer, 'PlexBild::ablage(') && str_contains($einstieg, 'PlexBild::ablage($root, $bildpfad, $breite)'), true);
pruefe('Die Stufen kommen von dort',
    [\App\Plex\PlexBild::breite(120), \App\Plex\PlexBild::breite(200), \App\Plex\PlexBild::breite(9999),
     \App\Plex\PlexBild::breite(0)], [185, 342, 780, 0]);

// --- Nur Bilder ---------------------------------------------------------------

echo "\n== Nur Bilder gehen durch\n";

// Bis 0.8.10 ging jeder Pfad auf dem Plex-Server durch, solange er kein «..»
// enthielt, und Foyer reichte ihn mit dem Merkmal des Besitzers an jeden
// Angemeldeten weiter: Konten, laufende Wiedergaben, Einstellungen.
foreach ([
    's:/library/metadata/1/thumb/1790038563', 's:/library/metadata/1/art/1790038563',
    's:/library/metadata/101/role/2', 's:/library/collections/7/composite/1700000000',
    'd:/library/metadata/5d776825880197001ec967c6/thumb/1600000000',
] as $gut) {
    pruefe("Bildpfad $gut", \App\Plex\PlexBild::pruefe($gut) !== null, true);
}

foreach (['s:/accounts', 's:/status/sessions', 's:/:/prefs', 's:/library/sections/1/all',
          's:/library/metadata/1', 's:/library/metadata/1/children', 's:/system/agents',
          's:/library/metadata/1/thumb/1?X-Plex-Token=x', 'x:/library/metadata/1/thumb/1'] as $schlecht) {
    pruefe("Kein Bildpfad $schlecht", \App\Plex\PlexBild::pruefe($schlecht), null);
}

// Hinaus geht nur, was am Inhalt als Bild erkennbar ist — keine Fehlerseite,
// kein XML, kein SVG (das kann Skript tragen).
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
pruefe('Ein PNG ist ein Bild', \App\Plex\PlexBild::bildtyp($png), 'image/png');
pruefe('XML von Plex nicht', \App\Plex\PlexBild::bildtyp('<?xml version="1.0"?><MediaContainer size="1"/>'), null);
pruefe('SVG auch nicht',
    \App\Plex\PlexBild::bildtyp('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), null);
pruefe('Und nichts schon gar nicht', \App\Plex\PlexBild::bildtyp(''), null);

// --- Zwischengespeicherte Bilder --------------------------------------------

echo "\n== Bilder werden zwischengespeichert\n";

// Bisher lief jede Anfrage durch PHP zum Plex-Server. Der Browser behielt das
// Bild einen Tag; danach — und auf jedem weiteren Geraet — begann alles von
// vorn. Eine Bestandsseite mit fuenfzig Postern sind fuenfzig Anfragen an
// einen Server, der im Zweifel gerade transkodiert.
$quelle = (string) file_get_contents(dirname(__DIR__) . '/src/Web/Controller/PlexController.php');

pruefe('Es gibt einen Ablageort', str_contains($bild, 'var/cache/bilder'), true);
pruefe('Der Schlüssel ist der ganze Pfad', str_contains($bild, 'sha1($pfad . '), true);
// Ein Zwischenspeicher darf nichts kaputt machen, was ohne ihn ginge.
pruefe('Schreibfehler werden geschluckt', str_contains($quelle, '@file_put_contents'), true);

// Plex haengt an seine Bildpfade einen Zeitstempel. Der Pfad benennt damit den
// Inhalt und darf beliebig lange aufgehoben werden; ohne ihn koennte sich
// hinter derselben Adresse etwas anderes verbergen.
$lang = static fn (string $pfad): bool => preg_match('#/\d{6,}$#', $pfad) === 1;

pruefe('Ein Pfad mit Zeitstempel gilt als unveränderlich',
    $lang('/library/metadata/1/thumb/1787419126'), true);
pruefe('Einer ohne nicht', $lang('/library/metadata/1/thumb'), false);
pruefe('Und eine Umkodierung erst recht nicht', $lang('/photo/:/transcode'), false);

pruefe('Unveränderliches wird ein Jahr aufgehoben',
    str_contains($bild, 'max-age=31536000, immutable'), true);
pruefe('Alles andere einen Tag', str_contains($bild, 'max-age=86400'), true);

// Nach einem Update den halben Bestand neu vom Plex-Server zu holen waere
// unnoetig: die Bilder haengen an Plex-Pfaden, nicht an der Programmfassung.
// Beide Wege leeren den Cache ueber Updater::cacheLeeren.
$updater = (string) file_get_contents(dirname(__DIR__) . '/src/Setup/Updater.php');
pruefe('Ein Update wirft sie nicht weg',
    str_contains($updater, "basename(\$eintrag) === 'bilder'")
    && str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Setup/PaketUpdater.php'), 'Updater::cacheLeeren('), true);

// Aber ewig bleiben sie auch nicht liegen.
$wartung = (string) file_get_contents(dirname(__DIR__) . '/src/Task/Handler/HousekeepingTask.php');
pruefe('Das Aufräumen kennt sie', str_contains($wartung, 'bilderAufraeumen'), true);
// Nach Zugriff, nicht nach Alter: ein Poster, das jede Woche gebraucht wird,
// soll bleiben.
pruefe('Und geht nach dem letzten Zugriff', str_contains($wartung, 'fileatime'), true);

// --- 6  Die Anmeldung prueft jedes Mal ------------------------------------

echo "\n== 6  Die Anmeldung prüft die Freigabe jedes Mal\n";

// Bis 0.8.19 wurde nur ein unbekanntes Konto gegen die Freigaben geprueft.
// Wem der Besitzer die Freigabe danach entzog, der kam weiter herein, bis
// jemand sein Konto in Foyer loeschte.
$config->saveSetting('plex_login_enabled', '1');
$config->saveSetting('plex_token', 'gutes-merkmal');
$config->saveSetting('plex_machine_id', 'abc123');
$database->execute("DELETE FROM app_user WHERE plex_id IN (4711, 8801, 8803)");

$anna = (int) $database->insert('app_user', [
    'username' => 'plexanna', 'display_name' => 'Anna', 'password_hash' => '-', 'role' => 'requester',
    'plex_id' => 8801, 'plex_username' => 'anna',
]);
$besitzer = (int) $database->insert('app_user', [
    'username' => 'plexbesitzer', 'display_name' => 'Besitzer', 'password_hash' => '-', 'role' => 'admin',
    'plex_id' => 4711, 'plex_username' => 'konrad',
]);

/*
 * Die Rueckkehr von plex.tv, gegen ein Doppel. Die Vorlage der Anmeldeseite
 * gibt nur die Meldung aus; ist die Antwort leer, wurde weitergeleitet. Die
 * Warnung ueber bereits gesendete Kopfzeilen gehoert nicht zur Pruefung.
 */
$siegel    = new \App\Plex\PinSiegel($database);
$rueckkehr = static function (FakePlexHttp $http, ?string $keks = null) use ($database, $config, $siegel): string {
    $_COOKIE = ['foyer_plex_pin' => $keks ?? $siegel->keks(12345)];

    $controller = new \App\Web\Controller\PlexController(
        $database,
        $config,
        new \Twig\Environment(new \Twig\Loader\ArrayLoader(['login.twig' => '{{ error }}'])),
        new \App\Web\Auth($database),
        new \App\Web\Csrf(),
        new \App\Task\CommandQueue($database),
        '',
        $http,
    );

    set_error_handler(static fn (int $nr, string $text): bool => str_contains($text, 'headers already sent'));

    try {
        return $controller->loginReturn();
    } finally {
        restore_error_handler();
    }
};
$sitzungen = static fn (int $id): int
    => (int) $database->scalar('SELECT COUNT(*) FROM app_session WHERE user_id = ?', [$id]);

pruefe('Mit Freigabe kommt Anna herein', $rueckkehr(new FakePlexHttp(pinMerkmal: 'merkmal-anna')), '');
pruefe('Und hat eine Sitzung', $sitzungen($anna), 1);

// Bis 0.8.46 stand nur die Nummer im Keks, und plex.tv zaehlt sie hoch: wer
// die eines anderen eintrug, kam als dieser herein.
foreach ([
    'die Nummer allein'                => '12345',
    'die Nummer mit leerem Siegel'     => '12345.',
    'ein geratenes Siegel'             => '12345.' . str_repeat('a', 64),
    'das Siegel einer anderen Nummer'  => '12345' . strstr($siegel->keks(12346), '.'),
    'gar kein Keks'                    => '',
] as $was => $keks) {
    pruefe("Nicht herein kommt $was",
        str_contains($rueckkehr(new FakePlexHttp(pinMerkmal: 'merkmal-anna'), $keks), 'nicht abgeschlossen'), true);
}
pruefe('Und es bleibt bei der einen Sitzung', $sitzungen($anna), 1);
$schluessel = (string) $database->scalar("SELECT value FROM config WHERE name = 'anmelde_schluessel'");
pruefe('Der Schlüssel entsteht von selbst und ist lang genug', strlen($schluessel), 64);
$database->execute("UPDATE config SET value = '' WHERE name = 'anmelde_schluessel'");
pruefe('Fehlt er, wird er neu angelegt statt leer benutzt', $siegel->nummer($siegel->keks(777)) === 777
    && strlen((string) $database->scalar("SELECT value FROM config WHERE name = 'anmelde_schluessel'")) === 64, true);

pruefe('Ohne Freigabe nicht mehr, obwohl ihr Konto bekannt ist',
    $rueckkehr(new FakePlexHttp(freigegeben: false, pinMerkmal: 'merkmal-anna')),
    'Dieses Plex-Konto hat keinen Zugang zu diesem Server.');
pruefe('Keine neue Sitzung', $sitzungen($anna), 1);
pruefe('Die Abweisung steht im Protokoll', (int) $database->scalar(
    "SELECT COUNT(*) FROM app_log WHERE message LIKE '%«anna» abgewiesen%'"), 1);

// Antwortet plex.tv nicht, ist das kein Nein, und die Meldung sagt das auch.
pruefe('Ohne Antwort von plex.tv kein Zutritt',
    str_contains($rueckkehr(new FakePlexHttp(pinMerkmal: 'merkmal-anna', listeFaellt: true)), 'nicht bestätigen'),
    true);
pruefe('Auch dann keine neue Sitzung', $sitzungen($anna), 1);

pruefe('Der Besitzer kommt ohne Freigabe herein', $rueckkehr(new FakePlexHttp(freigegeben: false)), '');
pruefe('Mit Sitzung', $sitzungen($besitzer), 1);

pruefe('Ein Fremder ohne Freigabe nicht',
    $rueckkehr(new FakePlexHttp(pinMerkmal: 'merkmal-fremder')),
    'Dieses Plex-Konto hat keinen Zugang zu diesem Server.');
pruefe('Und bekommt kein Konto',
    (int) $database->scalar('SELECT COUNT(*) FROM app_user WHERE plex_id = 8803'), 0);

// Ein neues Konto mit Freigabe wird wie bisher angelegt.
$database->execute('DELETE FROM app_user WHERE id = ?', [$anna]);
pruefe('Ein neues Konto mit Freigabe kommt herein', $rueckkehr(new FakePlexHttp(pinMerkmal: 'merkmal-anna')), '');
pruefe('Und wird als Antragsteller angelegt',
    (string) $database->scalar('SELECT role FROM app_user WHERE plex_id = 8801'), 'requester');

$database->execute('DELETE FROM app_user WHERE plex_id IN (4711, 8801, 8803)');


printf("\n%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);
exit($gescheitert > 0 ? 1 : 0);
