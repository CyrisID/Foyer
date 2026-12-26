<?php

declare(strict_types=1);

/**
 * Prueft, wie Foyer reagiert, wenn ein Import oder ein Download an etwas
 * haengt, das nicht am Release liegt: Zielordner, Platz, Ablage,
 * Einstellung, eine Datei in Benutzung, ein unbekannter Fehler. Dazu, was die
 * Download-Clients melden, und dass der RSS-Abruf nichts doppelt holt.
 *
 * Bis 0.8.12 kam ein solcher Auftrag nach einer halben Stunde wieder dran,
 * gleich woran es lag. Seit 0.8.13 traegt er seine Ursache, wird sofort im
 * Zustand gemeldet und laeuft an, sobald sie behoben ist.
 *
 * Vorbedingung: frische Ausgangslage mit leerer Warteschlange.
 * Aufruf:  php tests\hindernis_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/doubles/NewznabRss.php';
require __DIR__ . '/doubles/FakeNewznabHttp.php';
require __DIR__ . '/doubles/FakeUsenetHttp.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpClientInterface;
use App\Core\HttpResponse;
use App\Core\Logger;
use App\Download\Wiedervorlage;
use App\Library\FileMover;
use App\Library\Importhindernis;
use App\Task\Handler\CheckDownloadsTask;
use App\Task\Handler\CheckHealthTask;
use App\Task\Handler\ProcessImportsTask;
use App\Task\TaskProgress;
use App\Testing\FakeUsenetHttp;

$root     = dirname(__DIR__);
$settings = require $root . '/config/config.php';
date_default_timezone_set($settings['app']['timezone'] ?? 'Europe/Berlin');

$database = new Database($settings['db']);
$config   = new Config($database, $root . '/config/config.php');

final class HindernisAbgleich extends CheckDownloadsTask
{
    public FakeUsenetHttp $fake;

    protected function httpClient(): HttpClientInterface
    {
        return $this->fake ??= new FakeUsenetHttp();
    }

    public function doppel(): FakeUsenetHttp
    {
        return $this->httpClient();
    }
}

final class HindernisImport extends ProcessImportsTask
{
    public ?FakeUsenetHttp $fake = null;

    /** Wirft, statt ffprobe zu fragen: ein Fehler, den Foyer nicht kennt. */
    public ?\Throwable $wirft = null;

    protected function httpClient(): HttpClientInterface
    {
        return $this->fake ??= new FakeUsenetHttp();
    }

    protected function medienleser(): \App\Media\MediaInfoReader
    {
        if ($this->wirft !== null) {
            throw $this->wirft;
        }

        return parent::medienleser();
    }
}

/**
 * NZBGet in klein: Warteschlange leer, Verlauf wie vorgegeben, und es merkt
 * sich, was mit «editqueue» verlangt wurde.
 */
final class NzbgetDoppel implements HttpClientInterface
{
    /** @var list<array<string, mixed>> */
    public array $verlauf = [];

    /** @var list<array<int, mixed>> */
    public array $bearbeitet = [];

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        return new HttpResponse(404, '', 'text/plain');
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        return new HttpResponse(404, '', 'text/plain');
    }

    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        $methode = (string) ($payload['method'] ?? '');

        if ($methode === 'editqueue') {
            $this->bearbeitet[] = $payload['params'] ?? [];
        }

        $ergebnis = match ($methode) {
            'listgroups' => [],
            'history'    => $this->verlauf,
            'status'     => ['DownloadPaused' => false, 'PostPaused' => false, 'FreeDiskSpaceMB' => 500000],
            'editqueue'  => true,
            default      => '21.1',
        };

        return new HttpResponse(200, (string) json_encode(['result' => $ergebnis]), 'application/json');
    }
}

final class NzbgetAbgleich extends CheckDownloadsTask
{
    public NzbgetDoppel $doppel;

    protected function httpClient(): HttpClientInterface
    {
        return $this->doppel;
    }
}

/** Ein Indexer mit genau dem Feed, den der Test vorgibt; alles andere wie gehabt. */
final class RssDoppel implements HttpClientInterface
{
    /** @var list<array{0: string, 1: int}> Titel und Groesse */
    public array $feed = [];

    public FakeUsenetHttp $rest;

    public function __construct()
    {
        $this->rest = new FakeUsenetHttp();
    }

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        $pfad = (string) parse_url($url, PHP_URL_PATH);

        if (parse_url($url, PHP_URL_HOST) !== 'rss.test' || str_ends_with($pfad, '.nzb')) {
            return $this->rest->get($url, $query, $headers);
        }

        if (($query['t'] ?? '') === 'caps') {
            return new HttpResponse(200, '<caps><server title="Probeindexer"/></caps>', 'application/xml');
        }

        $eintraege = '';

        foreach ($this->feed as [$titel, $groesse]) {
            $schnipsel  = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $titel) ?? 'x');
            $eintraege .= \App\Testing\NewznabRss::eintrag($titel, "https://rss.test/details/$schnipsel",
                "https://rss.test/getnzb/$schnipsel.nzb", $groesse, ['category' => 5040], '-5 days');
        }

        return \App\Testing\NewznabRss::feed($eintraege);
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        return $this->rest->postForm($url, $query, $fields, $headers);
    }

    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        return $this->rest->postJson($url, $payload, $headers);
    }
}

final class ProbeRss extends \App\Task\Handler\RssSyncTask
{
    public static RssDoppel $http;

    protected function httpClient(): HttpClientInterface
    {
        return self::$http;
    }
}

final class StilleWartung extends \App\Task\Handler\HousekeepingTask
{
    protected function httpClient(): HttpClientInterface
    {
        return new FakeUsenetHttp();
    }
}

$bestanden   = 0;
$gescheitert = 0;

$check = static function (string $label, bool $ok, string $detail = '') use (&$bestanden, &$gescheitert): void {
    $ok ? $bestanden++ : $gescheitert++;
    printf("  %-62s %s%s\n", $label, $ok ? 'ok' : 'FEHLGESCHLAGEN', $ok || $detail === '' ? '' : "  ($detail)");
};

// --- Ausgangslage ----------------------------------------------------------

$ablage = '/tmp/downloads-hindernis';
$korb   = '/tmp/papierkorb-hindernis';
exec('rm -rf ' . escapeshellarg($ablage) . ' ' . escapeshellarg($korb) . ' /tmp/foyer-ziel-weg /tmp/foyer-ablage-weg');
mkdir($ablage, 0o777, true);
$config->saveSetting('recycle_bin_path', $korb);
$config->saveSetting('unrar_path', '');

$klient = $database->insert('download_client', [
    'name' => 'SABnzbd', 'implementation' => 'sabnzbd', 'priority' => 1,
    'settings' => json_encode(['host' => 'sab.test', 'port' => 8080, 'api_key' => 'test',
        'movie_category' => 'filme', 'series_category' => 'serien']),
]);

/** Ein Film ohne Datei, mit eigenem Ordner. */
$film = static function (string $titel, int $jahr, ?string $ordner = null) use ($database): array {
    $ordner ??= '/tmp/medien/filme/' . $titel . " ($jahr)";
    $id = $database->insert('media_item', [
        'media_type' => 'movie', 'title' => $titel, 'sort_title' => mb_strtolower($titel),
        'clean_title' => (new \App\Parser\ReleaseParser())->normaliseForMatching($titel),
        'year' => $jahr, 'path' => $ordner, 'root_folder_id' => 1,
        'quality_profile_id' => 1, 'monitored' => 1,
    ]);
    $einheit = $database->insert('media_unit', ['item_id' => $id, 'monitored' => 1]);

    return ['id' => $id, 'einheit' => $einheit, 'ordner' => $ordner];
};

/** Ein fertiger Download mit einer echten Videodatei. */
$download = static function (string $release, string $muster = '/tmp/muster/hd.mkv') use ($ablage): string {
    $ordner = $ablage . '/' . $release;
    @mkdir($ordner, 0o777, true);
    copy($muster, $ordner . '/' . $release . '.mkv');

    return $ordner;
};

/** Ein Auftrag in der Warteschlange. */
$auftrag = static function (?int $itemId, string $kennung, string $release, ?string $pfad, array $mehr = [])
    use ($database, $klient): int {
    $id = $database->insert('queue_item', $mehr + [
        'item_id' => $itemId, 'download_client_id' => $klient, 'download_id' => $kennung,
        'title' => $release, 'quality_id' => 14, 'size' => 3_000_000, 'size_left' => 0,
        'status' => 'completed', 'output_path' => $pfad,
    ]);

    return $id;
};

