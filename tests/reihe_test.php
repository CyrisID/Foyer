<?php

declare(strict_types=1);

/**
 * Eine ganze Reihe aufnehmen — und alle Teile bekommen.
 *
 * Der Anlass: im Reihenband «Alle 4 fehlenden aufnehmen» gedrueckt, und nur
 * ein Film kam. Angelegt wurden alle vier, gesucht aber nicht: jeder Teil
 * hatte seinen eigenen Suchauftrag, der Indexer lehnte nach dem ersten
 * Zugriff den zweiten ab (Tageskontingent) und war darauf fuenf Minuten
 * ausgesetzt. Die Auftraege fuer Teil drei und vier meldeten «Kein Indexer
 * für die Suche eingerichtet» und taten nichts. Bis zum naechsten
 * planmaessigen Suchlauf vergingen bis zu zwoelf Stunden, und an den
 * Eintraegen stand kein Wort davon.
 *
 * Aufruf: php tests/reihe_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/doubles/NewznabRss.php';
require __DIR__ . '/doubles/Vorlage.php';
require __DIR__ . '/doubles/FakeNewznabHttp.php';
require __DIR__ . '/doubles/FakeUsenetHttp.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpClientInterface;
use App\Core\HttpResponse;
use App\Core\Logger;
use App\Task\CommandQueue;
use App\Task\TaskProgress;

$bestanden = 0;
$gescheitert = 0;

function pruefe(string $was, mixed $ist, mixed $soll, string $hinweis = ''): void
{
    global $bestanden, $gescheitert;

    if ($ist === $soll) {
        printf("  %-56s ok%s\n", $was, $hinweis === '' ? '' : "  ($hinweis)");
        $bestanden++;

        return;
    }

    printf("  %-56s FEHLGESCHLAGEN (erwartet %s, war %s)\n", $was,
        var_export($soll, true), var_export($ist, true));
    $gescheitert++;
}

$root     = dirname(__DIR__);
$settings = require $root . '/config/config.php';
date_default_timezone_set($settings['app']['timezone'] ?? 'Europe/Berlin');

$database = new Database($settings['db']);
$config   = new Config($database, $root . '/config/config.php');

/**
 * Ein Indexer, der jeden Teil der Reihe fuehrt, und ein SABnzbd dahinter.
 *
 * Der Indexer laesst sich zwei Dinge vorschreiben: wie viele NZB-Abrufe er
 * noch zulaesst, bevor er mit 429 abwinkt (das Zugriffskontingent), und ob er
 * schon die Suche abweist.
 */
final class ReihenHttp implements HttpClientInterface
{
    public int $zugriffeErlaubt = 99;
    public int $zugriffe = 0;

    /** @var array<string, true> Hosts, die schon bei der Suche abwinken */
    public array $sucheAbgewiesen = [];

    /** @var array<string, true> Hosts, die beim Abholen der NZB abwinken */
    public array $abholungAbgewiesen = [];

    /** @var array<string, true> Hosts, die suchen, aber nichts haben */
    public array $ohneTreffer = [];

    /** @var list<string> */
    public array $gesucht = [];

    /** @var array<int, string> Kennung → Releasename ohne Qualitaet */
    public array $katalog = [];

    private \App\Testing\FakeUsenetHttp $sab;

    public function __construct()
    {
        $this->sab = new \App\Testing\FakeUsenetHttp();
    }

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $pfad = (string) parse_url($url, PHP_URL_PATH);

        if ($host === 'sab.test') {
            return $this->sab->get($url, $query, $headers);
        }

        if (str_ends_with($pfad, '.nzb')) {
            if (isset($this->abholungAbgewiesen[$host]) || ++$this->zugriffe > $this->zugriffeErlaubt) {
                return new HttpResponse(429, 'Too Many Requests', 'text/plain');
            }

            return new HttpResponse(200,
                '<?xml version="1.0"?><nzb xmlns="http://www.newzbin.com/DTD/2003/nzb"><file/></nzb>',
                'application/x-nzb');
        }

        if (($query['t'] ?? '') === 'caps') {
            return new HttpResponse(200, '<?xml version="1.0"?><caps><server title="Reihe"/></caps>', 'application/xml');
        }

        if (isset($this->sucheAbgewiesen[$host])) {
            return new HttpResponse(429, 'Too Many Requests', 'text/plain');
        }

        $kennung = (int) ($query['tmdbid'] ?? 0);
        $this->gesucht[] = $host . ':' . $kennung;
        $beitraege = '';

        if (isset($this->katalog[$kennung]) && !isset($this->ohneTreffer[$host])) {
            $titel     = $this->katalog[$kennung] . '.German.DL.1080p.BluRay.x264-GRP';
            $slug      = $host . '-' . strtolower(str_replace('.', '-', $titel));
            $beitraege = \App\Testing\NewznabRss::eintrag($titel, "https://$host/details/$slug", "https://$host/getnzb/$slug.nzb",
                8_589_934_592, ['category' => 2040, 'tmdbid' => $kennung], '-5 days');
        }

        return \App\Testing\NewznabRss::feed($beitraege);
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        return $this->sab->postForm($url, $query, $fields, $headers);
    }

    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        return new HttpResponse(405, '{}', 'application/json');
    }
}

final class ReihenSuche extends \App\Task\Handler\SearchWantedTask
{
    public static ReihenHttp $http;

    protected function httpClient(): HttpClientInterface
    {
        return self::$http;
    }
}

