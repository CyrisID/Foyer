<?php

declare(strict_types=1);

use App\Core\Config;
use App\Core\Database;
use App\Core\Router;
use App\Core\Version;
use App\Task\CommandQueue;
use App\Web\AccessDenied;
use App\Web\Auth;
use App\Web\Controller\AuthController;
use App\Web\Controller\DashboardController;
use App\Web\Controller\FernseherController;
use App\Web\Controller\LibraryController;
use App\Web\Controller\PlexController;
use App\Web\Controller\QueueController;
use App\Web\Controller\SettingsController;
use App\Web\Controller\SystemController;
use App\Web\Controller\WizardController;
use App\Web\Csrf;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

$root = dirname(__DIR__);

// Ohne abgeschlossene Einrichtung zum Installer schicken, sonst bekaeme ein
// frisch entpacktes System eine unverstaendliche Fehlerseite. Dasselbe, wenn
// die Abhaengigkeiten fehlen: er sagt, woher sie kommen. Der Pfad ist absolut,
// ein blosses «install.php» fuehrte von «/einstellungen/plex» aus im Kreis.
if (!is_file($root . '/vendor/autoload.php') || !is_file($root . '/var/installed.lock')) {
    $ordner = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
    header('Location: ' . rtrim($ordner, '/') . '/install.php');
    exit;
}

require $root . '/vendor/autoload.php';

$settings = require $root . '/config/config.php';
$urlBase  = rtrim((string) ($settings['app']['url_base'] ?? ''), '/');

/*
 * HSTS: nur ueber HTTPS, und nur dort.
 *
 * Die Kopfzeile sagt dem Browser, kuenftig gar nicht erst HTTP zu versuchen.
 * Sie steht bewusst hier und nicht in der web.config:
 * ueber HTTP ist sie wirkungslos, und wer Foyer nur im Heimnetz auf Port 80
 * betreibt, soll sich nicht aus Versehen aussperren.
 *
 * Ein halbes Jahr, ohne includeSubDomains und ohne preload: beides waere eine
 * Aussage ueber die ganze Domaene, und die trifft Foyer nicht.
 */
if (\App\Web\Anfrage::istGesichert()) {
    header('Strict-Transport-Security: max-age=15552000');
}
date_default_timezone_set($settings['app']['timezone'] ?? 'Europe/Berlin');

// Die Oberflaeche schickt Aktionen als JSON. Damit die Controller nicht
// zwischen Formular und JSON unterscheiden muessen, wird ein JSON-Rumpf hier
// einmal nach $_POST uebernommen.
if (str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    $decoded = json_decode((string) file_get_contents('php://input'), true);

    if (is_array($decoded)) {
        $_POST = [...$_POST, ...$decoded];
    }
}

/*
 * Bilder nehmen die kurze Bahn.
 *
 * Eine Seite mit Postern erzeugt eine Anfrage je Bild — bei der Posteransicht
 * der Bibliothek sechzig Stueck. Jede startete bisher das ganze Programm:
 * Autoloader, Datenbank, Einstellungen und die Twig-Umgebung. Gemessen sind
 * das 7,6 Millisekunden, davon 4,3 fuer Twig allein — fuer ein Bild, das gar
 * keine Vorlage braucht. Sechzig Bilder sind so eine halbe Sekunde Leerlauf,
 * auf IIS mit FastCGI ein Mehrfaches davon.
 *
 * Liegt das Bild im Zwischenspeicher, geht es hier hinaus: Datenbank und
 * Anmeldung werden geprueft, mehr nicht. Fehlt es, laeuft die Anfrage weiter
 * wie bisher und wird unterwegs abgelegt.
 */