$zeile = static fn (int $id): array => $database->one('SELECT * FROM queue_item WHERE id = ?', [$id]) ?? [];

$importieren = static function (array $body = [], ?\Throwable $wirft = null) use ($database, $config): HindernisImport {
    $lauf = new HindernisImport($database, $config, new Logger($database, 'ProcessImports', true));
    $lauf->wirft = $wirft;
    $lauf->run($body, new TaskProgress($database, $database->insert('command', ['name' => 'ProcessImports', 'status' => 'started'])));

    return $lauf;
};

/** @param callable(FakeUsenetHttp):void $client */
$abgleichen = static function (callable $client) use ($database, $config): HindernisAbgleich {
    $lauf = new HindernisAbgleich($database, $config, new Logger($database, 'CheckDownloads', true));
    $client($lauf->doppel());
    $lauf->run([], new TaskProgress($database, $database->insert('command', ['name' => 'CheckDownloads', 'status' => 'started'])));

    return $lauf;
};

$zustand = static function () use ($database, $config): array {
    (new CheckHealthTask($database, $config, new Logger($database, 'CheckHealth', false)))
        ->run([], new TaskProgress($database, $database->insert('command', ['name' => 'CheckHealth', 'status' => 'started'])));

    return $database->keyValue('SELECT source, message FROM health_check');
};

$eingereiht = static fn (string $name): int => (int) $database->scalar(
    "SELECT COUNT(*) FROM command WHERE name = ? AND status = 'queued'", [$name]
);

$protokoll = static fn (string $stufe, string $text): int => (int) $database->scalar(
    'SELECT COUNT(*) FROM app_log WHERE level = ? AND message LIKE ?', [$stufe, '%' . $text . '%']
);

$faellig = static fn (int $id) => $database->execute(
    'UPDATE queue_item SET wieder_ab = NOW() - INTERVAL 1 MINUTE WHERE id = ?', [$id]
);

// --- Abstaende -------------------------------------------------------------
echo "\n== Abstände zwischen zwei Versuchen\n";

$check('1, 2, 4, 8, dann alle 15 Minuten',
    array_map([Wiedervorlage::class, 'abstand'], [1, 2, 3, 4, 5, 6, 40]) === [1, 2, 4, 8, 15, 15, 15]);

// --- Die Pruefung, ob ein Hindernis behoben ist -----------------------------
echo "\n== Ist die Ursache behoben?\n";

$behoben = static fn (string $art, ?string $pfad, ?int $bedarf = null): bool => Wiedervorlage::behoben(
    ['hindernis' => $art, 'hindernis_pfad' => $pfad, 'hindernis_bedarf' => $bedarf], $database, $config
);

$check('Zielordner vorhanden und beschreibbar', $behoben('ziel', $ablage));
$check('Zielordner fehlt', !$behoben('ziel', '/tmp/gibt-es-nicht-' . getmypid()));
$check('Zielordner, in den nicht geschrieben werden darf', !$behoben('ziel', '/proc'));
$check('Genug Platz', $behoben('platz', $ablage, 1024));
$check('Zu wenig Platz', !$behoben('platz', $ablage, PHP_INT_MAX >> 2));
$check('Ablage wieder erreichbar', $behoben('quelle', $ablage));
$check('Ablage weiterhin weg', !$behoben('quelle', '/tmp/gibt-es-nicht-' . getmypid()));
$check('Ohne unrar fehlt die Einstellung', !$behoben('einstellung', 'unrar'));
$config->saveSetting('unrar_path', '/bin/true');
$check('Mit eingetragenem unrar ist sie da', $behoben('einstellung', 'unrar'));
$config->saveSetting('unrar_path', '');
$check('Ein Wurzelordner für Filme ist eingerichtet', $behoben('einstellung', 'wurzel:movie'));
$database->execute("DELETE FROM root_folder WHERE media_type = 'series'");
$check('Für Serien fehlt er', !$behoben('einstellung', 'wurzel:series'));
$database->insert('root_folder', ['path' => '/tmp/medien/serien', 'media_type' => 'series']);
$check('Eine belegte Datei prüft der nächste Versuch', $behoben('belegt', '/irgendwo'));
$check('Ein unbekannter Fehler ebenso', $behoben('fehler', null));

$check('Die Schreibprobe hinterlässt nichts',
    glob($ablage . '/.foyer-schreibprobe-*') === []);

// --- Laufwerke -------------------------------------------------------------
echo "\n== Dasselbe Laufwerk?\n";

$check('D:\\Downloads und D:\\Medien', FileMover::gleichesLaufwerk('D:\\Downloads\\x.mkv', 'D:\\Medien\\Filme'));
$check('C: und D: nicht', !FileMover::gleichesLaufwerk('C:\\Downloads\\x.mkv', 'D:\\Medien'));
$check('Dieselbe Freigabe, andere Schreibweise',
    FileMover::gleichesLaufwerk('\\\\nas\\filme\\a.mkv', '\\\\NAS\\Filme\\Ordner'));
$check('Zwei Freigaben desselben Rechners nicht',
    !FileMover::gleichesLaufwerk('\\\\nas\\filme\\a.mkv', '\\\\nas\\serien\\b'));
$check('Laufwerk und Freigabe nicht', !FileMover::gleichesLaufwerk('D:\\a.mkv', '\\\\nas\\filme'));
$check('Unter Linux über die Geräte-Nummer', FileMover::gleichesLaufwerk($ablage, '/tmp'));

$mover = new FileMover($config, new Logger($database, 'probe', false));
$kopie = (new ReflectionMethod(FileMover::class, 'kopierHindernis'))
    ->invoke($mover, $ablage, PHP_INT_MAX >> 2, $ablage . '/ziel.mkv');
$check('Scheitert eine Kopie bei voller Platte, heißt es «platz»',
    $kopie instanceof Importhindernis && $kopie->art === Importhindernis::PLATZ && $kopie->bedarf > 0);
$kopie = (new ReflectionMethod(FileMover::class, 'kopierHindernis'))
    ->invoke($mover, $ablage, 10, $ablage . '/ziel.mkv');
$check('Mit Platz und Schreibrecht bleibt es ein unbekannter Fehler', $kopie->art === Importhindernis::FEHLER);

// --- Zielordner nicht erreichbar --------------------------------------------
echo "\n== Der Zielordner ist nicht erreichbar\n";

$a       = $film('Probefilm Ziel', 2020, '/tmp/foyer-ziel-weg/Probefilm Ziel (2020)');
$quelleA = $download('Probefilm.Ziel.2020.1080p.WEB-DL-GRP');
$idA     = $auftrag($a['id'], 'probe-ziel', 'Probefilm.Ziel.2020.1080p.WEB-DL-GRP', $quelleA);
$database->insert('queue_unit', ['queue_id' => $idA, 'unit_id' => $a['einheit']]);

$database->execute("DELETE FROM command WHERE name = 'CheckHealth'");
$importieren();
$z = $zeile($idA);

$check('Der Auftrag wartet, mit Ursache', $z['status'] === 'warning' && $z['hindernis'] === 'ziel', $z['status'] . '/' . $z['hindernis']);
$check('Geprüft wird der fehlende Wurzelordner', $z['hindernis_pfad'] === '/tmp/foyer-ziel-weg', (string) $z['hindernis_pfad']);
$check('Die Meldung sagt, was los ist und was geschieht',
    str_contains((string) $z['status_message'], 'nicht erreichbar')
    && str_contains((string) $z['status_message'], 'läuft von selbst an'), (string) $z['status_message']);
$check('Erster Versuch, der nächste frühestens in einer Minute',
    (int) $z['versuche'] === 1
    && (int) $database->scalar('SELECT TIMESTAMPDIFF(SECOND, NOW(), wieder_ab) FROM queue_item WHERE id = ?', [$idA]) > 30);
$check('Die Datei liegt unberührt im Ablageordner',
    is_file($quelleA . '/Probefilm.Ziel.2020.1080p.WEB-DL-GRP.mkv'));
$check('Die Zustandsprüfung ist gleich angestoßen', $eingereiht('CheckHealth') === 1);
$check('Im Protokoll einmal als Warnung', $protokoll('warn', 'Probefilm.Ziel.2020') === 1);
$check('Das Release ist nicht gesperrt',
    (int) $database->scalar("SELECT COUNT(*) FROM blocklist WHERE source_title LIKE 'Probefilm.Ziel%'") === 0);