$logger   = new Logger($database, 'test', false);
$queue    = new CommandQueue($database);
$teile    = [990012 => ['Testreihe Zwei', 2003], 990013 => ['Testreihe Drei', 2006],
             990014 => ['Testreihe Vier', 2009], 990015 => ['Testreihe Fünf', 2012]];
$katalog  = [990012 => 'Testreihe.Zwei.2003', 990013 => 'Testreihe.Drei.2006',
             990014 => 'Testreihe.Vier.2009', 990015 => 'Testreihe.Fuenf.2012'];

$aufraeumen = static function () use ($database, $root): void {
    $database->execute('DELETE h FROM history h JOIN media_item i ON i.id = h.item_id WHERE i.tmdb_id BETWEEN 990010 AND 990019');
    $database->execute('DELETE q FROM queue_item q JOIN media_item i ON i.id = q.item_id WHERE i.tmdb_id BETWEEN 990010 AND 990019');
    $database->execute('DELETE a FROM media_alias a JOIN media_item i ON i.id = a.item_id WHERE i.tmdb_id BETWEEN 990010 AND 990019');
    $database->execute('DELETE u FROM media_unit u JOIN media_item i ON i.id = u.item_id WHERE i.tmdb_id BETWEEN 990010 AND 990019');
    $database->execute('DELETE FROM media_item WHERE tmdb_id BETWEEN 990010 AND 990019');
    $database->execute("DELETE FROM request WHERE title LIKE 'Reihentest-Antrag%'");

    foreach ($database->all("SELECT id FROM indexer WHERE name LIKE 'Reihentest%'") as $indexer) {
        $database->execute('DELETE FROM indexer_usage WHERE indexer_id = ?', [(int) $indexer['id']]);
        @unlink($root . '/var/cache/caps-' . (int) $indexer['id'] . '.json');
    }

    $database->execute("DELETE FROM indexer WHERE name LIKE 'Reihentest%'");
    $database->execute("DELETE FROM download_client WHERE name = 'Reihentest-SAB'");
    $database->execute("DELETE s FROM app_session s JOIN app_user u ON u.id = s.user_id WHERE u.username = 'reihentest'");
    $database->execute("DELETE FROM app_user WHERE username = 'reihentest'");
    $database->execute('DELETE FROM command');
};

$aufraeumen();

$indexerId = $database->insert('indexer', [
    'name' => 'Reihentest', 'implementation' => 'newznab', 'priority' => 10,
    'settings' => json_encode(['url' => 'https://reihe.test', 'api_key' => 'k',
                               'categories' => ['movie' => [2000], 'series' => [5000]]]),
]);
$database->insert('download_client', [
    'name' => 'Reihentest-SAB', 'implementation' => 'sabnzbd', 'priority' => 1,
    'settings' => json_encode(['host' => 'sab.test', 'port' => 8080, 'api_key' => 'k',
                               'movie_category' => 'filme', 'series_category' => 'serien']),
]);

$protokollAb = (int) $database->scalar('SELECT COALESCE(MAX(id), 0) FROM app_log');
$protokoll   = static fn (): array => array_column($database->all(
    'SELECT message FROM app_log WHERE id > ? ORDER BY id', [$protokollAb]
), 'message');

/** Den Suchlauf so starten, wie ihn der Worker startet. */
$suchen = static function (array $rumpf) use ($database, $config, $logger): array {
    $auftrag = $database->insert('command', [
        'name' => 'SearchWanted', 'body' => $rumpf === [] ? null : json_encode($rumpf),
        'status' => 'started', 'trigger_source' => $rumpf === [] ? 'scheduled' : 'manual',
    ]);

    (new ReihenSuche($database, $config, $logger->forChannel('SearchWanted')))
        ->run($rumpf, new TaskProgress($database, $auftrag));

    $database->update('command', ['status' => 'completed'], 'id = ?', [$auftrag]);

    return $database->one('SELECT * FROM command WHERE id = ?', [$auftrag]) ?? [];
};

$nachholungen = static fn (): array => $database->all(
    "SELECT id, name, body, trigger_source, queued_at > NOW() AS spaeter, queued_at
       FROM command WHERE status = 'queued' AND body LIKE '%nachgeholt%' ORDER BY id"
);

$imDownload = static fn (): int => (int) $database->scalar(
    'SELECT COUNT(*) FROM queue_item q JOIN media_item i ON i.id = q.item_id WHERE i.tmdb_id BETWEEN 990010 AND 990019'
);

$grundVon = static fn (int $tmdbId): ?string => $database->scalar(
    'SELECT u.last_search_reason FROM media_unit u JOIN media_item i ON i.id = u.item_id WHERE i.tmdb_id = ?',
    [$tmdbId]
);

// --- 1 Aufnehmen: alle Teile, eine Suche -------------------------------------

echo "\n== 1 «Alle fehlenden aufnehmen» legt jeden Teil an\n";

$benutzer = $database->insert('app_user', [
    'username' => 'reihentest', 'display_name' => 'Reihentest', 'password_hash' => '-', 'role' => 'manager',
]);
$sitzung = bin2hex(random_bytes(32));
$merkmal = bin2hex(random_bytes(32));
$database->insert('app_session', [
    'token'      => \App\Web\Auth::pruefwert($sitzung),
    'user_id'    => $benutzer,
    'expires_at' => date('Y-m-d H:i:s', time() + 3600),
]);

$_COOKIE['foyer_session']     = $sitzung;
$_COOKIE['foyer_csrf']        = $merkmal;
$_SERVER['HTTP_X_CSRF_TOKEN'] = $merkmal;