$database = new Database($settings['db']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) === $urlBase . '/plex-bild') {

    $bildpfad = (string) ($_GET['pfad'] ?? '');

    // Dieselbe Pruefung wie im Controller (App\Plex\PlexBild): nur Bildpfade
    // von Plex. Ohne sie liesse sich Foyer als Umweg in die Plex-Schnittstelle
    // missbrauchen, mit dem Merkmal des Besitzers.
    $treffer = \App\Plex\PlexBild::pruefe($bildpfad);

    if ($treffer !== null) {
        // Derselbe Schluessel wie im Controller, Breite eingeschlossen —
        // sonst liefe die kurze Bahn an der abgelegten Fassung vorbei.
        $breite = \App\Plex\PlexBild::breite((int) ($_GET['breite'] ?? 0));
        $datei  = \App\Plex\PlexBild::ablage($root, $bildpfad, $breite);

        // Angemeldet sein muss man trotzdem. Die kurze Bahn spart Vorlagen,
        // nicht den Zugangsschutz.
        if (is_file($datei) && (new Auth($database))->isLoggedIn()) {
            $inhalt = (string) file_get_contents($datei);
            $typ    = \App\Plex\PlexBild::bildtyp($inhalt);

            // Was kein Bild ist, geht hier nicht hinaus; der Controller holt
            // es dann neu und prueft selbst.
            if ($typ !== null) {
                \App\Plex\PlexBild::kopf($inhalt, $treffer[1], basename($datei), $typ);

                echo $inhalt;
                exit;
            }
        }
    }
}

