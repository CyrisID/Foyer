<?php

declare(strict_types=1);

/**
 * Leistung: die Stellen, an denen die Zahl der Abfragen mit dem Bestand wächst.
 *
 * Gemessen wird nicht die Zeit — die schwankt je nach Maschine und sagt beim
 * nächsten Lauf etwas anderes. Gemessen wird die Zahl der Datenbankabfragen.
 * Sie ist reproduzierbar, und sie ist es, die aus einer schnellen Seite bei
 * zehn Einträgen eine langsame bei tausend macht.
 *
 * Aufruf: php tests/leistung_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/doubles/NewznabRss.php';
require __DIR__ . '/doubles/NurGetHttp.php';
require __DIR__ . '/doubles/Vorlage.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpResponse;
use App\Indexer\ReleaseSuche;

$bestanden = 0;
$gescheitert = 0;

function pruefe(string $was, mixed $ist, mixed $soll, string $hinweis = ''): void
{
    global $bestanden, $gescheitert;

    if ($ist === $soll) {
        printf("  %-54s ok%s\n", $was, $hinweis === '' ? '' : "  ($hinweis)");
        $bestanden++;

        return;
    }

    printf("  %-54s FEHLGESCHLAGEN (erwartet %s, war %s)\n", $was,
        var_export($soll, true), var_export($ist, true));
    $gescheitert++;
}

$root     = dirname(__DIR__);
$settings = require $root . '/config/config.php';
date_default_timezone_set('Europe/Berlin');

$database = new Database($settings['db']);
$config   = new Config($database, $root . '/config/config.php');

/** Zählt die Abfragen, die eine Aktion auslöst. */
$abfragen = static function (callable $tun) use ($database): int {
    $vorher = (int) $database->one("SHOW SESSION STATUS LIKE 'Questions'")['Value'];
    $tun();
    $nachher = (int) $database->one("SHOW SESSION STATUS LIKE 'Questions'")['Value'];

    // Die beiden Statusabfragen selbst zählen nicht mit.
    return $nachher - $vorher - 1;
};

// --- 1  Freie Indexersuche --------------------------------------------------

echo "\n== 1  Die Zahl der Abfragen darf nicht an den Treffern hängen\n";

/** Ein Indexer, der beliebig viele Treffer liefert. */
final class VieleTreffer extends \App\Testing\NurGetHttp
{
    public function __construct(private readonly int $anzahl)
    {
    }

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        $items = '';

        for ($i = 0; $i < $this->anzahl; $i++) {
            $items .= \App\Testing\NewznabRss::eintrag(sprintf('Irgendein.Film.Nr%02d.2024.German.1080p.BluRay.x264-GRP', $i),
                'g' . $i, 'https://x.test/' . $i, 8_000_000_000, [], '-10 days');
        }

        return \App\Testing\NewznabRss::feed($items);
    }
}

$database->execute('DELETE FROM indexer');
$database->insert('indexer', [
    'name' => 'Messindexer', 'implementation' => 'newznab', 'priority' => 10,
    'settings' => json_encode(['url' => 'https://x.test', 'api_key' => 'a']),
]);

$suchen = static function (int $anzahl) use ($database, $config, $abfragen): int {
    $suche = new ReleaseSuche($database, $config, new VieleTreffer($anzahl));

    return $abfragen(static fn () => $suche->frei('Film', null));
};

// Einmal vorweg: die caps holt der Client je Indexer nur einmal, danach
// liegen sie im Zwischenspeicher. Gemessen wird, was jede Suche kostet.
$suchen(1);

$beiFuenf   = $suchen(5);
$beiSechzig = $suchen(60);

// Der Kern: die Kurve muss flach sein. Vor 0.35 kostete jeder Treffer drei
// eigene Abfragen — bei sechzig Treffern 182 statt 4.
pruefe('Fünf Treffer kosten wenige Abfragen', $beiFuenf <= 6, true, "$beiFuenf Abfragen");
pruefe('Sechzig Treffer kosten nicht mehr', $beiSechzig <= 6, true, "$beiSechzig Abfragen");
pruefe('Und zwar genauso viele wie fünf', $beiSechzig, $beiFuenf);