/*
 * Die Controller antworten mit Kopfzeilen und Statuscode. Im Testlauf ist die
 * Ausgabe da laengst gestartet; die Warnung darueber gehoert nicht zur
 * Pruefung.
 */
$antwort = static function (callable $aufruf): array {
    set_error_handler(static fn (int $nr, string $text): bool => str_contains($text, 'headers already sent'));

    try {
        return json_decode((string) $aufruf(), true) ?? [];
    } finally {
        restore_error_handler();
    }
};

$fluss = new \App\Web\Controller\QueueController(
    $database,
    $config,
    new \Twig\Environment(new \Twig\Loader\ArrayLoader([])),
    new \App\Web\Auth($database),
    new \App\Web\Csrf(),
    $queue,
    '',
);

// So schickt es das Band am Schreibtisch: Kennungen und Titel.
$_POST = [
    'tmdb_ids' => array_map('strval', array_keys($teile)),
    'titel'    => array_map(static fn (array $t): string => $t[0], $teile),
];
$ergebnis = $antwort(fn () => $fluss->reiheAufnehmen());

pruefe('Alle vier sind aufgenommen', count($ergebnis['aufgenommen'] ?? []), 4);
pruefe('Mit ihrem Titel',
    array_column($database->all(
        'SELECT title FROM media_item WHERE tmdb_id BETWEEN 990012 AND 990015 ORDER BY tmdb_id'
    ), 'title'),
    array_column(array_values($teile), 0));
pruefe('Je Teil ein Metadatenabgleich',
    (int) $database->scalar("SELECT COUNT(*) FROM command WHERE name = 'RefreshMetadata'"), 4);

$suchauftraege = $database->all("SELECT body, priority FROM command WHERE name = 'SearchWanted'");
pruefe('Und EIN Suchauftrag für alle', count($suchauftraege), 1);
pruefe('Der alle vier Einträge trägt',
    count(json_decode((string) ($suchauftraege[0]['body'] ?? '{}'), true)['item_ids'] ?? []), 4);
pruefe('Hinter den Metadaten', (int) ($suchauftraege[0]['priority'] ?? 0), 2);

// Zweimal gedrueckt: nichts doppelt, und kein zweiter Suchauftrag.
$zweites = $antwort(fn () => $fluss->reiheAufnehmen());
pruefe('Zweimal gedrückt legt nichts doppelt an', count($zweites['schon_da'] ?? []), 4);
pruefe('Und reiht keine zweite Suche ein',
    (int) $database->scalar("SELECT COUNT(*) FROM command WHERE name = 'SearchWanted'"), 1);

// --- 2 Der Indexer winkt nach dem ersten Zugriff ab ---------------------------

echo "\n== 2 Der Indexer lehnt nach dem ersten Zugriff ab\n";

// Was der Metadatenabgleich eintragen wuerde: Jahr, Laufzeit, Zeitpunkt.
foreach ($teile as $kennung => [, $jahr]) {
    $database->execute(
        'UPDATE media_item SET year = ?, runtime = 100, last_info_sync = NOW(), metadata_version = 5 WHERE tmdb_id = ?',
        [$jahr, $kennung]
    );
}

$database->execute("DELETE FROM command WHERE name = 'RefreshMetadata'");
$rumpf = json_decode((string) $suchauftraege[0]['body'], true);
$database->execute('DELETE FROM command');

ReihenSuche::$http = new ReihenHttp();
ReihenSuche::$http->katalog = $katalog;
ReihenSuche::$http->zugriffeErlaubt = 1;

$lauf = $suchen($rumpf);

pruefe('Geholt wird der erste Teil', $imDownload(), 1);
pruefe('Gesucht wird nur, solange der Indexer bereitsteht', count(ReihenSuche::$http->gesucht), 2);
pruefe('Die Meldung sagt, was mit den übrigen ist',
    str_contains((string) $lauf['message'], '1 gefunden, aber nicht geholt')
    && str_contains((string) $lauf['message'], '2 zurückgestellt'), true, (string) $lauf['message']);
pruefe('Kein «Kein Indexer eingerichtet» mehr',
    array_filter($protokoll(), static fn (string $z): bool => str_contains($z, 'Kein Indexer')), []);

// Welcher Teil zuerst drankommt, legt die Datenbank fest. Gezaehlt wird
// deshalb nach Art des Grundes, nicht nach Teil.
$gruende = array_column($database->all(
    'SELECT u.last_search_reason AS grund, u.last_search FROM media_unit u
       JOIN media_item i ON i.id = u.item_id WHERE i.tmdb_id BETWEEN 990012 AND 990015'
), 'grund');
$zaehle  = static fn (string $anfang): int => count(array_filter(
    $gruende, static fn (?string $g): bool => str_starts_with((string) $g, $anfang)));

pruefe('Der abgelehnte Zugriff nennt seinen Grund',
    $zaehle('gefunden, aber nicht geholt: Der Indexer nimmt gerade keine'), 1);
pruefe('Die nicht gesuchten sagen, warum',
    $zaehle('zurückgestellt — Reihentest ausgesetzt bis '), 2, implode(' | ', array_filter($gruende)));
pruefe('Und alle drei, wann es weitergeht',
    count(array_filter($gruende, static fn (?string $g): bool => str_contains((string) $g, ' · neuer Versuch um '))), 3);