$befunde = $zustand();
$check('Im Zustand als Fehler, mit Ort',
    isset($befunde['import_ziel']) && str_contains($befunde['import_ziel'], '/tmp/foyer-ziel-weg')
    && $database->scalar("SELECT level FROM health_check WHERE source = 'import_ziel'") === 'error',
    implode(' | ', $befunde));

// Dieselbe Ursache beim naechsten Versuch: leiser, mit wachsendem Abstand.
$database->execute("UPDATE queue_item SET status = 'completed' WHERE id = ?", [$idA]);
$importieren();
$z = $zeile($idA);
$check('Zweiter Fehlversuch: zwei Minuten Abstand',
    (int) $z['versuche'] === 2
    && (int) $database->scalar('SELECT TIMESTAMPDIFF(SECOND, NOW(), wieder_ab) FROM queue_item WHERE id = ?', [$idA]) > 90);
$check('Und nur noch als Einzelheit im Protokoll', $protokoll('warn', 'Probefilm.Ziel.2020') === 1);

// Der Abgleich legt ihn nicht vor, solange der Ordner fehlt — auch wenn der
// Client «fertig» meldet und der Abstand abgelaufen ist.
$faellig($idA);
$abgleichen(static fn (FakeUsenetHttp $c) => $c->reportCompleted('probe-ziel', 'Probefilm.Ziel.2020.1080p.WEB-DL-GRP', 3_000_000, $quelleA));
$check('Solange der Ordner fehlt, wartet er', $zeile($idA)['status'] === 'warning');

mkdir('/tmp/foyer-ziel-weg', 0o777, true);
$database->execute("DELETE FROM command WHERE name = 'ProcessImports'");
$abgleichen(static fn (FakeUsenetHttp $c) => $c->reportCompleted('probe-ziel', 'Probefilm.Ziel.2020.1080p.WEB-DL-GRP', 3_000_000, $quelleA));
$check('Ist er wieder da, geht der Auftrag sofort zum Import', $zeile($idA)['status'] === 'completed');
$check('Und der Import ist angestoßen', $eingereiht('ProcessImports') === 1);

$importieren();
$check('Dann wird importiert', $zeile($idA)['status'] === 'imported');
$check('Die Datei liegt im Regal',
    glob('/tmp/foyer-ziel-weg/Probefilm Ziel (2020)/*.mkv') !== []);
$befunde = $zustand();
$check('Und der Zustand ist wieder sauber', !isset($befunde['import_ziel']), implode(' | ', array_keys($befunde)));

// --- Ein unbekannter Fehler -------------------------------------------------
echo "\n== Ein unbekannter Fehler: fünf Versuche, dann Ersatz\n";

$b       = $film('Probefilm Fehler', 2021);
$quelleB = $download('Probefilm.Fehler.2021.1080p.WEB-DL-GRP');
$idB     = $auftrag($b['id'], 'probe-fehler', 'Probefilm.Fehler.2021.1080p.WEB-DL-GRP', $quelleB);
$database->insert('queue_unit', ['queue_id' => $idB, 'unit_id' => $b['einheit']]);

$verlauf = [];

for ($n = 1; $n <= 4; $n++) {
    $database->execute("UPDATE queue_item SET status = 'completed' WHERE id = ?", [$idB]);
    $importieren([], new \RuntimeException('Probe: Lesefehler'));
    $z = $zeile($idB);
    $verlauf[] = $z['status'] . '/' . $z['hindernis'] . '/' . $z['versuche'];
}

$check('Vier Fehlversuche: wartet, als «fehler» gezählt',
    $verlauf === ['warning/fehler/1', 'warning/fehler/2', 'warning/fehler/3', 'warning/fehler/4'], implode(' ', $verlauf));
$check('Die Meldung nennt den nächsten Versuch', str_contains((string) $z['status_message'], '(5 von 5)'),
    (string) $z['status_message']);
$check('Als Fehler protokolliert, einmal', $protokoll('error', 'Probe: Lesefehler') === 1);

$database->execute("DELETE FROM command WHERE name = 'SearchWanted'");
$database->execute("UPDATE queue_item SET status = 'completed' WHERE id = ?", [$idB]);
$importieren([], new \RuntimeException('Probe: Lesefehler'));
$z = $zeile($idB);

$check('Beim fünften: gescheitert', $z['status'] === 'failed', $z['status']);
$check('Mit Grund', str_starts_with((string) $z['status_message'], 'Import: 5-mal gescheitert'), (string) $z['status_message']);
$check('Das Release ist gesperrt',
    (int) $database->scalar("SELECT COUNT(*) FROM blocklist WHERE source_title = 'Probefilm.Fehler.2021.1080p.WEB-DL-GRP'") === 1);