// --- 2  Die Zählung des Fehlbestands ----------------------------------------

echo "\n== 2  Der Fehlbestand wird gedeckelt gezählt\n";

$controller = new ReflectionClass(\App\Web\Controller\LibraryController::class);

pruefe('Es gibt eine Zählgrenze',
    $controller->getConstant('ZAEHLGRENZE') > 0, true,
    (string) $controller->getConstant('ZAEHLGRENZE'));

// Die Bedingung steht an einer Stelle, nicht in jedem Controller neu.
pruefe('Die Bedingung ist eine Konstante',
    is_string($controller->getConstant('FEHLT')), true);

$dashboard = file_get_contents($root . '/src/Web/Controller/DashboardController.php');
pruefe('Die Übersicht benutzt dieselbe Bedingung',
    str_contains((string) $dashboard, 'LibraryController::FEHLT'), true);
pruefe('Und dieselbe Grenze',
    str_contains((string) $dashboard, 'LibraryController::ZAEHLGRENZE'), true);

// --- 2b Die Aufwertungsbedingung steht an einer Stelle ---------------------

echo "\n== 2b Ansicht und Aufwertungssuche rechnen gleich\n";

// Zwei Fassungen derselben Rechnung laufen frueher oder spaeter auseinander,
// und dann zeigt die Seite etwas anderes an, als der Lauf tut — der
// aergerlichste Fehler ueberhaupt, weil niemand ihn bemerkt, bis er jemanden
// in die Irre gefuehrt hat.
$aufwertung = file_get_contents($root . '/src/Task/Handler/SearchUpgradesTask.php');

pruefe('Die Suche nimmt die gemeinsame Bedingung',
    str_contains((string) $aufwertung, 'Aufwertung::NOETIG'), true);
pruefe('Und die Ansicht ebenfalls',
    str_contains((string) file_get_contents($root . '/src/Web/Controller/LibraryController.php'),
        'Aufwertung::NOETIG'), true);
pruefe('Die Bedingung steht nur einmal im Quelltext',
    substr_count((string) file_get_contents($root . '/src/Domain/Aufwertung.php'),
        'upgrade_wanted = 1'), 1);