pruefe('Die zurückgestellten gelten nicht als gesucht',
    (int) $database->scalar(
        "SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id
          WHERE i.tmdb_id BETWEEN 990012 AND 990015 AND u.last_search IS NULL
            AND u.last_search_reason LIKE 'zurückgestellt%'"
    ), 2);

$nach = $nachholungen();
pruefe('Ein Nachholauftrag steht an', count($nach), 1);

$nachRumpf = json_decode((string) ($nach[0]['body'] ?? '{}'), true);
pruefe('Für genau die drei liegengebliebenen', count($nachRumpf['unit_ids'] ?? []), 3);
pruefe('Als Suche, nicht als etwas anderes', $nach[0]['name'] ?? null, 'SearchWanted');
pruefe('Für später eingereiht', (int) ($nach[0]['spaeter'] ?? 0), 1);
pruefe('Erst nach dem Aussetzen des Indexers',
    (string) ($nach[0]['queued_at'] ?? '') > (string) $database->scalar('SELECT disabled_till FROM indexer WHERE id = ?', [$indexerId]),
    true);
pruefe('Vom System, nicht vom Zeitplan', $nach[0]['trigger_source'] ?? null, 'system');
pruefe('Der Worker nimmt ihn noch nicht', $queue->claimNext(), null);
$erneut = array_values(array_filter($protokoll(),
    static fn (string $z): bool => str_starts_with($z, 'Erneut gesucht wird um ') && str_contains($z, ': «')));
pruefe('Das Protokoll nennt Uhrzeit und Titel', count($erneut), 1);
pruefe('Alle drei darin', substr_count($erneut[0] ?? '', '«Testreihe '), 3, $erneut[0] ?? '');

// --- 3 Nachholen ---------------------------------------------------------------

echo "\n== 3 Nachgeholt wird, sobald der Indexer wieder bereitsteht\n";

// Die Zeit vergeht: der Indexer ist wieder frei, der Auftrag an der Reihe.
$database->execute('UPDATE indexer SET disabled_till = NULL WHERE id = ?', [$indexerId]);
$database->execute('UPDATE command SET queued_at = NOW() - INTERVAL 1 SECOND WHERE id = ?', [(int) $nach[0]['id']]);
ReihenSuche::$http->zugriffeErlaubt = 99;

$genommen = $queue->claimNext();
pruefe('Jetzt nimmt ihn der Worker', (int) ($genommen['id'] ?? 0), (int) $nach[0]['id']);

$database->execute('DELETE FROM command WHERE id = ?', [(int) $nach[0]['id']]);
$suchen(json_decode((string) $genommen['body'], true));

pruefe('Alle vier sind im Download', $imDownload(), 4);
pruefe('Die Gründe sind fort, der Fortschritt zählt',
    $database->scalar(
        'SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id
          WHERE i.tmdb_id BETWEEN 990012 AND 990015 AND u.last_search_reason IS NOT NULL'
    ), 0);
pruefe('Und es steht keine weitere Nachholung an', count($nachholungen()), 0);

// --- 4 Nur einmal ----------------------------------------------------------------

echo "\n== 4 Eine Nachholung holt nicht wieder nach\n";

// Ist das Kontingent fuer den ganzen Tag erschoepft, zaehlt beim Anbieter jede
// Absage mit. Alle paar Minuten anzuklopfen hielte die Sperre nur am Leben.
$database->execute('DELETE q FROM queue_item q JOIN media_item i ON i.id = q.item_id WHERE i.tmdb_id BETWEEN 990014 AND 990015');
$database->execute('DELETE h FROM history h JOIN media_item i ON i.id = h.item_id WHERE i.tmdb_id BETWEEN 990010 AND 990019');
$einheiten = array_map('intval', array_column($database->all(
    'SELECT u.id FROM media_unit u JOIN media_item i ON i.id = u.item_id WHERE i.tmdb_id BETWEEN 990014 AND 990015'
), 'id'));
ReihenSuche::$http->zugriffe = 0;
ReihenSuche::$http->zugriffeErlaubt = 0;

$lauf = $suchen(['unit_ids' => $einheiten, 'nachgeholt' => true]);

pruefe('Wieder abgelehnt', $imDownload(), 2);
pruefe('Aber keine weitere Nachholung', count($nachholungen()), 0);
pruefe('Und kein «neuer Versuch» am Eintrag',
    str_contains((string) $grundVon(990014), 'neuer Versuch'), false, (string) $grundVon(990014));

// --- 4b Die eigene Zugriffsgrenze ----------------------------------------------------

echo "\n== 4b An der eigenen Zugriffsgrenze wird für die Stunde nachgeholt, in der sie frei wird\n";

// Foyer kennt die Grenze selbst und fragt den Indexer gar nicht erst. Frei
// wird sie 24 Stunden nach dem aeltesten Zugriff im Fenster — hier morgen.
$database->execute('DELETE q FROM queue_item q JOIN media_item i ON i.id = q.item_id WHERE i.tmdb_id BETWEEN 990010 AND 990019');
$database->execute('DELETE h FROM history h JOIN media_item i ON i.id = h.item_id WHERE i.tmdb_id BETWEEN 990010 AND 990019');
$database->execute('DELETE FROM indexer_usage WHERE indexer_id = ?', [$indexerId]);
$database->execute('UPDATE indexer SET grab_limit = 1, disabled_till = NULL WHERE id = ?', [$indexerId]);
$database->execute(
    "INSERT INTO indexer_usage (indexer_id, stunde, art, anfragen)
     VALUES (?, DATE_FORMAT(NOW(), '%Y-%m-%d %H:00:00'), 'grab', 1)",
    [$indexerId]
);
ReihenSuche::$http->zugriffe = 0;
ReihenSuche::$http->zugriffeErlaubt = 99;