$check('Und es wird sofort Ersatz gesucht',
    (int) $database->scalar("SELECT COUNT(*) FROM command WHERE name = 'SearchWanted' AND status = 'queued'
        AND JSON_VALUE(body, '$.item_id') = ?", [$b['id']]) === 1);

// --- Die Ablage ist nicht erreichbar -----------------------------------------
echo "\n== Die Ablage des Clients ist nicht erreichbar\n";

$c   = $film('Probefilm Quelle', 2022);
$idC = $auftrag($c['id'], 'probe-quelle', 'Probefilm.Quelle.2022.1080p.WEB-DL-GRP',
    '/tmp/foyer-ablage-weg/filme/Probefilm.Quelle.2022.1080p.WEB-DL-GRP');
$importieren();
$z = $zeile($idC);

$check('Wartet auf die Ablage, statt zu sperren', $z['status'] === 'warning' && $z['hindernis'] === 'quelle');
$check('Geprüft wird der Ordner darüber', $z['hindernis_pfad'] === '/tmp/foyer-ablage-weg/filme');
$check('Nicht gesperrt',
    (int) $database->scalar("SELECT COUNT(*) FROM blocklist WHERE source_title LIKE 'Probefilm.Quelle%'") === 0);

// Wieder da: der Abgleich legt vor, auch ohne dass der Client den Auftrag
// noch kennt.
mkdir('/tmp/foyer-ablage-weg/filme/Probefilm.Quelle.2022.1080p.WEB-DL-GRP', 0o777, true);
copy('/tmp/muster/hd.mkv', '/tmp/foyer-ablage-weg/filme/Probefilm.Quelle.2022.1080p.WEB-DL-GRP/Probefilm.Quelle.2022.1080p.WEB-DL-GRP.mkv');
$faellig($idC);
$abgleichen(static fn (FakeUsenetHttp $c) => null);
$check('Ist sie wieder da, geht es weiter, auch ohne den Client', $zeile($idC)['status'] === 'completed', $zeile($idC)['status']);
$abgleichen(static fn (FakeUsenetHttp $c) => null);
$check('Ein fertiger Auftrag, den der Client vergessen hat, wird nicht abgehakt',
    $zeile($idC)['status'] === 'completed', $zeile($idC)['status']);
$importieren();
$check('Und importiert', $zeile($idC)['status'] === 'imported');

// --- Was im Ablageordner liegt ----------------------------------------------
echo "\n== Keine Videodatei im Ablageordner\n";

$d     = $film('Probefilm Archiv', 2019);
$archiv = $ablage . '/Probefilm.Archiv.2019.1080p.WEB-DL-GRP';
mkdir($archiv, 0o777, true);
file_put_contents($archiv . '/probefilm.archiv.rar', 'Rar!');
$idD = $auftrag($d['id'], 'probe-archiv', 'Probefilm.Archiv.2019.1080p.WEB-DL-GRP', $archiv);
$importieren();
$z = $zeile($idD);
$check('Archive ohne unrar: es fehlt eine Einstellung',
    $z['status'] === 'warning' && $z['hindernis'] === 'einstellung' && $z['hindernis_pfad'] === 'unrar',
    $z['status'] . '/' . $z['hindernis']);
$check('Die Meldung sagt, was zu tun ist', str_contains((string) $z['status_message'], 'unrar'), (string) $z['status_message']);
$check('Das Release wird nicht gesperrt',
    (int) $database->scalar("SELECT COUNT(*) FROM blocklist WHERE source_title LIKE 'Probefilm.Archiv%'") === 0);

$e      = $film('Probefilm Leer', 2018);
$leer   = $ablage . '/Probefilm.Leer.2018.1080p.WEB-DL-GRP';
mkdir($leer, 0o777, true);
file_put_contents($leer . '/probefilm.leer.nfo', 'nur Beiwerk');
$idE = $auftrag($e['id'], 'probe-leer', 'Probefilm.Leer.2018.1080p.WEB-DL-GRP', $leer);
$database->execute("DELETE FROM command WHERE name = 'SearchWanted'");
$importieren();
$z = $zeile($idE);
$check('Nur Beiwerk: unbrauchbar, sofort', $z['status'] === 'failed', $z['status']);
$check('Die Meldung sagt, was dort liegt', str_contains((string) $z['status_message'], 'nfo'), (string) $z['status_message']);
$check('Gesperrt und Ersatz gesucht',
    (int) $database->scalar("SELECT COUNT(*) FROM blocklist WHERE source_title LIKE 'Probefilm.Leer%'") === 1
    && $eingereiht('SearchWanted') === 1);

// --- Der Eintrag wurde geloescht ---------------------------------------------
echo "\n== Der Eintrag wurde gelöscht, während der Download lief\n";

$quelleF = $download('Probefilm.Weg.2017.1080p.WEB-DL-GRP');
$idF     = $auftrag(null, 'probe-weg', 'Probefilm.Weg.2017.1080p.WEB-DL-GRP', $quelleF);
$importieren();
$z = $zeile($idF);
$check('Erledigt statt Hinweis', $z['status'] === 'imported' && str_contains((string) $z['status_message'], 'gelöscht'),
    $z['status'] . ': ' . $z['status_message']);
$check('Nicht gesperrt',
    (int) $database->scalar("SELECT COUNT(*) FROM blocklist WHERE source_title LIKE 'Probefilm.Weg%'") === 0);
$check('Die Datei liegt im Papierkorb',
    glob($korb . '/*/Probefilm.Weg.2017.1080p.WEB-DL-GRP.mkv') !== []);

// --- Von Hand: jetzt ----------------------------------------------------------
echo "\n== «Importieren» von Hand wartet nicht\n";

$g       = $film('Probefilm Jetzt', 2016);
$quelleG = $download('Probefilm.Jetzt.2016.1080p.WEB-DL-GRP');
$idG     = $auftrag($g['id'], 'probe-jetzt', 'Probefilm.Jetzt.2016.1080p.WEB-DL-GRP', $quelleG, [
    'status' => 'warning', 'hindernis' => 'belegt', 'versuche' => 5,
    'status_message' => 'Die Datei ist in Benutzung. Neuer Versuch um später.',
]);
$database->execute('UPDATE queue_item SET wieder_ab = NOW() + INTERVAL 15 MINUTE WHERE id = ?', [$idG]);
$importieren();
$check('Der Zeitplan wartet den Abstand ab', $zeile($idG)['status'] === 'warning');
$importieren(['jetzt' => true]);
$check('Von Hand angestoßen kommt er sofort dran', $zeile($idG)['status'] === 'imported', $zeile($idG)['status']);
$check('Der Knopf schickt «jetzt» mit',
    str_contains((string) file_get_contents($root . '/src/Web/Controller/QueueController.php'), "'ProcessImports'                 => ['jetzt' => true]"));

// --- Austausch in sicherer Reihenfolge ---------------------------------------
echo "\n== Austausch: erst verbuchen, dann wegräumen\n";

$h      = $film('Probefilm Tausch', 2015);
@mkdir($h['ordner'], 0o777, true);
$altName = 'Probefilm Tausch (2015) [WEBDL-1080p].mkv';
copy('/tmp/muster/hd.mkv', $h['ordner'] . '/' . $altName);
$altId = $database->insert('media_file', ['item_id' => $h['id'], 'relative_path' => $altName,
    'size' => filesize($h['ordner'] . '/' . $altName), 'quality_id' => 14, 'quality_revision' => 1,
    'scene_name' => 'Probefilm.Tausch.2015.1080p.WEB-DL-ALT', 'media_source' => 'name']);
$database->insert('unit_file', ['unit_id' => $h['einheit'], 'file_id' => $altId]);
file_put_contents($h['ordner'] . '/' . $altName . '.kennung', 'alt');

// Ein Fehler beim Verbuchen: der Austausch muss sich zuruecknehmen.
$database->pdo()->exec("CREATE TRIGGER probe_verbuchen BEFORE INSERT ON media_file FOR EACH ROW
    BEGIN IF NEW.scene_name LIKE 'Probefilm.Tausch.2015.PROPER%' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Probe: Verbuchen scheitert'; END IF; END");

$quelleH = $download('Probefilm.Tausch.2015.PROPER.1080p.WEB-DL-GRP');
$idH     = $auftrag($h['id'], 'probe-tausch', 'Probefilm.Tausch.2015.PROPER.1080p.WEB-DL-GRP', $quelleH,
    ['quality_revision' => 2]);
$importieren();
$z = $zeile($idH);
$check('Scheitert das Verbuchen, wartet der Auftrag', $z['status'] === 'warning' && $z['hindernis'] === 'fehler',
    $z['status'] . '/' . $z['hindernis'] . ': ' . $z['status_message']);
$check('Die alte Datei liegt wieder unter ihrem Namen', is_file($h['ordner'] . '/' . $altName));
$check('Nichts ist beiseite liegengeblieben', glob($h['ordner'] . '/*.foyer-ersetzt') === []);
$check('Die neue liegt wieder im Ablageordner',
    is_file($quelleH . '/Probefilm.Tausch.2015.PROPER.1080p.WEB-DL-GRP.mkv'));
$check('Und die alte Zeile steht noch',
    (int) $database->scalar('SELECT COUNT(*) FROM media_file WHERE id = ?', [$altId]) === 1);

$database->pdo()->exec('DROP TRIGGER probe_verbuchen');
$database->execute("UPDATE queue_item SET status = 'completed' WHERE id = ?", [$idH]);
$importieren();
$z = $zeile($idH);
$dateien = array_map('basename', glob($h['ordner'] . '/*.mkv') ?: []);
$check('Jetzt wird ersetzt', $z['status'] === 'imported', $z['status'] . ': ' . $z['status_message']);
$check('Die neue trägt den richtigen Namen, ohne «(2)»', $dateien === [$altName], implode(', ', $dateien));
$check('Es ist wirklich die neue',
    (string) $database->scalar('SELECT scene_name FROM media_file WHERE item_id = ?', [$h['id']])
        === 'Probefilm.Tausch.2015.PROPER.1080p.WEB-DL-GRP');
$check('Die alte liegt im Papierkorb, unter ihrem Namen', is_file($korb . '/' . date('Y-m-d') . '/' . $altName));
$check('Und nur die neue Zeile ist verbucht',
    (int) $database->scalar('SELECT COUNT(*) FROM media_file WHERE item_id = ?', [$h['id']]) === 1);

// --- Entpacken mangels Platz --------------------------------------------------
echo "\n== Der Client konnte mangels Platz nicht entpacken\n";

$i        = $film('Probefilm Platz', 2014);
$quelleI  = $ablage . '/Probefilm.Platz.2014.1080p.WEB-DL-GRP';
mkdir($quelleI, 0o777, true);
$idI = $auftrag($i['id'], 'probe-platz', 'Probefilm.Platz.2014.1080p.WEB-DL-GRP', null,
    ['status' => 'downloading', 'size_left' => 0]);
$database->execute("DELETE FROM command WHERE name = 'CheckHealth'");
$abgleichen(static fn (FakeUsenetHttp $c) => $c->reportSpaceFailure('probe-platz', 'Probefilm.Platz.2014.1080p.WEB-DL-GRP', 3_000_000, $quelleI));
$z = $zeile($idI);
$check('Kein Fehlschlag, sondern ein wartender Download',
    $z['status'] === 'warning' && $z['hindernis'] === 'entpackplatz', $z['status'] . '/' . $z['hindernis']);
$check('Nicht gesperrt',
    (int) $database->scalar("SELECT COUNT(*) FROM blocklist WHERE source_title LIKE 'Probefilm.Platz%'") === 0);
$check('Die Meldung sagt es', str_contains((string) $z['status_message'], 'konnte nicht entpacken'), (string) $z['status_message']);
$check('Der Zustand ist angestoßen', $eingereiht('CheckHealth') === 1);

$lauf = $abgleichen(static fn (FakeUsenetHttp $c) => $c->reportSpaceFailure('probe-platz', 'Probefilm.Platz.2014.1080p.WEB-DL-GRP', 3_000_000, $quelleI));
$z = $zeile($idI);
$check('Ist Platz frei, stößt Foyer das Entpacken neu an', $lauf->fake->retried === ['probe-platz'], implode(',', $lauf->fake->retried));
$check('Der Auftrag läuft wieder, unter der neuen Kennung',
    $z['status'] === 'downloading' && $z['download_id'] === 'SABnzbd_nzo_neu1', $z['status'] . ' ' . $z['download_id']);

$abgleichen(static fn (FakeUsenetHttp $c) => $c->reportCompleted('SABnzbd_nzo_neu1', 'Probefilm.Platz.2014.1080p.WEB-DL-GRP', 3_000_000, $quelleI));
$z = $zeile($idI);
$check('Ist er fertig, ist das Hindernis vorbei', $z['status'] === 'completed' && $z['hindernis'] === null,
    $z['status'] . '/' . var_export($z['hindernis'], true));

// --- Der Zwilling, der selbst ein Auftrag ist --------------------------------
echo "\n== Ein Zwilling, der schon verfolgt wird\n";

// Der Fall: zweimal dasselbe Release geholt, beide Auftraege kennt Foyer.
// NZBGet verwirft den einen als Dublette, der andere laeuft durch. Bis 0.8.12
// bekam der verworfene die Kennung des Zwillings — die schon vergeben war; das
// UPDATE scheiterte am eindeutigen Schluessel, und mit ihm der ganze Abgleich.
$database->execute('UPDATE download_client SET enabled = 0 WHERE id = ?', [$klient]);
$nzbget = $database->insert('download_client', [
    'name' => 'NZBGet', 'implementation' => 'nzbget', 'priority' => 2,
    'settings' => json_encode(['host' => 'nzbget.test', 'port' => 6789]),
]);

$j       = $film('Probefilm Zwilling', 2013);
$leerJ   = $ablage . '/Probefilm.Zwilling.2013.1080p.WEB-DL-GRP.#2';
mkdir($leerJ, 0o777, true);
$quelleJ = $download('Probefilm.Zwilling.2013.1080p.WEB-DL-GRP');
$idJa = $auftrag($j['id'], '501', 'Probefilm.Zwilling.2013.1080p.WEB-DL-GRP', null,
    ['status' => 'downloading', 'download_client_id' => $nzbget]);
$idJb = $auftrag($j['id'], '502', 'Probefilm.Zwilling.2013.1080p.WEB-DL-GRP', null,
    ['status' => 'downloading', 'download_client_id' => $nzbget]);
$database->insert('queue_unit', ['queue_id' => $idJa, 'unit_id' => $j['einheit']]);

$doppel = new NzbgetDoppel();
$doppel->verlauf = [
    ['NZBID' => 501, 'Name' => 'Probefilm.Zwilling.2013.1080p.WEB-DL-GRP', 'Status' => 'DELETED/DUPE',
        'FileSizeMB' => 3, 'DestDir' => $leerJ],
    ['NZBID' => 502, 'Name' => 'Probefilm.Zwilling.2013.1080p.WEB-DL-GRP', 'Status' => 'SUCCESS/ALL',
        'FileSizeMB' => 3, 'DestDir' => '/tmp/gibt-es-nicht', 'FinalDir' => $quelleJ],
];

$lauf = new NzbgetAbgleich($database, $config, new Logger($database, 'CheckDownloads', true));
$lauf->doppel = $doppel;

try {
    $lauf->run([], new TaskProgress($database, $database->insert('command', ['name' => 'CheckDownloads', 'status' => 'started'])));
    $durch = true;
} catch (\Throwable $fehler) {
    $durch = false;
    echo '    ' . $fehler->getMessage() . "\n";
}

$check('Der Abgleich läuft durch', $durch);
$check('Die Dublette ist erledigt',
    $zeile($idJa)['status'] === 'imported' && str_contains((string) $zeile($idJa)['status_message'], 'Dublette'),
    $zeile($idJa)['status'] . ': ' . $zeile($idJa)['status_message']);
$check('Ihre Folgen gehen an den Zwilling',
    (int) $database->scalar('SELECT COUNT(*) FROM queue_unit WHERE queue_id = ? AND unit_id = ?', [$idJb, $j['einheit']]) === 1);
$check('Jeder behält seine Kennung', $zeile($idJa)['download_id'] === '501' && $zeile($idJb)['download_id'] === '502');
$check('Der Zwilling ist fertig, mit dem Ort aus FinalDir',
    $zeile($idJb)['status'] === 'completed' && $zeile($idJb)['output_path'] === $quelleJ,
    $zeile($idJb)['status'] . ' ' . $zeile($idJb)['output_path']);

// Die Auswertung des NZBGet-Verlaufs.
$ausgang = new ReflectionMethod(\App\Download\NzbgetClient::class, 'ausgang');
$erwartet = [
    'SUCCESS/ALL' => 'completed', 'SUCCESS/UNPACK' => 'completed', 'WARNING/SCRIPT' => 'completed',
    'WARNING/SPACE' => 'platzmangel', 'WARNING/PASSWORD' => 'failed', 'WARNING/DAMAGED' => 'failed',
    'WARNING/REPAIRABLE' => 'failed', 'WARNING/HEALTH' => 'failed', 'WARNING/SKIPPED' => 'failed',
    'FAILURE/PAR' => 'failed', 'DELETED/MANUAL' => 'deleted', 'DELETED/DUPE' => 'deleted',
];
$ist = [];

foreach (array_keys($erwartet) as $status) {
    $ist[$status] = $ausgang->invoke(null, $status);
}

$check('NZBGet: nur SUCCESS und WARNING/SCRIPT sind fertig, SPACE wartet auf Platz',
    $ist === $erwartet, json_encode(array_diff_assoc($ist, $erwartet)) ?: '');

$client = (new \App\Download\DownloadClientFactory($doppel))->create(
    $database->one('SELECT * FROM download_client WHERE id = ?', [$nzbget]) ?? []
);
$client->nachbearbeiten('77');
$check('NZBGet entpackt neu über «HistoryProcess», unter derselben Kennung',
    end($doppel->bearbeitet) === ['HistoryProcess', 0, '', [77]]);

// Und SABnzbd: im Verlauf steht ein Auftrag schon waehrend der Nachbearbeitung.
$sab = new ReflectionMethod(\App\Download\SabnzbdClient::class, 'ausgang');
$faelle = [
    ['Completed', '', 'completed'], ['Extracting', '', 'downloading'], ['Verifying', '', 'downloading'],
    ['Repairing', '', 'downloading'], ['Moving', '', 'downloading'], ['Running', '', 'downloading'],
    ['QuickCheck', '', 'downloading'], ['Queued', '', 'downloading'],
    ['Failed', 'Unpacking failed, write error or disk is full?', 'platzmangel'],
    ['Failed', 'Entpacken fehlgeschlagen, Schreibfehler oder Festplatte voll?', 'platzmangel'],
    ['Failed', 'Repair failed, not enough repair blocks', 'failed'],
];
$falsch = [];

foreach ($faelle as [$status, $meldung, $soll]) {
    if (($wert = $sab->invoke(null, $status, $meldung)) !== $soll) {
        $falsch[] = "$status: $wert";
    }
}

$check('SABnzbd: fertig ist nur «Completed», Nachbearbeitung läuft noch', $falsch === [], implode(', ', $falsch));

$database->execute('UPDATE download_client SET enabled = 0 WHERE id = ?', [$nzbget]);
$database->execute('UPDATE download_client SET enabled = 1 WHERE id = ?', [$klient]);

// --- Ein Auftrag, der stoert, haelt die anderen nicht auf --------------------
echo "\n== Ein gestörter Auftrag hält den Abgleich nicht auf\n";

$k       = $film('Probefilm Stoerung', 2012);
$quelleK = $download('Probefilm.Stoerung.2012.1080p.WEB-DL-GRP');
$idKs = $auftrag($k['id'], 'probe-stoer', 'Probefilm.Stoerung.2012.STOER.1080p.WEB-DL-GRP', null, ['status' => 'downloading']);
$idKg = $auftrag($k['id'], 'probe-gut', 'Probefilm.Stoerung.2012.1080p.WEB-DL-GRP', null, ['status' => 'downloading']);
$database->pdo()->exec("CREATE TRIGGER probe_stoerung BEFORE UPDATE ON queue_item FOR EACH ROW
    BEGIN IF NEW.download_id = 'probe-stoer' AND NEW.status <> OLD.status THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Probe: Abgleich scheitert'; END IF; END");
$melden = static function (FakeUsenetHttp $c) use ($quelleK): void {
    $c->reportCompleted('probe-stoer', 'Probefilm.Stoerung.2012.STOER.1080p.WEB-DL-GRP', 3_000_000, $quelleK);
    $c->reportCompleted('probe-gut', 'Probefilm.Stoerung.2012.1080p.WEB-DL-GRP', 3_000_000, $quelleK);
};
$abgleichen($melden);
$check('Der andere Auftrag wird trotzdem fertig', $zeile($idKg)['status'] === 'completed', $zeile($idKg)['status']);
$check('Die Störung steht einmal als Fehler im Protokoll', $protokoll('error', 'Probe: Abgleich scheitert') === 1);
$abgleichen($melden);
$check('Beim nächsten Lauf nicht noch einmal', $protokoll('error', 'Probe: Abgleich scheitert') === 1);
$database->pdo()->exec('DROP TRIGGER probe_stoerung');

// --- Wartende Importe sind nicht vergessen -----------------------------------
echo "\n== Wartende Importe zählen als laufend und bleiben stehen\n";

$l   = $film('Probefilm Warten', 2011);
$idL = $auftrag($l['id'], 'probe-warten', 'Probefilm.Warten.2011.1080p.WEB-DL-GRP', $ablage . '/x', [
    'status' => 'warning', 'hindernis' => 'platz', 'hindernis_pfad' => $ablage, 'hindernis_bedarf' => PHP_INT_MAX >> 2,
]);
$database->insert('queue_unit', ['queue_id' => $idL, 'unit_id' => $l['einheit']]);
$database->execute("UPDATE media_item SET last_info_sync = NOW() WHERE id = ?", [$l['id']]);

$suche  = new \App\Task\Handler\SearchWantedTask($database, $config, new Logger($database, 'SearchWanted', false));
$zielen = static fn (): int => count((new ReflectionMethod($suche, 'missingTargets'))->invoke($suche, ['item_id' => $l['id']]));
$check('Die Folge ist kein Suchziel: der Download liegt ja da', $zielen() === 0);
$database->execute("UPDATE queue_item SET status = 'failed' WHERE id = ?", [$idL]);
$check('Gegenprobe: nach einem Fehlschlag schon', $zielen() === 1);
$database->execute("UPDATE queue_item SET status = 'warning' WHERE id = ?", [$idL]);

$alt = $auftrag($l['id'], 'probe-hinweis-alt', 'Probefilm.Warten.2011.ALT.1080p.WEB-DL-GRP', null, ['status' => 'warning']);
$database->execute('UPDATE queue_item SET added_at = NOW() - INTERVAL 5 DAY WHERE id IN (?, ?)', [$idL, $alt]);
(new StilleWartung($database, $config, new Logger($database, 'Housekeeping', false)))
    ->run([], new TaskProgress($database, $database->insert('command', ['name' => 'Housekeeping', 'status' => 'started'])));
$check('Die Wartung lässt den wartenden Import stehen', $zeile($idL) !== []);
$check('Einen Hinweis ohne Ursache räumt sie weg', $zeile($alt) === []);

$befunde = $zustand();
$check('Im Zustand: auf welchem Laufwerk wie viel fehlt',
    isset($befunde['import_platz']) && str_contains($befunde['import_platz'], $ablage), implode(' | ', $befunde));

// --- RSS: ein Paket und eine Folge daraus ------------------------------------
echo "\n== Der RSS-Abruf holt ein Paket und eine Folge daraus nicht zugleich\n";

// Gruppiert wurde nach genau denselben Folgen; ein Staffelpaket und eine
// Einzelfolge daraus waren zwei Gruppen, und bis 0.8.12 kamen beide.
$database->execute('DELETE FROM indexer');
$database->insert('indexer', ['name' => 'Probeindexer', 'implementation' => 'newznab', 'priority' => 10,
    'settings' => json_encode(['url' => 'https://rss.test', 'api_key' => 'test'])]);
$database->execute("UPDATE quality_profile SET items = ?, cutoff_quality_id = 19 WHERE id = 3", [json_encode([
    ['quality_id' => 13, 'allowed' => true], ['quality_id' => 14, 'allowed' => true],
    ['quality_id' => 18, 'allowed' => true], ['quality_id' => 19, 'allowed' => true]])]);
$database->execute("UPDATE media_item SET quality_profile_id = 3 WHERE title = 'Damm'");
$gb = 1024 ** 3;

$rss = static function (array $feed) use ($database, $config): array {
    $database->execute("DELETE q FROM queue_item q JOIN media_item i ON i.id = q.item_id WHERE i.title = 'Damm'");
    $database->execute('UPDATE indexer SET last_rss_sync = NULL');
    ProbeRss::$http = new RssDoppel();
    ProbeRss::$http->feed = $feed;
    (new ProbeRss($database, $config, new Logger($database, 'RssSync', true)))
        ->run([], new TaskProgress($database, $database->insert('command', ['name' => 'RssSync', 'status' => 'started'])));

    return array_column($database->all(
        "SELECT q.title FROM queue_item q JOIN media_item i ON i.id = q.item_id WHERE i.title = 'Damm' ORDER BY q.title"), 'title');
};

$geholt = $rss([['Damm.S01.GERMAN.2160p.NF.WEBRip.x265-GRUPPE', 60 * $gb], ['Damm.S01E03.GERMAN.1080p.WEB-DL.x264-GRUPPE', 2 * $gb]]);
$check('Das bessere Paket kommt, die Folge daraus nicht',
    $geholt === ['Damm.S01.GERMAN.2160p.NF.WEBRip.x265-GRUPPE'], implode(', ', $geholt));

$geholt = $rss([['Damm.S02E04.GERMAN.1080p.WEB-DL.x264-GRUPPE', 2 * $gb], ['Damm.S02.GERMAN.1080p.WEB-DL.x264-GRUPPE', 16 * $gb]]);
$check('Bei gleicher Qualität gewinnt die größere Abdeckung',
    $geholt === ['Damm.S02.GERMAN.1080p.WEB-DL.x264-GRUPPE'], implode(', ', $geholt));

$geholt = $rss([['Damm.S02.GERMAN.1080p.WEBRip.x265-GRUPPE', 16 * $gb], ['Damm.S02E05.GERMAN.2160p.WEB-DL.x265-GRUPPE', 9 * $gb]]);
$check('Ist die Folge besser, kommt sie, und das Paket wartet',
    $geholt === ['Damm.S02E05.GERMAN.2160p.WEB-DL.x265-GRUPPE'], implode(', ', $geholt));

$geholt = $rss([['Damm.S01E06.GERMAN.1080p.WEB-DL.x264-GRUPPE', 2 * $gb], ['Damm.S02E06.GERMAN.1080p.WEB-DL.x264-GRUPPE', 2 * $gb]]);
$check('Was sich nicht überschneidet, kommt beides', count($geholt) === 2, implode(', ', $geholt));

// --- Laufwerke und Freigaben -------------------------------------------------
echo "\n== Ein vorhandenes Laufwerk zählt, eine fehlende Freigabe nicht\n";

$check('Laufwerk, Freigabe und «/» sind Wurzeln, Ordner darunter nicht',
    FileMover::istWurzel('D:\\') && FileMover::istWurzel('\\\\nas\\filme') && FileMover::istWurzel('/')
    && !FileMover::istWurzel('\\\\nas\\filme\\Mantel') && !FileMover::istWurzel('\\\\nas') && !FileMover::istWurzel('D:\\Filme'));

$zielHindernis = new ReflectionMethod(FileMover::class, 'zielHindernis');
$hin = $zielHindernis->invoke($mover, 'Q:/Filme/Probefilm (2020)');
$check('Fehlt das Laufwerk, wird es vermerkt und nicht der Zielordner',
    $hin->art === Importhindernis::ZIEL && $hin->pfad === 'Q:' && str_contains($hin->getMessage(), 'nicht erreichbar'),
    (string) $hin->pfad);
$hin = $zielHindernis->invoke($mover, '//nas-weg/filme/Probefilm (2020)');
$check('Ebenso eine fehlende Freigabe, ohne darüber hinaus zu suchen', $hin->pfad === '//nas-weg/filme', (string) $hin->pfad);
$hin = $zielHindernis->invoke($mover, '/proc/foyer-probe/Probefilm (2020)');
$check('Ist darüber etwas da, geht es um das Recht dort',
    $hin->pfad === '/proc' && str_contains($hin->getMessage(), 'darf Foyer nicht schreiben'), $hin->getMessage());
$check('Ein Laufwerk, das wieder da ist, gilt als behoben', $behoben('ziel', '/') && !$behoben('ziel', 'Q:'));

// --- Zuruecklegen ---------------------------------------------------------------
echo "\n== Zurücklegen überschreibt keine neue Datei\n";

$probe = $ablage . '/zuruecklegen';
mkdir($probe, 0o777, true);
file_put_contents($probe . '/probe-zurueck.mkv', 'neu');
file_put_contents($probe . '/probe-zurueck.mkv.foyer-ersetzt', 'alt');
$beiseite = [['alt' => $probe . '/probe-zurueck.mkv', 'beiseite' => $probe . '/probe-zurueck.mkv.foyer-ersetzt']];
$zurueck  = new ReflectionMethod(ProcessImportsTask::class, 'altdateienZurueck');
$lauf     = new HindernisImport($database, $config, new Logger($database, 'ProcessImports', true));
$zurueck->invoke($lauf, $beiseite, false);
$check('Liegt am alten Platz etwas, bleibt die alte Datei beiseite',
    file_get_contents($probe . '/probe-zurueck.mkv') === 'neu' && is_file($probe . '/probe-zurueck.mkv.foyer-ersetzt'));
$check('Und das steht als Fehler im Protokoll', $protokoll('error', 'probe-zurueck.mkv.foyer-ersetzt') === 1);
$zurueck->invoke($lauf, $beiseite, true);
$check('Ist die neue unerwünscht, nimmt die alte ihren Platz wieder ein',
    file_get_contents($probe . '/probe-zurueck.mkv') === 'alt' && !is_file($probe . '/probe-zurueck.mkv.foyer-ersetzt'));

// --- Erst am Ziel gemessen ------------------------------------------------------
echo "\n== Liest ffprobe die Datei erst am Ziel, zählt die Messung auch dort\n";

// Im Ablageordner liest ffprobe nichts (etwa weil der Client die Datei noch
// offen haelt), am Ziel schon. Der Name verspricht 2160p, die Datei hat 1080p:
// eine vorhandene 2160p-Fassung darf sie nicht verdraengen.
$hueller = $ablage . '-ffprobe.sh';
$gefragt = $ablage . '-ffprobe.log';
file_put_contents($hueller, "#!/bin/sh\nfor a in \"\$@\"; do last=\"\$a\"; done\necho \"\$last\" >> $gefragt\n"
    . "case \"\$last\" in $ablage/*) exit 1;; esac\nexec /usr/bin/ffprobe \"\$@\"\n");
@unlink($gefragt);
chmod($hueller, 0o755);
$ffprobeVorher = (string) $config->setting('ffprobe_path', '');
$config->saveSetting('ffprobe_path', $hueller);

$n = $film('Probefilm Messung', 2009);
$database->execute('UPDATE media_item SET quality_profile_id = 3 WHERE id = ?', [$n['id']]);
@mkdir($n['ordner'], 0o777, true);
$altN = 'Probefilm Messung (2009) [WEBRip-2160p].mkv';
file_put_contents($n['ordner'] . '/' . $altN, 'alte Fassung');
$altIdN = $database->insert('media_file', ['item_id' => $n['id'], 'relative_path' => $altN, 'size' => 12,
    'quality_id' => 18, 'quality_revision' => 1, 'scene_name' => 'Probefilm.Messung.2009.2160p.WEBRip.x265-ALT',
    'media_source' => 'name']);
$database->insert('unit_file', ['unit_id' => $n['einheit'], 'file_id' => $altIdN]);

$quelleN = $download('Probefilm.Messung.2009.2160p.WEB-DL.x265-GRP');
$idN     = $auftrag($n['id'], 'probe-messung', 'Probefilm.Messung.2009.2160p.WEB-DL.x265-GRP', $quelleN, ['quality_id' => 19]);
$database->insert('queue_unit', ['queue_id' => $idN, 'unit_id' => $n['einheit']]);
$importieren();
$config->saveSetting('ffprobe_path', $ffprobeVorher);
$z = $zeile($idN);

$befragt = file($gefragt, FILE_IGNORE_NEW_LINES) ?: [];
$check('ffprobe kam im Ablageordner nicht durch, am Ziel schon',
    count(array_filter($befragt, static fn (string $p): bool => str_starts_with($p, $quelleN . '/'))) === 1
    && count(array_filter($befragt, static fn (string $p): bool => str_starts_with($p, $n['ordner'] . '/'))) === 1,
    implode(' | ', $befragt));
$check('Übersprungen, die vorhandene Fassung ist besser',
    $z['status'] === 'imported' && str_starts_with((string) $z['status_message'], 'Übersprungen'),
    $z['status'] . ': ' . $z['status_message']);
$check('Die alte Datei liegt unverändert unter ihrem Namen',
    @file_get_contents($n['ordner'] . '/' . $altN) === 'alte Fassung');
$check('Nichts liegt beiseite, nichts Neues im Ordner',
    array_map('basename', glob($n['ordner'] . '/*') ?: []) === [$altN],
    implode(', ', array_map('basename', glob($n['ordner'] . '/*') ?: [])));
$check('Verbucht bleibt nur die alte Zeile',
    array_map('intval', array_column($database->all('SELECT id FROM media_file WHERE item_id = ?', [$n['id']]), 'id')) === [$altIdN]);
$check('Die neue liegt im Papierkorb', glob($korb . '/*/Probefilm.Messung.2009.2160p.WEB-DL.x265-GRP.mkv') !== []);
$check('Und das Protokoll nennt die gemessene Auflösung', $protokoll('info', 'laut Datei nur 1080p') === 1);

// Ohne Fassung, die sie verdraengen koennte, wird sie uebernommen, und der
// Name folgt der Messung statt dem Releasenamen.
$config->saveSetting('ffprobe_path', $hueller);
$u = $film('Probefilm Umbenannt', 2002);
$database->execute('UPDATE media_item SET quality_profile_id = 2 WHERE id = ?', [$u['id']]);
$quelleU = $download('Probefilm.Umbenannt.2002.720p.WEB-DL-GRP');
$idU     = $auftrag($u['id'], 'probe-umbenannt', 'Probefilm.Umbenannt.2002.720p.WEB-DL-GRP', $quelleU, ['quality_id' => 10]);
$database->insert('queue_unit', ['queue_id' => $idU, 'unit_id' => $u['einheit']]);
$importieren();
$config->saveSetting('ffprobe_path', $ffprobeVorher);
$befragt = file($gefragt, FILE_IGNORE_NEW_LINES) ?: [];
$check('Auch hier las ffprobe erst am Ziel',
    count(array_filter($befragt, static fn (string $p): bool => str_starts_with($p, $u['ordner'] . '/'))) === 1,
    implode(' | ', $befragt));
$dateiU = $database->one('SELECT relative_path, quality_id FROM media_file WHERE item_id = ?', [$u['id']]) ?? [];
$check('Übernommen, als 1080p verbucht', $zeile($idU)['status'] === 'imported' && (int) ($dateiU['quality_id'] ?? 0) === 14,
    $zeile($idU)['status'] . ' ' . json_encode($dateiU));
$check('Und unter dem Namen, den die Messung ergibt',
    ($dateiU['relative_path'] ?? '') === 'Probefilm Umbenannt (2002) [WEBDL-1080p].mkv'
    && array_map('basename', glob($u['ordner'] . '/*') ?: []) === ['Probefilm Umbenannt (2002) [WEBDL-1080p].mkv'],
    implode(', ', array_map('basename', glob($u['ordner'] . '/*') ?: [])));

// --- Der Zustand, wenn ein Hindernis anders endet -------------------------------
echo "\n== Endet ein Umgebungshindernis anders, wird der Zustand neu geprüft\n";

$quelleP = $download('Probefilm.Ende.2007.1080p.WEB-DL-GRP');
$idP     = $auftrag(null, 'probe-ende', 'Probefilm.Ende.2007.1080p.WEB-DL-GRP', $quelleP,
    ['hindernis' => 'ziel', 'hindernis_pfad' => '/tmp/foyer-ziel-weg', 'versuche' => 3]);
$database->execute("DELETE FROM command WHERE name = 'CheckHealth'");
$importieren();
$check('Der gelöschte Eintrag ist erledigt', $zeile($idP)['status'] === 'imported');
$check('Und die Zustandsprüfung ist angestoßen', $eingereiht('CheckHealth') === 1);

// --- Entpacken: nicht endlos ----------------------------------------------------
echo "\n== Das Entpacken wird nicht endlos neu angestoßen\n";

$q       = $film('Probefilm Endlos', 2006);
$quelleQ = $ablage . '/Probefilm.Endlos.2006.1080p.WEB-DL-GRP';
mkdir($quelleQ, 0o777, true);
$idQ = $auftrag($q['id'], 'probe-endlos', 'Probefilm.Endlos.2006.1080p.WEB-DL-GRP', $quelleQ, [
    'status' => 'warning', 'hindernis' => 'entpackplatz', 'hindernis_pfad' => $ablage, 'versuche' => 6,
]);
$database->insert('queue_unit', ['queue_id' => $idQ, 'unit_id' => $q['einheit']]);
$faellig($idQ);
$database->execute("DELETE FROM command WHERE name = 'SearchWanted'");
$lauf = $abgleichen(static fn (FakeUsenetHttp $c) => $c->reportSpaceFailure('probe-endlos', 'Probefilm.Endlos.2006.1080p.WEB-DL-GRP', 3_000_000, $quelleQ));
$z = $zeile($idQ);
$check('Nach sechs Anläufen trotz Platz: aufgegeben', $z['status'] === 'failed'
    && str_contains((string) $z['status_message'], 'wiederholt am Platz'), $z['status'] . ': ' . $z['status_message']);
$check('Kein siebter Anstoß beim Client', $lauf->fake->retried === [], implode(',', $lauf->fake->retried));
$check('Nicht gesperrt und kein sofortiger Ersatz, der ins selbe Hindernis liefe',
    (int) $database->scalar("SELECT COUNT(*) FROM blocklist WHERE source_title LIKE 'Probefilm.Endlos%'") === 0
    && (int) $database->scalar("SELECT COUNT(*) FROM command WHERE name = 'SearchWanted' AND status = 'queued'
        AND JSON_VALUE(body, '$.item_id') = ?", [$q['id']]) === 0);
$check('Das Protokoll nennt den Verdacht', $protokoll('error', 'InterDir') === 1);

// --- Die Stillstandsuhr -----------------------------------------------------------
echo "\n== Die Stillstandsuhr beginnt neu, wenn ein Auftrag wieder lädt\n";

$r   = $film('Probefilm Uhr', 2005);
$idR = $auftrag($r['id'], 'probe-uhr', 'Probefilm.Uhr.2005.1080p.WEB-DL-GRP', null, [
    'status' => 'queued', 'size_left' => 1_000_000, 'fortschritt_am' => date('Y-m-d H:i:s', time() - 5 * 86400),
]);
$abgleichen(static fn (FakeUsenetHttp $c) => $c->reportDownloading('probe-uhr', 'Probefilm.Uhr.2005.1080p.WEB-DL-GRP', 3_000_000, 1_000_000));
$z = $zeile($idR);
$check('Kein «seit Tagen kein Fortschritt» gleich beim ersten Laden', $z['status'] === 'downloading',
    $z['status'] . ': ' . $z['status_message']);
$check('Die Uhr steht auf jetzt',
    (int) $database->scalar('SELECT TIMESTAMPDIFF(SECOND, fortschritt_am, NOW()) FROM queue_item WHERE id = ?', [$idR]) < 120);

// --- Viele Auftraege an derselben Stelle -------------------------------------------
echo "\n== Viele wartende Aufträge an derselben Stelle\n";

$wartend = [];

foreach (['A', 'B'] as $buchstabe) {
    $s = $film('Probefilm Freigabe ' . $buchstabe, 2004);
    $wartend[] = $auftrag($s['id'], 'probe-freigabe-' . $buchstabe, "Probefilm.Freigabe.$buchstabe.2004.1080p.WEB-DL-GRP",
        $ablage . '/x', ['status' => 'warning', 'hindernis' => 'ziel', 'hindernis_pfad' => '/tmp/foyer-freigabe-weg']);
}

$database->execute('UPDATE queue_item SET import_versuch_am = NOW() - INTERVAL 40 MINUTE, wieder_ab = NOW() - INTERVAL 1 MINUTE
    WHERE id IN (?, ?)', $wartend);
$abgleichen(static fn (FakeUsenetHttp $c) => null);
$check('Nach einer halben Stunde genügt ein Blick alle fünf Minuten',
    (int) $database->scalar('SELECT MIN(TIMESTAMPDIFF(SECOND, NOW(), wieder_ab)) FROM queue_item WHERE id IN (?, ?)', $wartend) > 240);
$database->execute('UPDATE queue_item SET import_versuch_am = NOW() - INTERVAL 5 MINUTE, wieder_ab = NOW() - INTERVAL 1 MINUTE
    WHERE id IN (?, ?)', $wartend);
$abgleichen(static fn (FakeUsenetHttp $c) => null);
$check('Davor jede Minute',
    (int) $database->scalar('SELECT MAX(TIMESTAMPDIFF(SECOND, NOW(), wieder_ab)) FROM queue_item WHERE id IN (?, ?)', $wartend) <= 0);

// --- Eine alte Nummer beim Client -----------------------------------------------
echo "\n== NZBGet vergibt eine Nummer neu, die ein alter Auftrag noch trägt\n";

$database->execute('UPDATE download_client SET enabled = 0 WHERE id = ?', [$klient]);
$database->execute('UPDATE download_client SET enabled = 1 WHERE id = ?', [$nzbget]);

$t       = $film('Probefilm Altnummer', 2003);
$leerT   = $ablage . '/Probefilm.Altnummer.2003.1080p.WEB-DL-GRP.#2';
mkdir($leerT, 0o777, true);
$quelleT = $download('Probefilm.Altnummer.2003.1080p.WEB-DL-GRP');
$altT    = $auftrag(null, '702', 'Ein.anderer.Film.2001.1080p.WEB-DL-ALT', null,
    ['status' => 'imported', 'download_client_id' => $nzbget]);
$idT     = $auftrag($t['id'], '701', 'Probefilm.Altnummer.2003.1080p.WEB-DL-GRP', null,
    ['status' => 'downloading', 'download_client_id' => $nzbget]);

$doppel = new NzbgetDoppel();
$doppel->verlauf = [
    ['NZBID' => 701, 'Name' => 'Probefilm.Altnummer.2003.1080p.WEB-DL-GRP', 'Status' => 'DELETED/DUPE',
        'FileSizeMB' => 3, 'DestDir' => $leerT],
    ['NZBID' => 702, 'Name' => 'Probefilm.Altnummer.2003.1080p.WEB-DL-GRP', 'Status' => 'SUCCESS/ALL',
        'FileSizeMB' => 3, 'DestDir' => $quelleT],
];
$lauf = new NzbgetAbgleich($database, $config, new Logger($database, 'CheckDownloads', true));
$lauf->doppel = $doppel;
$lauf->run([], new TaskProgress($database, $database->insert('command', ['name' => 'CheckDownloads', 'status' => 'started'])));

$check('Der alte Auftrag gibt die Nummer frei und bleibt erledigt',
    $zeile($altT)['download_id'] === 'erledigt-' . $altT && $zeile($altT)['status'] === 'imported',
    $zeile($altT)['download_id']);
$check('Der neue übernimmt den fertigen Zwilling',
    $zeile($idT)['download_id'] === '702' && $zeile($idT)['status'] === 'completed' && $zeile($idT)['output_path'] === $quelleT,
    $zeile($idT)['download_id'] . ' ' . $zeile($idT)['status'] . ' ' . $zeile($idT)['output_path']);

$database->execute('UPDATE download_client SET enabled = 0 WHERE id = ?', [$nzbget]);
$database->execute('UPDATE download_client SET enabled = 1 WHERE id = ?', [$klient]);

// --- Ein Download, der nicht vorankommt ---------------------------------------
echo "\n== Ein Download ohne Fortschritt\n";

$database->execute("UPDATE queue_item SET status = 'imported' WHERE status <> 'imported'");
$m   = $film('Probefilm Stillstand', 2010);
$auftrag($m['id'], 'probe-still', 'Probefilm.Stillstand.2010.1080p.WEB-DL-GRP', null, [
    'status' => 'downloading', 'size_left' => 1_000_000, 'fortschritt_am' => date('Y-m-d H:i:s', time() - 3 * 3600),
]);
$befunde = $zustand();
$check('Nach zwei Stunden ohne Fortschritt steht es im Zustand',
    isset($befunde['queue']) && str_contains($befunde['queue'], 'zwei Stunden'), implode(' | ', $befunde));

// --- Aufraeumen ---------------------------------------------------------------
exec('rm -rf ' . escapeshellarg($ablage) . ' ' . escapeshellarg($ablage . '-ffprobe.sh') . ' '
    . escapeshellarg($ablage . '-ffprobe.log') . ' ' . escapeshellarg($korb)
    . ' /tmp/foyer-ziel-weg /tmp/foyer-ablage-weg');

printf("\n%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);
exit($gescheitert > 0 ? 1 : 0);