// Seiten komprimiert ausliefern. Die groessten schrumpfen auf ein Zehntel
// (In Bearbeitung 183 KB -> 12 KB), und ueber das Internet am Telefon ist
// das der groesste Hebel. IIS komprimiert PHP-Ausgaben nur mit einem eigenen
// Rollendienst, deshalb hier. Nicht fuer die Bildweitergabe von Plex: die
// setzt Content-Length selbst, und Bilder sind schon komprimiert.
if (extension_loaded('zlib')
    && !(bool) ini_get('zlib.output_compression')
    && !in_array('ob_gzhandler', ob_list_handlers(), true)
    && str_contains((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip')
    && !str_contains((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/plex-bild')) {
    ob_start('ob_gzhandler');
}

$config   = new Config($database, $root . '/config/config.php');

// Wie im Worker: die Protokollstufe steht am Anfang fest, nicht erst, wenn
// zufaellig jemand eine Einstellung liest.
\App\Core\Logger::setzeSchwelle($config->setting('log_level'));
$auth     = new Auth($database);
$csrf     = new Csrf();
$queue    = new CommandQueue($database);

/*
 * Die Twig-Umgebung entsteht erst, wenn eine Seite gerendert wird.
 *
 * Ihr Aufbau ist der teuerste Teil einer Anfrage — gemessen 4,3 von 7,6
 * Millisekunden (siehe «Bilder nehmen die kurze Bahn»). Antworten als JSON,
 * Umleitungen und Aktionen brauchen sie nicht, darunter /api/activity, das
 * die Oberflaeche alle paar Sekunden abfragt.
 */
$twig = static function () use ($root, $settings, $config, $urlBase): Environment {
    static $umgebung = null;

    if ($umgebung !== null) {
        return $umgebung;
    }

    $umgebung = new Environment(new FilesystemLoader($root . '/templates'), [
        'cache'       => $settings['app']['debug'] ? false : $root . '/var/cache/twig',
        'debug'       => (bool) $settings['app']['debug'],
        'auto_reload' => true,
    ]);

    $umgebung->addGlobal('app_name', $config->setting('instance_name', Version::DEFAULT_NAME));
    $umgebung->addGlobal('app_version', Version::APP);

    $umgebung->addFunction(new TwigFunction('url', static fn (string $path): string => $urlBase . $path));

    $umgebung->addFilter(new TwigFilter('filesize', static function (mixed $bytes): string {
        $bytes = (int) $bytes;

        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index = min((int) floor(log($bytes, 1024)), count($units) - 1);

        return number_format($bytes / (1024 ** $index), $index > 2 ? 1 : 0, ',', '.') . ' ' . $units[$index];
    }));

    // Die Adresse eines Bildes (siehe App\Web\Bildadresse). Die Groesse gilt
    // auch fuer Plex: sechzig Poster in Originalgroesse waren ueber die
    // heimische Upload-Leitung fuenfzehn Megabyte fuer eine Seite.
    $umgebung->addFilter(new TwigFilter('poster', static function (mixed $images, string $size = 'w342', string $art = 'poster') use ($urlBase): ?string {
        $data = is_string($images) ? json_decode($images, true) : $images;

        return \App\Web\Bildadresse::fuer(is_array($data) ? ($data[$art] ?? null) : null, $size, $urlBase);
    }));

    $umgebung->addFilter(new TwigFilter('datum', static function (mixed $value, string $format = 'd.m.Y'): string {
        if ($value === null || $value === '') {
            return '';
        }

        $time = strtotime((string) $value);

        return $time === false ? (string) $value : date($format, $time);
    }));

    // Aus «de» wird «Deutsch». An einer Stelle, damit die Oberflaeche nirgends
    // Kuerzel zeigt, die nur der Parser kennt.
    $umgebung->addFilter(new TwigFilter('sprache', static fn (mixed $kuerzel): string
        => \App\Parser\Sprache::name((string) $kuerzel)));

    // Der Stand eines Titels in Worten. An einer Stelle, seit die Handyansicht
    // «ended» zeigte, wo am Schreibtisch «beendet» stand: die Uebersetzung
    // gab es nur in der einen Vorlage.
    $umgebung->addFilter(new TwigFilter('zustand', static fn (mixed $stand): string => [
        'continuing'    => 'läuft',
        'ended'         => 'beendet',
        'cancelled'     => 'abgesetzt',
        'canceled'      => 'abgesetzt',
        'released'      => 'erschienen',
        'in_production' => 'in Produktion',
        'announced'     => 'angekündigt',
        'in_cinemas'    => 'im Kino',
        'unknown'       => 'ohne Angabe',
    ][(string) $stand] ?? (string) $stand));

    return $umgebung;
};

// Controller entstehen erst beim Aufruf (App\Web\BeiBedarf): je Anfrage
// antwortet einer, angelegt wurden bisher alle acht.
$make = static fn (string $class): \App\Web\BeiBedarf => new \App\Web\BeiBedarf(
    static fn (): object => new $class($database, $config, $twig, $auth, $csrf, $queue, $urlBase)
);

$dashboard = $make(DashboardController::class);
$library   = $make(LibraryController::class);
$flow      = $make(QueueController::class);
$account   = $make(AuthController::class);
$einstellungen = $make(SettingsController::class);
$system        = $make(SystemController::class);
$plex          = $make(PlexController::class);
$assistent     = $make(WizardController::class);
$fernseher     = $make(FernseherController::class);

$router = new Router($urlBase);

// Ohne Anmeldung erreichbar
$router->get('/login',  [$account, 'form']);
$router->post('/login', [$account, 'login']);
$router->post('/logout', [$account, 'logout']);
$router->get('/logout', [$account, 'logoutVerweis']);

// Ansichten
$router->get('/',           [$dashboard, 'index']);
$router->get('/ueber',      [$dashboard, 'ueber']);
$router->get('/mehr',       [$dashboard, 'mehr']);
$router->get('/bestand',    [$library, 'index']);
$router->get('/eintrag/{id}', [$library, 'detail']);
$router->get('/eintrag/{id}/zuordnen', [$library, 'zuordnen']);
$router->get('/eintrag/{id}/releases', [$library, 'releases']);
$router->get('/folge/{unit}/releases', [$library, 'releasesFolge']);
$router->get('/fehlt',      [$library, 'wanted']);
$router->get('/unter-wunsch', [$library, 'unterWunsch']);
$router->get('/vorschau/{id}',  [$library, 'vorschau']);
$router->get('/darsteller',      [$library, 'darstellerFinden']);
$router->get('/darsteller/{id}', [$library, 'darsteller']);
$router->post('/folge/{id}/nicht-aufwerten',   [$library, 'nichtAufwerten']);
$router->post('/eintrag/{id}/nicht-aufwerten', [$library, 'eintragNichtAufwerten']);
$router->post('/eintrag/{id}/wieder-aufwerten', [$library, 'eintragWiederAufwerten']);
$router->get('/kalender',   [$library, 'calendar']);
$router->get('/warteschlange', [$flow, 'queue']);
$router->get('/verlauf',    [$flow, 'history']);
$router->get('/antraege',   [$flow, 'requests']);
$router->get('/entdecken',  [$flow, 'discover']);
// Einstellungen
$router->get('/einstellungen/darstellung',  [$einstellungen, 'appearance']);
$router->post('/einstellungen/darstellung', [$einstellungen, 'saveAppearance']);
$router->post('/einstellungen/leiste',      [$einstellungen, 'saveLeiste']);
$router->get('/einstellungen/allgemein',    [$einstellungen, 'general']);
$router->post('/einstellungen/allgemein',   [$einstellungen, 'saveGeneral']);
$router->get('/einstellungen/metadaten',    [$einstellungen, 'metadata']);
$router->post('/einstellungen/metadaten',   [$einstellungen, 'saveMetadata']);
$router->get('/einstellungen/kalender',     [$einstellungen, 'calendar']);
$router->post('/einstellungen/kalender',    [$einstellungen, 'saveCalendar']);
$router->get('/einstellungen/umwandlung',   [$einstellungen, 'conversion']);
$router->post('/einstellungen/umwandlung',  [$einstellungen, 'saveConversion']);
$router->get('/einstellungen/medien',       [$einstellungen, 'media']);
$router->post('/einstellungen/wurzelordner',      [$einstellungen, 'addRootFolder']);
$router->post('/einstellungen/wurzelordner/{id}', [$einstellungen, 'deleteRootFolder']);
$router->post('/einstellungen/benennung',   [$einstellungen, 'saveNaming']);
$router->get('/einstellungen/indexer',      [$einstellungen, 'indexers']);
$router->post('/einstellungen/indexer',     [$einstellungen, 'saveIndexer']);
$router->post('/einstellungen/indexer/{id}', [$einstellungen, 'deleteIndexer']);
$router->post('/einstellungen/indexer-test', [$einstellungen, 'testIndexer']);
$router->get('/einstellungen/clients',      [$einstellungen, 'clients']);
$router->post('/einstellungen/clients',     [$einstellungen, 'saveClient']);
$router->post('/einstellungen/clients/{id}', [$einstellungen, 'deleteClient']);
$router->post('/einstellungen/client-test', [$einstellungen, 'testClient']);
$router->post('/einstellungen/quelle-test', [$einstellungen, 'testMetadata']);
$router->post('/einstellungen/ffprobe-test', [$einstellungen, 'testFfprobe']);
$router->get('/einstellungen/profile',      [$einstellungen, 'profiles']);
$router->post('/einstellungen/profile',     [$einstellungen, 'saveProfile']);
$router->post('/einstellungen/profile/rueckfall', [$einstellungen, 'profilMitRueckfall']);
$router->post('/einstellungen/verzoegerung',   [$einstellungen, 'saveVerzoegerung']);
$router->post('/einstellungen/kennwoerter',    [$einstellungen, 'saveKennwoerter']);
$router->post('/einstellungen/indexer/{id}/zaehler', [$einstellungen, 'zaehlerZuruecksetzen']);
$router->post('/einstellungen/profile/{id}', [$einstellungen, 'deleteProfile']);
$router->get('/einstellungen/benutzer',     [$einstellungen, 'users']);
$router->post('/einstellungen/benutzer',    [$einstellungen, 'saveUser']);
$router->post('/einstellungen/benutzer/{id}', [$einstellungen, 'deleteUser']);
$router->get('/system',                     [$system, 'index']);
$router->post('/system/sperrliste',          [$system, 'sperrlisteLeeren']);
$router->post('/system/paket',              [$system, 'paketEinspielen']);
$router->post('/system/schema',             [$system, 'schemaNachziehen']);
$router->post('/system/protokoll/leeren',   [$system, 'protokollLeeren']);
$router->get('/system/umwandlung',          [$system, 'umwandlungStand']);
$router->post('/system/umwandlung/pruefen',  [$system, 'umwandlungPruefen']);
$router->post('/system/umwandlung/{id}/abbrechen',   [$system, 'umwandlungAbbrechen']);
$router->post('/system/umwandlung/{id}/wiederholen', [$system, 'umwandlungWiederholen']);

// Assistent
$router->get('/assistent',                    [$assistent, 'start']);
$router->get('/assistent/indexer',            [$assistent, 'indexer']);
$router->post('/assistent/indexer/pruefen',   [$assistent, 'pruefeIndexer']);
$router->post('/assistent/indexer/speichern', [$assistent, 'speichereIndexer']);
$router->get('/assistent/client',             [$assistent, 'client']);
$router->post('/assistent/client/pruefen',    [$assistent, 'pruefeClient']);
$router->post('/assistent/client/speichern',  [$assistent, 'speichereClient']);
$router->get('/assistent/fertig',             [$assistent, 'fertig']);
$router->post('/assistent/suchen',            [$assistent, 'ersteSuche']);

// Sicherheit
$router->get('/einstellungen/formate',         [$einstellungen, 'formate']);
$router->post('/einstellungen/formate',        [$einstellungen, 'saveFormat']);
$router->post('/einstellungen/formate/{id}',   [$einstellungen, 'deleteFormat']);
$router->get('/einstellungen/sicherheit',      [$einstellungen, 'sicherheit']);

// Plex
$router->get('/einstellungen/plex',            [$plex, 'settings']);
$router->post('/einstellungen/plex',           [$plex, 'saveSettings']);
$router->post('/einstellungen/plex/test',      [$plex, 'test']);
$router->get('/einstellungen/plex/verbinden',  [$plex, 'connect']);
$router->get('/einstellungen/plex/verbunden',  [$plex, 'connected']);
$router->post('/einstellungen/plex/nutzer',    [$plex, 'importUsers']);
$router->get('/plex-bild',                     [$plex, 'bild']);
$router->get('/login/plex',                    [$plex, 'login']);
$router->get('/login/plex/rueckkehr',          [$plex, 'loginReturn']);

// Der Fernseher: Einstieg der App, Kopplung per Code, Verwaltung.
$router->get('/login/tv',                      [$fernseher, 'start']);
$router->get('/login/tv/stand',                [$fernseher, 'stand']);
$router->get('/koppeln',                       [$fernseher, 'koppeln']);
$router->get('/einstellungen/fernseher',       [$fernseher, 'seite']);
$router->post('/einstellungen/fernseher',      [$fernseher, 'bestaetigen']);
$router->post('/einstellungen/fernseher/trennen', [$fernseher, 'trennen']);

// Aktionen
$router->post('/eintrag/{id}/suchen',     [$library, 'search']);
$router->post('/folge/{unit}/suchen',     [$library, 'search']);
$router->post('/eintrag/{id}/ueberwachen', [$library, 'toggleMonitored']);
$router->post('/eintrag/{id}/loeschen',    [$library, 'eintragLoeschen']);
$router->post('/eintrag/{id}/medienangaben', [$library, 'medienangaben']);
$router->post('/folge/{unit}/nicht-suchen', [$library, 'folgeNichtSuchen']);
$router->post('/folge/{unit}/fortsetzen',  [$library, 'folgeFortsetzen']);
$router->post('/folge/{unit}/verwerfen',   [$library, 'folgeVerwerfen']);
$router->post('/staffel/{group}/verwerfen', [$library, 'staffelVerwerfen']);
$router->post('/eintrag/{id}/zuordnen',    [$library, 'zuordnenSpeichern']);
$router->post('/eintrag/{id}/zuordnung-loesen', [$library, 'zuordnungLoesen']);
$router->post('/eintrag/{id}/release-holen', [$library, 'releaseHolen']);
$router->post('/folge/{unit}/release-holen', [$library, 'releaseHolenFolge']);
$router->post('/warteschlange/{id}/entfernen', [$flow, 'removeFromQueue']);
$router->post('/warteschlange-fortsetzen', [$flow, 'clientFortsetzen']);
$router->post('/warteschlange-aufraeumen', [$flow, 'gescheiterteEntfernen']);
$router->post('/eintrag/{id}/profil',        [$library, 'profilAendern']);
$router->post('/bestand/hinzufuegen', [$flow, 'hinzufuegen']);
$router->post('/entdecken/staffeln',  [$flow, 'staffeln']);
$router->post('/entdecken/serie',     [$flow, 'serieAufnehmen']);
$router->post('/entdecken/poster',    [$library, 'entdeckenPoster']);
$router->post('/kalender/vormerken',  [$flow, 'vormerken']);
$router->post('/reihe/aufnehmen',     [$flow, 'reiheAufnehmen']);
$router->post('/darsteller/aufnehmen', [$flow, 'darstellerAufnehmen']);
$router->post('/darsteller/{id}/auffrischen', [$library, 'darstellerAuffrischen']);
$router->post('/antraege',                [$flow, 'createRequest']);
$router->post('/antrag/{id}/{decision}',  [$flow, 'decideRequest']);
$router->post('/aufgabe/{name}',          [$flow, 'runCommand']);

// Schnittstelle
$router->get('/api/activity', [$flow, 'activity']);
$router->get('/api/auftrag/{id}', [$flow, 'auftrag']);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri    = $_SERVER['REQUEST_URI'] ?? '/';
$route  = $router->match($method, $uri);

$isPublic = static function (string $uri) use ($urlBase): bool {
    $path = parse_url($uri, PHP_URL_PATH) ?: '/';

    if ($urlBase !== '' && str_starts_with($path, $urlBase)) {
        $path = substr($path, strlen($urlBase));
    }

    return str_starts_with('/' . trim($path, '/'), '/login');
};

/*
 * Die Fehlerseite, mit allem, was eine gewoehnliche Seite auch bekommt.
 *
 * Bis 0.8.18 gingen hier nur Meldung und Benutzer an die Vorlage. Es fehlten
 * die Darstellungseinstellungen (wer «hell» oder «dunkel» fest gewaehlt hatte,
 * sah die Fehlerseite im jeweils anderen Schema), die Rolle (die Navigation
 * zeigte einem Administrator nur die Punkte eines Antragstellers) und der
 * Hinweis auf die Handyansicht: am Telefon stand die Seitenleiste des
 * Schreibtischs quer ueber dem Inhalt, und die Seite liess sich seitlich
 * verschieben.
 *
 * Geht dabei selbst etwas schief, etwa weil die Datenbank fehlt, bleibt die
 * schlichte Fassung ohne Anmeldung.
 */
$fehlerseite = static function (int $code, string $meldung) use ($twig, $auth, $csrf, $database): string {
    try {
        $benutzer = $auth->user();
        $handy    = \App\Web\Anfrage::istHandy();
        $tv       = $benutzer !== null && \App\Web\Anfrage::istTv();
        $eigene   = $benutzer !== null && $handy && $twig()->getLoader()->exists('handy/error.twig');

        return $twig()->render($tv ? 'tv/error.twig' : ($eigene ? 'handy/error.twig' : 'error.twig'), [
            'prefs'            => (new \App\Web\Preferences($database))->forUser($benutzer),
            'pending_requests' => 0,
            'nav'              => '',
            'code'             => $code,
            'message'          => $meldung,
            'user'             => $benutzer,
            'csrf_token'       => $csrf->token(),
            'is_manager'       => $auth->hasRole('manager'),
            'is_admin'         => $auth->hasRole('admin'),
            'handy'            => $handy,
            'handy_rueckfall'  => $handy && !$eigene && $benutzer !== null,
            'tv'               => $tv,
        ]);
    } catch (\Throwable) {
        return $twig()->render('error.twig', ['nav' => '', 'code' => $code, 'message' => $meldung, 'user' => null]);
    }
};

// Erwartet der Absender JSON? Die Oberflaeche schickt ihre Aktionen so und
// liest die Antwort als JSON; eine HTML-Fehlerseite kaeme dort nur als «Das
// hat nicht geklappt» an, ohne den Grund.
$willJson = str_contains($uri, '/api/')
    || str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')
    || isset($_SERVER['HTTP_X_CSRF_TOKEN']);

try {
    if ($route === null) {
        http_response_code(404);

        echo $fehlerseite(404, 'Diese Seite gibt es nicht.');
        exit;
    }

    if (!$isPublic($uri) && !$auth->isLoggedIn()) {
        if (str_contains($uri, '/api/')) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo '{"error":"nicht angemeldet"}';
            exit;
        }

        header('Location: ' . $urlBase . '/login');
        exit;
    }

    echo ($route['handler'])($route['params']);
} catch (AccessDenied $denied) {
    http_response_code(403);

    if (str_contains($uri, '/api/') || $method !== 'GET') {
        header('Content-Type: application/json');
        echo json_encode(['error' => $denied->getMessage()], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo $fehlerseite(403, $denied->getMessage());
} catch (\Throwable $error) {
    http_response_code(500);

    try {
        $database->insert('app_log', [
            'level'   => 'error',
            'channel' => 'web',
            'message' => $error->getMessage(),
            'context' => json_encode(['uri' => $uri, 'file' => $error->getFile(), 'line' => $error->getLine()]),
        ]);
    } catch (\Throwable) {
        // Protokollierung darf die Fehlerseite nicht verhindern.
    }

    $meldung = $settings['app']['debug']
        ? $error->getMessage() . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ')'
        : 'Da ist etwas schiefgelaufen. Einzelheiten stehen im Protokoll.';

    if ($willJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $meldung], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo $fehlerseite(500, $meldung);
}