$lauf = $suchen(['item_ids' => array_map('intval', array_column($database->all(
    'SELECT id FROM media_item WHERE tmdb_id BETWEEN 990012 AND 990015'
), 'id'))]);

pruefe('Nichts geholt, die Grenze ist erreicht', $imDownload(), 0);
pruefe('Der Indexer wurde dafür nicht bemüht', ReihenSuche::$http->zugriffe, 0);
pruefe('Alle vier gesucht, keiner zurückgestellt',
    str_starts_with((string) $lauf['message'], '4 gesucht, 0 geholt, 0 ohne brauchbaren Treffer, 4 gefunden, aber nicht geholt'),
    true, (string) $lauf['message']);

$morgen = (string) $database->scalar("SELECT DATE_FORMAT(NOW() + INTERVAL 1 DAY, '%d.%m.')");
pruefe('Am Eintrag steht der Tag, nicht nur die Uhrzeit',
    str_contains((string) $grundVon(990012), ' · neuer Versuch am ' . $morgen . ' um '), true,
    (string) $grundVon(990012));

$nach = $nachholungen();
pruefe('Eine Nachholung für alle vier', count(json_decode((string) ($nach[0]['body'] ?? '{}'), true)['unit_ids'] ?? []), 4);
pruefe('Erst wenn die Grenze frei wird',
    (int) $database->scalar(
        'SELECT queued_at > NOW() + INTERVAL 23 HOUR FROM command WHERE id = ?', [(int) ($nach[0]['id'] ?? 0)]
    ), 1);
pruefe('Die Warteschlange nennt auch den Tag',
    str_starts_with((string) $database->scalar('SELECT message FROM command WHERE id = ?', [(int) ($nach[0]['id'] ?? 0)]),
        'wartet bis ' . $morgen), true);

$database->execute('UPDATE indexer SET grab_limit = NULL WHERE id = ?', [$indexerId]);
$database->execute('DELETE FROM indexer_usage WHERE indexer_id = ?', [$indexerId]);
$database->execute('DELETE FROM command');

// --- 5 Schon beim Start ausgesetzt ---------------------------------------------------

echo "\n== 5 Ist der Indexer schon ausgesetzt, wird nicht stumm verworfen\n";

$database->execute('UPDATE indexer SET disabled_till = NOW() + INTERVAL 10 MINUTE WHERE id = ?', [$indexerId]);
ReihenSuche::$http->gesucht = [];

$lauf = $suchen(['item_ids' => [(int) $database->scalar('SELECT id FROM media_item WHERE tmdb_id = 990014')]]);

pruefe('Gefragt wird niemand', ReihenSuche::$http->gesucht, []);
pruefe('Die Meldung nennt Indexer und Uhrzeit',
    str_contains((string) $lauf['message'], 'Reihentest ausgesetzt bis')
    && str_contains((string) $lauf['message'], 'erneut um'), true, (string) $lauf['message']);
pruefe('Am Eintrag steht dasselbe',
    str_starts_with((string) $grundVon(990014), 'zurückgestellt — Reihentest ausgesetzt bis'), true);
pruefe('Und er wird nachgeholt', count($nachholungen()), 1);

$database->execute('DELETE FROM command');

// Der planmaessige Lauf faellt aus und sagt es — er kommt ohnehin wieder.
$lauf = $suchen([]);
pruefe('Der Zeitplan holt nicht nach', count($nachholungen()), 0);
pruefe('Sagt aber, warum er ausfällt',
    str_starts_with((string) $lauf['message'], 'Ausgefallen: Reihentest ausgesetzt bis'), true,
    (string) $lauf['message']);

// Gar kein Indexer ist etwas anderes als ein ausgesetzter.
$database->execute('UPDATE indexer SET enable_auto_search = 0 WHERE id = ?', [$indexerId]);
$lauf = $suchen(['item_ids' => [1]]);
pruefe('Ohne Indexer bleibt es bei der alten Meldung', $lauf['message'], 'Kein Indexer eingerichtet.');
$database->execute('UPDATE indexer SET enable_auto_search = 1, disabled_till = NULL WHERE id = ?', [$indexerId]);

// --- 6 Zwei Indexer ----------------------------------------------------------------------

echo "\n== 6 Winkt einer von zweien ab, sucht der andere weiter\n";

$zweiter = $database->insert('indexer', [
    'name' => 'Reihentest Zwei', 'implementation' => 'newznab', 'priority' => 20,
    'settings' => json_encode(['url' => 'https://zweit.test', 'api_key' => 'k',
                               'categories' => ['movie' => [2000], 'series' => [5000]]]),
]);
$database->execute('DELETE q FROM queue_item q JOIN media_item i ON i.id = q.item_id WHERE i.tmdb_id BETWEEN 990010 AND 990019');
$database->execute('DELETE h FROM history h JOIN media_item i ON i.id = h.item_id WHERE i.tmdb_id BETWEEN 990010 AND 990019');
ReihenSuche::$http->zugriffeErlaubt = 99;
ReihenSuche::$http->sucheAbgewiesen = ['reihe.test' => true];
ReihenSuche::$http->gesucht = [];

$lauf = $suchen(['item_ids' => array_map('intval', array_column($database->all(
    'SELECT id FROM media_item WHERE tmdb_id BETWEEN 990012 AND 990015'
), 'id'))]);