// Und die Zahl der Abfragen darf nicht am Bestand haengen: die Ansicht holt
// eine Seite, nicht die ganze Bibliothek.
$seite = $abfragen(static function () use ($database): void {
    $bedingung = \App\Web\Controller\LibraryController::UNTER_WUNSCH;
    $database->scalar("SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id
                        WHERE $bedingung");
    $database->all("SELECT u.id FROM media_unit u JOIN media_item i ON i.id = u.item_id
                     WHERE $bedingung LIMIT 100");
});

pruefe('Die Ansicht kommt mit zwei Abfragen aus', $seite <= 2, true, "$seite Abfragen");

// --- 3  Statistiken --------------------------------------------------------

echo "\n== 3  Das Aufräumen frischt die Tabellenstatistiken auf\n";

// Ohne sie plant der Optimierer nach veralteten Zahlen. Gemessen: dieselbe
// Abfrage für «In Bearbeitung» brauchte 96 ms statt 0,8, weil er die falsche
// Tabelle zuerst griff und am Ende alles sortieren musste.
$wartung = (string) file_get_contents($root . '/src/Task/Handler/HousekeepingTask.php');

pruefe('ANALYZE steht im Aufräumen', str_contains($wartung, 'ANALYZE TABLE'), true);

foreach (['media_item', 'media_unit', 'media_file', 'unit_file'] as $tabelle) {
    pruefe("Und deckt $tabelle ab", str_contains($wartung, "'$tabelle'"), true);
}

// --- 4  Das Protokoll ------------------------------------------------------

echo "\n== 3b Der Kalender gibt nicht den ganzen Bestand mit\n";

// Eine Zelle zeigt immer nur einen Eintrag und blättert. Alles darüber wandert
// als Ballast in den Browser: gemessen ergaben dreitausend Folgen im Fenster
// eine Seite von dreihundert Kilobyte, von der neunzig Prozent nie zu sehen
// waren. Nach der Grenze sind es neunundvierzig.
$controllerK = new ReflectionClass(\App\Web\Controller\LibraryController::class);

pruefe('Es gibt eine Obergrenze je Tag',
    $controllerK->getConstant('PRO_TAG') > 0, true,
    (string) $controllerK->getConstant('PRO_TAG'));

$kalender = (string) file_get_contents($root . '/src/Web/Controller/LibraryController.php');

// Ohne Grenze in der Abfrage selbst könnte ein einziger Tag mit tausenden
// Folgen den Speicher füllen, bevor die Kürzung überhaupt greift.
pruefe('Und eine in der Abfrage',
    preg_match('/LIMIT \d+\x27,\s*$/m', $kalender) === 1
        || preg_match('/LIMIT [1-9]\d{2,}/', $kalender) === 1, true);
// Stumm kürzen wäre schlimmer als ein kleiner Hinweis.
pruefe('Gekürztes wird ausgewiesen', str_contains($kalender, "'mehr'"), true);

// Titel kommen von TMDB und Plex und landen in Zeichenketten, die als HTML
// gesetzt werden. Die Quelle ist keine Bürgschaft.
$vorlage = \App\Testing\Vorlage::lesen($root . '/templates/calendar.twig');
pruefe('Fremdtext im Kalender wird maskiert',
    str_contains($vorlage, 'sicher(e.titel)'), true);

echo "\n== 3c Zu jeder Handyvorlage gibt es die Seite, die sie meint\n";

// render() haengt zur Laufzeit «handy/» davor. Eine Vorlage, deren Name zu
// keiner Schreibtischfassung passt, wuerde deshalb nie gezogen — und niemand
// merkte es, weil die Seite ja weiterhin erscheint, nur eben in der falschen
// Ordnung.
$handyOrdner = $root . '/templates/handy';
$verwaist    = [];

foreach (glob($handyOrdner . '/*.twig') ?: [] as $datei) {
    $name = basename($datei);

    // Bausteine und das eigene Grundgeruest haben keine Entsprechung.
    if (in_array($name, ['base.twig', '_kachel.twig', 'mehr.twig'], true)) {
        continue;
    }

    if (!is_file($root . '/templates/' . $name)) {
        $verwaist[] = $name;
    }
}

pruefe('Keine Handyvorlage ohne Gegenstück', $verwaist, []);

// Und umgekehrt: die Wahl greift nur, wenn der Loader sie kennt.
pruefe('Die Wahl läuft über den Loader',
    str_contains((string) file_get_contents($root . '/src/Web/Controller/AbstractController.php'),
        "getLoader()->exists('handy/'"), true);

echo "\n== 3d Bilder nehmen die kurze Bahn\n";

// Eine Posteransicht erzeugt eine Anfrage je Bild — bei sechzig Titeln
// sechzig Stueck. Jede startete das ganze Programm samt Twig-Umgebung, die
// ein Bild gar nicht braucht: gemessen 7,6 Millisekunden, davon 4,3 fuer Twig.
$einstieg = (string) file_get_contents($root . '/public/index.php');

pruefe('Der Einstieg fängt Bilder früh ab',
    str_contains($einstieg, "PHP_URL_PATH) === \$urlBase . '/plex-bild'"), true);

// Die kurze Bahn spart Vorlagen, nicht den Zugangsschutz.
pruefe('Angemeldet sein muss man trotzdem',
    str_contains($einstieg, "(new Auth(\$database))->isLoggedIn()"), true);

// Und sie darf nicht zum Umweg auf beliebige Adressen werden.
$stelle = substr($einstieg, strpos($einstieg, "/plex-bild'"), 1400);
// Beide Wege muessen dasselbe Muster benutzen — sonst laesst die kurze Bahn
// durch, was der Controller abweist. «..» kam einmal durch: der Pfad landet in
// einer Adresse an den Plex-Server, samt Merkmal.
$steuer = (string) file_get_contents($root . '/src/Web/Controller/PlexController.php');

// Seit 0.8.11 steht die Pruefung an einer Stelle (App\Plex\PlexBild), und
// beide Wege rufen sie auf.
pruefe('Der Pfad wird genauso geprüft wie im Controller',
    str_contains($stelle, 'PlexBild::pruefe(') && str_contains($steuer, 'PlexBild::pruefe('), true);
pruefe('Und «..» ist ausgeschlossen',
    [\App\Plex\PlexBild::pruefe('s:/../x'), \App\Plex\PlexBild::pruefe('s:/library/metadata/1/thumb/../../x')],
    [null, null]);

// Vor dem Twig-Aufbau, sonst spart sie nichts.
pruefe('Sie greift vor der Twig-Umgebung',
    strpos($einstieg, "'/plex-bild'") < strpos($einstieg, 'new Environment('), true);

echo "\n== 4  Geplante Läufe verstopfen das Protokoll nicht\n";

$worker = (string) file_get_contents($root . '/bin/worker.php');

pruefe('Der Worker unterscheidet die Herkunft',
    str_contains($worker, "'scheduled'"), true);
pruefe('Und meldet geplante Läufe als debug',
    preg_match('/vonHand \? \$logger->info.*: \$logger->debug/s', $worker) === 1, true);

echo "\n== 5  Leerläufe werden nicht eingereiht\n";

// Importieren, Zurückgehaltenes freigeben und die Merkliste meldeten produktiv
// in 20.195 von 20.195 Läufen «nichts zu tun» — 95 Prozent aller Zeilen in
// command, jede mit sechs Schreibvorgängen. Der Zeitplaner fragt die Aufgabe
// jetzt vorher.
$plan  = new \App\Task\Scheduler($database, new \App\Task\CommandQueue($database), array_keys(\App\Task\Registry::TASKS));
$fällig = static function () use ($database, $plan): array {
    $database->execute('DELETE FROM command');
    $database->execute("UPDATE scheduled_task SET last_run = NOW() - INTERVAL 2 DAY
                         WHERE name IN ('ProcessImports', 'ReleasePending', 'PlexWatchlist', 'CheckDownloads')");
    $plan->queueDueTasks();

    return array_column($database->all('SELECT name FROM command ORDER BY name'), 'name');
};

$database->execute("DELETE FROM queue_item WHERE status = 'completed'");
$database->execute('DELETE FROM pending_release');
$eingereiht = $fällig();

pruefe('Ohne fertigen Download kein Importlauf', in_array('ProcessImports', $eingereiht, true), false);
pruefe('Ohne fälliges Release kein Freigabelauf', in_array('ReleasePending', $eingereiht, true), false);
pruefe('Ohne eingeschaltete Merkliste kein Abruf', in_array('PlexWatchlist', $eingereiht, true), false);
pruefe('Der Abgleich der Downloads läuft trotzdem', in_array('CheckDownloads', $eingereiht, true), true);
pruefe('Der Zeitpunkt wird auch beim Überspringen vermerkt',
    (int) $database->scalar("SELECT COUNT(*) FROM scheduled_task WHERE name = 'ProcessImports'
                              AND last_run > NOW() - INTERVAL 1 MINUTE"), 1);

$film = (int) $database->scalar("SELECT id FROM media_item WHERE media_type = 'movie' ORDER BY id LIMIT 1");
$probeClient = $database->insert('download_client', ['name' => 'Probe aus', 'implementation' => 'nzbget',
    'enabled' => 0, 'priority' => 9, 'settings' => '{}']);
$database->insert('queue_item', ['item_id' => $film, 'download_client_id' => $probeClient,
    'download_id' => 'probe-fertig', 'title' => 'Probe.Fertig', 'status' => 'completed', 'quality_id' => 0]);
$database->insert('pending_release', ['item_id' => $film, 'title' => 'Probe.Wartet', 'reason' => 'delay',
    'release_data' => '{}', 'release_at' => date('Y-m-d H:i:s', time() - 60)]);
$eingereiht = $fällig();

pruefe('Mit fertigem Download läuft der Import', in_array('ProcessImports', $eingereiht, true), true);
pruefe('Mit fälligem Release die Freigabe', in_array('ReleasePending', $eingereiht, true), true);

$database->execute("DELETE FROM queue_item WHERE download_id = 'probe-fertig'");
$database->execute("DELETE FROM pending_release WHERE title = 'Probe.Wartet'");
$database->execute('DELETE FROM command');

// Der Downloadabgleich ruht im Leerlauf nicht ganz, er schaut nur seltener:
// bis 0.8.29 jede Minute, rund 1.440 Auftraege am Tag ohne Befund.
$abgleich = static function (string $vor) use ($database, $plan): bool {
    $database->execute('DELETE FROM command');
    $database->execute("UPDATE scheduled_task SET last_run = NOW() - INTERVAL $vor WHERE name = 'CheckDownloads'");
    $plan->queueDueTasks();

    return (int) $database->scalar("SELECT COUNT(*) FROM command WHERE name = 'CheckDownloads'") === 1;
};
$database->execute("DELETE FROM queue_item WHERE status <> 'imported'");

pruefe('Im Leerlauf kein Abgleich nach drei Minuten', $abgleich('3 MINUTE'), false);
pruefe('Und der letzte Lauf bleibt stehen',
    (int) $database->scalar("SELECT COUNT(*) FROM scheduled_task WHERE name = 'CheckDownloads'
                              AND last_run < NOW() - INTERVAL 2 MINUTE"), 1);
pruefe('Nach zehn Minuten schon', $abgleich('11 MINUTE'), true);

$database->insert('queue_item', ['item_id' => $film, 'download_client_id' => $probeClient,
    'download_id' => 'probe-laedt', 'title' => 'Probe.Laedt', 'status' => 'downloading', 'quality_id' => 0]);
pruefe('Mit offenem Download wieder jede Minute', $abgleich('2 MINUTE'), true);
$database->execute("DELETE FROM queue_item WHERE download_id = 'probe-laedt'");
$database->execute('DELETE FROM download_client WHERE id = ?', [$probeClient]);
$database->execute('DELETE FROM command');

// Den Zustand des Clients merkt sich der Abgleich; die Warteschlange fragt
// nicht mehr selbst. Geschrieben wird nur ein Wechsel.
\App\Task\Handler\CheckDownloadsTask::zustandSpeichern($config, 77, true, 'Von Hand angehalten');
$gemerkt = json_decode((string) $config->setting('client_zustand_77'), true);
pruefe('Der Zustand des Clients wird gemerkt', [$gemerkt['pausiert'] ?? null, $gemerkt['grund'] ?? null],
    [true, 'Von Hand angehalten']);
\App\Task\Handler\CheckDownloadsTask::zustandSpeichern($config, 77, false, 'Von Hand angehalten');
pruefe('Läuft er wieder, ist auch der Grund weg',
    json_decode((string) $database->scalar("SELECT value FROM config WHERE name = 'client_zustand_77'"), true),
    ['pausiert' => false, 'grund' => '']);
$database->execute("DELETE FROM config WHERE name = 'client_zustand_77'");
$controller = (string) file_get_contents($root . '/src/Web/Controller/QueueController.php');
pruefe('Die Warteschlange fragt den Client nicht mehr selbst',
    preg_match('/function stillstand\(\).*?->zustand\(\)/s', substr($controller, 0, (int) strpos($controller, 'function clientFortsetzen'))), 0);

// --- 6  Medienangaben nur für die gezeigte Staffel --------------------------
//
// Bei einer langen Serie holte die Detailseite Hunderte Kilobyte JSON und
// packte alle Folgen aus; gezeigt werden die einer Staffel, am Telefon gar
// keine.
echo "\n== 6  Die Detailseite liest Medienangaben nur für die gezeigte Staffel\n";

$profil = (int) $database->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');
$probe  = $database->insert('media_item', ['media_type' => 'series', 'title' => 'Staffelprobe',
    'sort_title' => 'staffelprobe', 'clean_title' => 'staffelprobe', 'quality_profile_id' => $profil,
    'monitored' => 1]);

foreach ([1, 2] as $nummer) {
    $gruppe  = $database->insert('media_group', ['item_id' => $probe, 'number' => $nummer, 'monitored' => 1]);
    $einheit = $database->insert('media_unit', ['item_id' => $probe, 'group_id' => $gruppe, 'number' => 1,
        'monitored' => 1, 'air_date' => '2020-01-01']);
    $datei   = $database->insert('media_file', ['item_id' => $probe, 'relative_path' => "S$nummer/e1.mkv",
        'size' => 1, 'quality_id' => 1, 'media_info' => json_encode(['breite' => 1920, 'hoehe' => 1080,
        'codec' => 'h264'])]);
    $database->insert('unit_file', ['unit_id' => $einheit, 'file_id' => $datei]);
}

$bibliothek = new \App\Web\Controller\LibraryController($database, $config,
    static fn (): never => throw new \LogicException('Hier wird nichts angezeigt.'),
    new \App\Web\Auth($database), new \App\Web\Csrf(), new \App\Task\CommandQueue($database), '');
$einheiten  = new ReflectionMethod($bibliothek, 'unitsWithState');
$medien     = static fn (?int $staffel): array => array_map(
    static fn (array $z): string => $z['season'] . ':' . ($z['medien'] === null ? 'ohne' : 'mit'),
    $einheiten->invoke($bibliothek, $probe, $staffel)
);

pruefe('Nur die gezeigte Staffel bekommt sie', $medien(2), ['1:ohne', '2:mit']);
pruefe('Am Telefon keine', $medien(null), ['1:ohne', '2:ohne']);
pruefe('Die Folgen selbst bleiben vollständig', count($einheiten->invoke($bibliothek, $probe, 1)), 2);

$database->execute('DELETE FROM media_file WHERE item_id = ?', [$probe]);
$database->execute('DELETE FROM media_item WHERE id = ?', [$probe]);

// --- 7  Twig und Controller erst bei Bedarf ----------------------------------
echo "\n== 7  Twig und Controller entstehen erst bei Bedarf\n";

$erzeugt = 0;
$huelle  = new \App\Web\BeiBedarf(static function () use (&$erzeugt): object {
    $erzeugt++;

    return new ArrayObject([1, 2, 3]);
});

pruefe('Vor dem ersten Aufruf entsteht nichts', $erzeugt, 0);
pruefe('Als Routenziel aufrufbar', is_callable([$huelle, 'count']), true);
pruefe('Der Aufruf geht durch', $huelle->count(), 3);
$huelle->count();
pruefe('Und das Ziel entsteht nur einmal', $erzeugt, 1);

$einstieg = (string) file_get_contents($root . '/public/index.php');
pruefe('Der Front-Controller legt die Controller so an',
    str_contains($einstieg, 'new \\App\\Web\\BeiBedarf('), true);
pruefe('Und Twig erst, wenn eine Seite gerendert wird',
    preg_match('/\$twig = static function \(\) use/', $einstieg) === 1, true);

// --- 8  Altlasten aus dem Schema ------------------------------------------------
//
// Tabellen, die nie jemand las oder schrieb, an denen aber Fremdschlüssel auf
// media_item, media_unit und app_user hingen, dazu zwei leere Spalten und ein
// Index, den der Primärschlüssel schon abdeckt (Migration 036).
echo "\n== 8  Altlasten sind aus dem Schema verschwunden\n";

$gibt = static fn (string $sql, array $werte): int => (int) $database->scalar($sql, $werte);

pruefe('Keine der fünf Alttabellen',
    $gibt("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME IN ('tag', 'item_tag', 'issue', 'issue_comment', 'notification')", []), 0);
pruefe('Keine Schlagwortspalte am Verzögerungsprofil',
    $gibt('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['delay_profile', 'tag_id']), 0);
pruefe('Kein vorgeschriebener Client am Indexer',
    $gibt('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['indexer', 'download_client_id']), 0);
pruefe('Kein doppelter Index auf den Formatpunkten',
    $gibt('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = ? AND INDEX_NAME = ?', ['profile_format_score', 'ix_pfs_profil']), 0);
pruefe('Die Formatpunkte sind über den Primärschlüssel erreichbar',
    $gibt("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'profile_format_score' AND INDEX_NAME = 'PRIMARY'
            AND COLUMN_NAME = 'profile_id' AND SEQ_IN_INDEX = 1", []), 1);
pruefe('Der Importversuch hat seine Spalte (Migration 037)',
    $gibt('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['queue_item', 'import_versuch_am']), 1);
pruefe('Das Hindernis hat seine Spalten (Migration 038)',
    $gibt("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'queue_item'
            AND COLUMN_NAME IN ('hindernis', 'hindernis_pfad', 'hindernis_bedarf', 'versuche', 'wieder_ab')", []), 5);
pruefe('Die Besetzung hat ihre Tabelle (Migration 039)',
    $gibt("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'media_person' AND INDEX_NAME = 'ix_media_person_person'", []), 1);
pruefe('Mit dem Eintrag verschwindet sie',
    $gibt("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
            AND TABLE_NAME = 'media_person' AND DELETE_RULE = 'CASCADE'", []), 1);
pruefe('Die zehn ungenutzten Spalten aus dem Grundschema sind weg (Migration 044)',
    $gibt("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND COLUMN_NAME IN ('search_on_add', 'minimum_availability', 'scene_season', 'scene_number',
                                'unverified_scene_numbering', 'format_score', 'cutoff_format_score',
                                'include_when_renaming', 'applies_to', 'estimated_completion')", []), 0);
pruefe('Und der Stand steht auf 039', (int) $database->scalar(
    "SELECT value FROM config WHERE name = 'schema_version'"), \App\Core\Version::SCHEMA);

echo "\n== 9  Die Pause nach einer TMDB-Störung wächst mit\n";

// Bis 0.8.12 von Anfang an zehn Minuten: ein einziger Aussetzer nahm allen
// Detailseiten die Reihe, auch wenn TMDB Sekunden spaeter wieder da war.
$seite = (new ReflectionClass(\App\Web\Controller\LibraryController::class))->newInstanceWithoutConstructor();
$rufe  = static fn (string $name): mixed => (new ReflectionMethod($seite, $name))->invoke($seite);
$datei = dirname(__DIR__) . '/var/cache/tmdb-pause';
@unlink($datei);

$rufe('tmdbPause');
pruefe('Nach dem ersten Fehlschlag eine Minute', trim((string) file_get_contents($datei)), '60');
pruefe('Und solange wird nicht gefragt', $rufe('tmdbPausiert'), true);
touch($datei, time() - 61);
pruefe('Danach wieder', $rufe('tmdbPausiert'), false);
$rufe('tmdbPause');
pruefe('Scheitert es gleich wieder, doppelt so lang', trim((string) file_get_contents($datei)), '120');
// Jedes Mal: die Pause ist eben abgelaufen, und TMDB antwortet wieder nicht.
foreach (range(1, 5) as $_) {
    touch($datei, time() - (int) file_get_contents($datei) - 5);
    $rufe('tmdbPause');
}
pruefe('Höchstens zehn Minuten', trim((string) file_get_contents($datei)), '600');
$rufe('tmdbErreicht');
pruefe('Antwortet TMDB, beginnt es wieder bei einer Minute', is_file($datei), false);
file_put_contents($datei, '');
pruefe('Eine leere Datei aus 0.8.12 gilt als eine Minute', $rufe('tmdbPausiert'), true);
@unlink($datei);

echo "\n";
printf("%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);

exit($gescheitert === 0 ? 0 : 1);