pruefe('Alle vier über den zweiten', $imDownload(), 4, (string) $lauf['message']);
pruefe('Der erste wurde einmal gefragt, dann geschont',
    count(array_filter(ReihenSuche::$http->gesucht, static fn (string $g): bool => str_starts_with($g, 'reihe.test'))), 0);
pruefe('Nichts muss nachgeholt werden', count($nachholungen()), 0);

$database->execute('DELETE FROM indexer_usage WHERE indexer_id = ?', [$zweiter]);
@unlink($root . '/var/cache/caps-' . $zweiter . '.json');

// --- 6b Ersatz von einem anderen Indexer -------------------------------------------------

echo "\n== 6b Scheitert der Zugriff am Indexer, kommt das Release eines anderen dran\n";

// Bis 0.8.12 wurde nur das beste Release versucht. Winkte dessen Indexer beim
// Abholen der NZB ab, blieb das gleich gute Release des zweiten ungenutzt, und
// die Einheit wartete auf den nächsten Lauf.
$neuerVersuch = static function () use ($database): void {
    $database->execute('DELETE q FROM queue_item q JOIN media_item i ON i.id = q.item_id WHERE i.tmdb_id BETWEEN 990010 AND 990019');
    $database->execute('DELETE h FROM history h JOIN media_item i ON i.id = h.item_id WHERE i.tmdb_id BETWEEN 990010 AND 990019');
    $database->execute("UPDATE indexer SET disabled_till = NULL WHERE name LIKE 'Reihentest%'");
    $database->execute("DELETE iu FROM indexer_usage iu JOIN indexer x ON x.id = iu.indexer_id WHERE x.name LIKE 'Reihentest%'");
    $database->execute('DELETE FROM command');
};
$neuerVersuch();
ReihenSuche::$http->sucheAbgewiesen    = [];
ReihenSuche::$http->abholungAbgewiesen = ['reihe.test' => true];
$zeilenVorher = count($protokoll());

$lauf = $suchen(['item_ids' => [(int) $database->scalar('SELECT id FROM media_item WHERE tmdb_id = 990012')]]);

pruefe('Geholt wird trotzdem', $imDownload(), 1, (string) $lauf['message']);
pruefe('Und zwar über den zweiten Indexer', (int) $database->scalar(
    'SELECT q.indexer_id FROM queue_item q JOIN media_item i ON i.id = q.item_id WHERE i.tmdb_id = 990012'), $zweiter);
pruefe('Das Protokoll nennt den Ersatz', count(array_filter(array_slice($protokoll(), $zeilenVorher),
    static fn (string $z): bool => str_contains($z, 'versucht wird') && str_contains($z, 'über Reihentest Zwei'))), 1);
pruefe('Die Meldung zählt ihn als geholt', str_contains((string) $lauf['message'], '1 geholt'), true,
    (string) $lauf['message']);
pruefe('Nachgeholt werden muss nichts', count($nachholungen()), 0);

// Scheitert die Übergabe am Client, hilft ein anderes Release nicht: dann
// bleibt es beim einen Versuch, statt einen zweiten Zugriff zu verbrauchen.
$grabQuelle = (string) file_get_contents($root . '/src/Download/GrabService.php');
pruefe('Ein Fehler des Clients zählt nicht als Absage des Indexers',
    preg_match('/catch \(\\\\Throwable \$error\).*?return \$this->scheitert\(/s', $grabQuelle) === 1
    && !preg_match('/catch \(\\\\Throwable \$error\)[^}]*amIndexer = true/s', $grabQuelle), true);

// --- 6c Ein Indexer ausgesetzt, der andere ohne Treffer ----------------------------------

echo "\n== 6c Ist ein Indexer ausgesetzt und hat der andere nichts, wird nachgeholt\n";

// Der Anlass aus 0.8.10: ein Indexer setzte nach einem «zu viele» fünf Minuten
// aus, die übrigen Indexer hatten den Teil nicht, und die Einheit galt als
// «nichts gefunden» — sechs Stunden Wartezeit, und der Grund nannte den
// fehlenden Indexer nicht.
$neuerVersuch();
ReihenSuche::$http->abholungAbgewiesen = [];
ReihenSuche::$http->ohneTreffer        = ['zweit.test' => true];
$database->execute('UPDATE indexer SET disabled_till = NOW() + INTERVAL 10 MINUTE WHERE id = ?', [$indexerId]);

$lauf = $suchen(['item_ids' => [(int) $database->scalar('SELECT id FROM media_item WHERE tmdb_id = 990013')]]);

pruefe('Nichts geholt', $imDownload(), 0, (string) $lauf['message']);
pruefe('Der Grund nennt, wer gesucht hat', str_contains((string) $grundVon(990013), 'Reihentest Zwei 0'), true,
    (string) $grundVon(990013));
pruefe('Und wer ausgesetzt war', str_contains((string) $grundVon(990013), 'Reihentest ausgesetzt bis'), true,
    (string) $grundVon(990013));

$nach = $nachholungen();
pruefe('Eine Nachholung steht an', count($nach), 1);
pruefe('Erst wenn der Indexer wieder fragt',
    (string) ($nach[0]['queued_at'] ?? '') > (string) $database->scalar('SELECT disabled_till FROM indexer WHERE id = ?', [$indexerId]),
    true);
pruefe('Am Eintrag steht, wann', str_contains((string) $grundVon(990013), ' · neuer Versuch '), true);

// Eine Absage zum Zugang hält Stunden. Bis 0.8.12 wurde sie nur genannt,
// weil eine einzige Nachholung auf den spätesten Zeitpunkt aller Einheiten
// wartete; die Einheit lag dann bis zum nächsten planmäßigen Lauf. Jetzt
// bekommt jeder Zeitpunkt seine eigene Nachholung.
$neuerVersuch();
$database->execute('UPDATE indexer SET disabled_till = NOW() + INTERVAL 6 HOUR WHERE id = ?', [$indexerId]);
$suchen(['item_ids' => [(int) $database->scalar('SELECT id FROM media_item WHERE tmdb_id = 990013')]]);
pruefe('Eine lange Absage wird genannt', str_contains((string) $grundVon(990013), 'Reihentest ausgesetzt bis'), true,
    (string) $grundVon(990013));
$nach = $nachholungen();
pruefe('Und nachgeholt, sobald der Indexer wieder fragt', count($nach), 1);
pruefe('Nicht früher',
    (string) ($nach[0]['queued_at'] ?? '') > (string) $database->scalar('SELECT disabled_till FROM indexer WHERE id = ?', [$indexerId]),
    true);

// Zwei Zeitpunkte, zwei Nachholungen: wer in fünf Minuten wieder suchen kann,
// wartet nicht auf die Sperre eines anderen, die Stunden hält.
$neuerVersuch();
$nachholen = new ReflectionMethod(\App\Task\Handler\SearchWantedTask::class, 'nachholen');
$probe     = new ReihenSuche($database, $config, $logger->forChannel('SearchWanted'));
$bald      = (string) $database->scalar('SELECT NOW() + INTERVAL 5 MINUTE');
$spaet     = (string) $database->scalar('SELECT NOW() + INTERVAL 3 HOUR');
$einheitA  = (int) $database->scalar('SELECT u.id FROM media_unit u JOIN media_item i ON i.id = u.item_id WHERE i.tmdb_id = 990013');
$einheitB  = (int) $database->scalar('SELECT u.id FROM media_unit u JOIN media_item i ON i.id = u.item_id WHERE i.tmdb_id = 990014');
$termine   = $nachholen->invoke($probe, ['item_ids' => [1]], [
    $einheitA => ['label' => 'Bald', 'ab' => $bald],
    $einheitB => ['label' => 'Später', 'ab' => $spaet],
]);
$nach = $nachholungen();
pruefe('Zwei Zeitpunkte, zwei Nachholungen', count($nach), 2);
pruefe('Die frühe mit der frühen Einheit',
    (json_decode((string) ($nach[0]['body'] ?? ''), true)['unit_ids'] ?? null) === [$einheitA]
    && (string) $nach[0]['queued_at'] < $spaet, true);
pruefe('Die Auskunft nennt beide', substr_count((string) $termine, 'um '), 2, (string) $termine);

ReihenSuche::$http->ohneTreffer = [];
$neuerVersuch();

// --- 7 Für später eingereiht ----------------------------------------------------------

echo "\n== 7 Die Warteschlange kennt «später»\n";

$database->execute('DELETE FROM command');

$spaeter = $queue->spaeter('Housekeeping', ['probe' => 'später'],
    (string) $database->scalar('SELECT NOW() + INTERVAL 20 MINUTE'));
pruefe('Ein zweites Mal gibt denselben Auftrag',
    $queue->spaeter('Housekeeping', ['probe' => 'später'], (string) $database->scalar('SELECT NOW()')), $spaeter);
pruefe('Er nennt, worauf er wartet',
    str_starts_with((string) $database->scalar('SELECT message FROM command WHERE id = ?', [$spaeter]), 'wartet bis '), true);
pruefe('Vor der Zeit nimmt ihn niemand', $queue->claimNext(), null);

$jetzt = $queue->push('Housekeeping', ['probe' => 'jetzt']);
pruefe('Was jetzt dran ist, geht vor', (int) ($queue->claimNext()['id'] ?? 0), $jetzt);

// Gleicher Rumpf mit Umlaut: verglichen wurde mit anderer Schreibweise als
// eingetragen, und derselbe Auftrag lief zweimal.
$umlaut = $queue->push('Housekeeping', ['grund' => 'Prüfung']);
pruefe('Ein Rumpf mit Umlaut wird wiedererkannt', $queue->push('Housekeeping', ['grund' => 'Prüfung']), $umlaut);

// Seit 0.8.11 steht die Bedingung einmal, in CommandQueue::AN_DER_REIHE:
// zurueckgestellt ist nur, was spaeter() beschriftet hat (siehe zeit_test).
$systemQuelle = (string) file_get_contents($root . '/src/Web/Controller/SystemController.php');
$anDerReihe   = static fn (int $id): int => (int) $database->scalar(
    "SELECT COUNT(*) FROM command WHERE id = ? AND status IN ('queued', 'started') AND "
        . CommandQueue::AN_DER_REIHE,
    [$id]
);
pruefe('Die Systemseite zählt ihn nicht als laufend',
    str_contains($systemQuelle, 'CommandQueue::AN_DER_REIHE') && $anDerReihe($spaeter) === 0, true);
pruefe('Sondern nennt die Uhrzeit',
    str_contains(\App\Testing\Vorlage::lesen($root . '/templates/settings/system.twig'), 'ab {{ spaeter[k.name] }}')
    && str_contains($systemQuelle, 'CommandQueue::ZURUECKGESTELLT'), true);
pruefe('Die Aktivitätsanzeige ebenso',
    str_contains((string) file_get_contents($root . '/src/Web/Controller/QueueController.php'),
        "WHERE status IN ('queued', 'started') AND \" . \\App\\Task\\CommandQueue::AN_DER_REIHE"), true);

$database->execute('DELETE FROM command');

// --- 8 Am Telefon ------------------------------------------------------------------------

echo "\n== 8 Am Telefon\n";

$handy = \App\Testing\Vorlage::lesen($root . '/templates/handy/media.twig');
pruefe('Das Band schickt die Titel mit',
    str_contains($handy, 'data-teile="{{ fehlende|map(t => [t.tmdb_id, t.title])|json_encode }}"')
    && str_contains($handy, 'titel: titel'), true);

// Ohne Titel geht es weiterhin, nur mit Platzhalter bis zum Abgleich.
$database->execute('DELETE FROM media_item WHERE tmdb_id = 990016');
$_POST = ['tmdb_ids' => ['990016']];
$ohne = $antwort(fn () => $fluss->reiheAufnehmen());
pruefe('Ohne Titel entsteht ein Platzhalter',
    $database->scalar('SELECT title FROM media_item WHERE id = ?', [(int) ($ohne['item_id'] ?? 0)]), 'TMDB 990016');

$antraege = \App\Testing\Vorlage::lesen($root . '/templates/handy/requests.twig');
pruefe('Anträge gehen über dieselbe Adresse wie am Schreibtisch',
    str_contains($antraege, "url('/antrag/' ~ r.id ~ '/freigeben')")
    && str_contains($antraege, "url('/antrag/') }}' + id + '/ablehnen'"), true);
pruefe('Die Adresse, die es nie gab, ist fort', str_contains($antraege, "url('/antraege/"), false);

$wunsch = $database->insert('request', [
    'media_type' => 'movie', 'title' => 'Reihentest-Antrag', 'status' => 'pending', 'requested_by' => $benutzer,
]);
$_POST = [];
$falsch = $antwort(fn () => $fluss->decideRequest(['id' => (string) $wunsch, 'decision' => 'irgendwas']));
pruefe('Eine unbekannte Entscheidung wird abgewiesen', $falsch['error'] ?? null, 'Unbekannte Entscheidung.');
pruefe('Und lässt den Antrag offen',
    $database->scalar('SELECT status FROM request WHERE id = ?', [$wunsch]), 'pending');

$abgelehnt = $antwort(fn () => $fluss->decideRequest(['id' => (string) $wunsch, 'decision' => 'ablehnen']));
pruefe('«ablehnen» lehnt ab', $abgelehnt['status'] ?? null, 'declined');

$wanted = \App\Testing\Vorlage::lesen($root . '/templates/handy/wanted.twig');
pruefe('Die Liste am Telefon zeigt einen Grund auch ohne Suchzeit',
    str_contains($wanted, "{%- if not u.last_search and not u.last_search_reason %} · noch nicht gesucht"), true);

// --- 9 Vorschau ---------------------------------------------------------------------------

echo "\n== 9 Die Vorschau für Antragsteller\n";

$vorschau = \App\Testing\Vorlage::lesen($root . '/templates/vorschau.twig');
pruefe('Verwalter nehmen auf', str_contains($vorschau, "{% if is_manager %}"), true);
pruefe('Antragsteller beantragen',
    str_contains($vorschau, 'onclick="beantragen(this)">Anfragen</button>')
    && str_contains($vorschau, "data-url-antraege=\"{{ url('/antraege') }}\"")
    && str_contains($vorschau, 'foyerPost(vorschauDaten.urlAntraege'), true);
pruefe('Mit der Kennung, nicht nur dem Titel',
    str_contains($vorschau, 'data-tmdb-id="{{ tmdb_id }}"')
    && str_contains($vorschau, "quelle: 'tmdb', tmdb_id: vorschauDaten.tmdbId"), true);

// --- 10 Katalogtitel bleiben, wie sie sind ------------------------------------------------

echo "\n== 10 Ein Katalogtitel ist kein Releasename\n";

$anlegen = new ReflectionMethod(\App\Web\Controller\QueueController::class, 'eintragAnlegen');

$angelegt = static function (string $titel, int $kennung) use ($anlegen, $fluss, $database): array {
    $id = $anlegen->invoke($fluss, 'movie', $titel, null, 'tmdb', (string) $kennung, $kennung);

    return $database->one('SELECT title, year FROM media_item WHERE id = ?', [$id]) ?? [];
};

pruefe('«… 2049» bleibt ein Titel', $angelegt('Raumfahrer 2049', 990017), ['title' => 'Raumfahrer 2049', 'year' => null]);
pruefe('Ein Releasename wird weiter zerlegt',
    $angelegt('Die.Erfindung.Nebelwerk.2014.German.DTSHD.Dubbed.DL.2160p.UHD.BluRay.DV.HDR.HEVC.Remux-GrB', 990018),
    ['title' => 'Die Erfindung Nebelwerk', 'year' => 2014]);
pruefe('Auch mit Leerzeichen, wenn Qualität dabeisteht',
    $angelegt('Die Erfindung Nebelwerk 2014 German DL 1080p BluRay x264', 990019),
    ['title' => 'Die Erfindung Nebelwerk', 'year' => 2014]);

$aufraeumen();
unset($_COOKIE['foyer_session'], $_COOKIE['foyer_csrf'], $_SERVER['HTTP_X_CSRF_TOKEN']);

printf("\n%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);

exit($gescheitert === 0 ? 0 : 1);
