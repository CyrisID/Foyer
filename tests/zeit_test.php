<?php

declare(strict_types=1);

/**
 * Die Uhr springt: Ende und Beginn der Sommerzeit.
 *
 * Der Anlass: Die Verbindung zur Datenbank bekam ihren Zeitversatz nur beim
 * Aufbau. Der Worker laeuft bis zu einen Tag; nach der Umstellung auf
 * Winterzeit stand seine Verbindung weiter auf +02:00, date() aber auf
 * +01:00. Jede Aufgabe mit hoechstens sechzig Minuten Takt war damit bei
 * jedem Durchlauf faellig, und der Worker arbeitete sie bis zu seinem
 * Neustart ohne Pause ab. Im Fruehjahr umgekehrt: was die Oberflaeche
 * einreihte, lag fuer ihn eine Stunde in der Zukunft.
 *
 * Nachgestellt wird die Umstellung ueber die Zeitzone von PHP: Etc/GMT-2 ist
 * +02:00 (Sommerzeit), Etc/GMT-1 ist +01:00 (Winterzeit).
 *
 * Aufruf: php tests/zeit_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Database;
use App\Task\CommandQueue;
use App\Task\Registry;
use App\Task\Scheduler;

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
        var_export($soll, true), var_export($ist, true));
    $gescheitert++;
}

$settings = require dirname(__DIR__) . '/config/config.php';

$aufgaben = static fn (Database $db): array => array_column(
    $db->all('SELECT name FROM command ORDER BY name'),
    'name'
);

// --- 1  Die Verbindung zieht den Versatz nach ------------------------------

echo "\n== 1  Die Verbindung zieht den Versatz nach\n";

date_default_timezone_set('Etc/GMT-2');
$db = new Database($settings['db']);

pruefe('Beim Aufbau steht sie auf dem Versatz von PHP',
    (string) $db->scalar('SELECT @@session.time_zone'), '+02:00');

date_default_timezone_set('Etc/GMT-1');

pruefe('Nach der Umstellung folgt sie bei der nächsten Anweisung',
    (string) $db->scalar('SELECT @@session.time_zone'), '+01:00');
pruefe('PHP und Datenbank zeigen dieselbe Zeit',
    abs(strtotime((string) $db->scalar('SELECT NOW()')) - time()) <= 2, true);

// --- 2  Ende der Sommerzeit im Zeitplaner ----------------------------------

echo "\n== 2  Ende der Sommerzeit: der Zeitplaner\n";

date_default_timezone_set('Etc/GMT-2');
$worker = new Database($settings['db']);
$plan   = new Scheduler($worker, new CommandQueue($worker), array_keys(Registry::TASKS));

$worker->execute('DELETE FROM command');
$worker->execute('UPDATE scheduled_task SET last_run = NOW()');

// Ein offener Download, damit der Abgleich nicht im Leerlauf ist: dort laeuft
// er seit 0.8.30 nur alle zehn Minuten, und um diesen Takt geht es hier nicht.
$zeitClient = $worker->insert('download_client', ['name' => 'Zeitprobe', 'implementation' => 'nzbget',
    'enabled' => 0, 'priority' => 9, 'settings' => '{}']);
$worker->insert('queue_item', ['item_id' => (int) $worker->scalar('SELECT id FROM media_item ORDER BY id LIMIT 1'),
    'download_client_id' => $zeitClient, 'download_id' => 'zeit-probe', 'title' => 'Zeit.Probe',
    'status' => 'downloading', 'quality_id' => 0]);

// Eingereiht wird nur, wofuer es eine Klasse gibt — und was etwas zu tun hat
// (Leerlaeufe ueberspringt der Zeitplaner, siehe TaskInterface).
$erwartet = static fn (Database $db, string $bedingung = '1 = 1'): int => count(array_filter(
    array_intersect(
        array_column($db->all("SELECT name FROM scheduled_task WHERE enabled = 1 AND $bedingung"), 'name'),
        array_keys(Registry::TASKS)
    ),
    static fn (string $name): bool => !method_exists(Registry::TASKS[$name], 'istLeerlauf')
        || !Registry::TASKS[$name]::istLeerlauf($db)
));
$aktiv = $erwartet($worker);

pruefe('Vor der Umstellung ist nichts fällig', $plan->queueDueTasks(), 0);

// 03:00 Sommerzeit wird 02:00 Winterzeit. Alle letzten Laeufe liegen jetzt
// eine Stunde in der Zukunft.
date_default_timezone_set('Etc/GMT-1');

pruefe('Danach läuft jede Aufgabe einmal',
    $plan->queueDueTasks(), $aktiv);

$worker->execute('DELETE FROM command');

pruefe('Und nicht bei jedem Durchlauf wieder', $plan->queueDueTasks(), 0);
pruefe('Auch nicht beim dritten', $plan->queueDueTasks(), 0);
pruefe('Kein letzter Lauf liegt mehr in der Zukunft',
    (int) $worker->scalar('SELECT COUNT(*) FROM scheduled_task WHERE last_run > NOW()'), 0);

// Die Minutenaufgaben sind nach einer Minute wieder dran — nicht erst nach
// einer Stunde, und nicht schon nach Sekunden.
$worker->execute('UPDATE scheduled_task SET last_run = NOW() - INTERVAL 61 SECOND WHERE interval_minutes = 1');

pruefe('Nach einer Minute sind die Minutenaufgaben dran',
    $plan->queueDueTasks(), $erwartet($worker, 'interval_minutes = 1'));

// --- 3  Ende der Sommerzeit in der Warteschlange ---------------------------

echo "\n== 3  Ende der Sommerzeit: die Warteschlange\n";

$worker->execute('DELETE FROM command');
$queue = new CommandQueue($worker);

// Kurz vor der Umstellung eingereiht, danach liegt queued_at in der Zukunft.
$worker->execute(
    "INSERT INTO command (name, priority, trigger_source, queued_at)
     VALUES ('CheckDownloads', 3, 'scheduled', NOW() + INTERVAL 59 MINUTE)"
);

$genommen = $queue->claimNext();

pruefe('Ein Auftrag von vor der Umstellung ist sofort dran',
    $genommen['name'] ?? null, 'CheckDownloads');

$worker->execute('DELETE FROM command');

// Was spaeter() zurueckstellt, bleibt zurueckgestellt.
$queue->spaeter('SearchWanted', ['unit_ids' => [1], 'nachgeholt' => true],
    (string) $worker->scalar('SELECT NOW() + INTERVAL 20 MINUTE'));

pruefe('Ein zurückgestellter Auftrag bleibt liegen', $queue->claimNext(), null);
pruefe('Und gilt in der Anzeige als später',
    (int) $worker->scalar('SELECT COUNT(*) FROM command WHERE ' . CommandQueue::ZURUECKGESTELLT), 1);
pruefe('Und nicht als an der Reihe',
    (int) $worker->scalar("SELECT COUNT(*) FROM command WHERE status = 'queued' AND " . CommandQueue::AN_DER_REIHE), 0);

$worker->execute("UPDATE command SET queued_at = NOW() - INTERVAL 1 SECOND WHERE name = 'SearchWanted'");

pruefe('Ist seine Zeit da, wird er genommen', $queue->claimNext()['name'] ?? null, 'SearchWanted');

// Dieselbe Aufgabe vom Zeitplan: die alte Zeile blockierte die Einreihung.
$worker->execute('DELETE FROM command');
$worker->execute(
    "INSERT INTO command (name, priority, trigger_source, queued_at)
     VALUES ('ProcessImports', 3, 'scheduled', NOW() + INTERVAL 30 MINUTE)"
);
$queue->push('ProcessImports', [], 3, 'scheduled');

pruefe('Die Einreihung hängt sich an die alte Zeile',
    (int) $worker->scalar("SELECT COUNT(*) FROM command WHERE name = 'ProcessImports'"), 1);
pruefe('Und die ist trotzdem gleich dran', $queue->claimNext()['name'] ?? null, 'ProcessImports');

// --- 4  Beginn der Sommerzeit ----------------------------------------------

echo "\n== 4  Beginn der Sommerzeit\n";

date_default_timezone_set('Etc/GMT-1');
$worker = new Database($settings['db']);
$worker->execute('DELETE FROM command');

// 02:00 Winterzeit wird 03:00 Sommerzeit. Die Oberflaeche baut ihre
// Verbindung neu auf und reiht mit der neuen Zeit ein.
date_default_timezone_set('Etc/GMT-2');
$web = new Database($settings['db']);
(new CommandQueue($web))->push('SearchWanted', ['item_id' => 1], 1);

pruefe('Eine Suche aus der Oberfläche ist für den Worker sofort dran',
    (new CommandQueue($worker))->claimNext()['name'] ?? null, 'SearchWanted');

$plan = new Scheduler($worker, new CommandQueue($worker), array_keys(Registry::TASKS));
$worker->execute('DELETE FROM command');
$plan->queueDueTasks();
$worker->execute('DELETE FROM command');

// Eine Minute spaeter: die Minutenaufgaben sind wieder dran, nicht erst in
// einer Stunde, wie bisher nach dem Beginn der Sommerzeit.
$worker->execute('UPDATE scheduled_task SET last_run = last_run - INTERVAL 61 SECOND WHERE interval_minutes = 1');
$plan->queueDueTasks();

pruefe('Eine Minute später sind die Minutenaufgaben wieder dran',
    in_array('CheckDownloads', $aufgaben($worker), true), true);

$worker->execute('DELETE FROM command');
$plan->queueDueTasks();

pruefe('Aber nicht schon Sekunden später', $aufgaben($worker), []);

$worker->execute('DELETE FROM command');

echo "\n== 5  Die doppelte Stunde, in PHP gelesen\n";

// Ab hier wieder die echte Zone: die Abschnitte davor stellen die Umstellung
// ueber feste Versaetze nach.
date_default_timezone_set('Europe/Berlin');

$root     = dirname(__DIR__);
$database = new Database($settings['db']);

// Am 25.10.2026 gibt es 02:00 bis 03:00 zweimal. strtotime() deutet «02:30»
// als die spaetere der beiden; in der ersten lag damit alles, was gerade
// geschrieben wurde, eine Stunde in der Zukunft.
$erste  = (new DateTimeImmutable('2026-10-25 00:30:00', new DateTimeZone('UTC')))->getTimestamp(); // 02:30 Sommerzeit
$zweite = $erste + 3600;                                                                             // 02:30 Winterzeit

pruefe('Beide Zeitpunkte heissen 02:30',
    [date('Y-m-d H:i:s', $erste), date('Y-m-d H:i:s', $zweite)],
    ['2026-10-25 02:30:00', '2026-10-25 02:30:00']);
pruefe('strtotime nimmt die spätere Deutung', strtotime('2026-10-25 02:30:00'), $zweite);

pruefe('In der ersten Stunde gelesen: die frühere ist gemeint',
    \App\Core\Uhr::ausDatenbank('2026-10-25 02:30:00', $erste + 60), $erste);
pruefe('Vergangen ist dann eine Minute, nicht minus 59',
    \App\Core\Uhr::vergangenSeit('2026-10-25 02:30:00', $erste + 60), 60);
pruefe('In der zweiten Stunde bleibt es bei der späteren',
    \App\Core\Uhr::ausDatenbank('2026-10-25 02:30:00', $zweite + 60), $zweite);
// 02:50 Sommerzeit geschrieben, um 02:10 Winterzeit gelesen: zwanzig Minuten
// spaeter, dem Wortlaut nach vierzig Minuten frueher.
pruefe('Aus der ersten Stunde, in der zweiten gelesen: zwanzig Minuten her',
    \App\Core\Uhr::vergangenSeit('2026-10-25 02:50:00', $erste + 2400), 1200);
pruefe('Nie weniger als null',
    \App\Core\Uhr::vergangenSeit('2026-12-24 20:00:00', (int) strtotime('2026-12-24 19:00:00')), 0);
pruefe('Ein gewöhnlicher Zeitpunkt bleibt, was er ist',
    \App\Core\Uhr::ausDatenbank('2026-12-11 12:00:00', (int) strtotime('2026-12-11 11:00:00')),
    strtotime('2026-12-11 12:00:00'));
pruefe('Unlesbares zählt als Anfang der Zeit', \App\Core\Uhr::ausDatenbank('kein Datum'), 0);

// Die Uhrenprobe vergleicht Wanduhr mit Wanduhr und meldet deshalb auch in
// der doppelten Stunde keine Stunde Abweichung.
$probe = (new \App\Setup\SetupAdvice($root, new \App\Setup\Requirements($root, '')))->zeitprobe($database);

pruefe('Die Uhrenprobe stimmt', [$probe['stimmt'], $probe['abweichung'] <= 5], [true, true]);

$quellen = (string) file_get_contents($root . '/bin/worker.php')
    . (string) file_get_contents($root . '/src/Setup/SetupAdvice.php');

pruefe('Keine Probe rechnet Datenbankzeit gegen time()',
    preg_match('/strtotime\([^;]*NOW\(\)[^;]*\)\s*-\s*time\(\)|strtotime\(\$datenbank\)\s*-\s*time\(\)/', $quellen), 0);

$worker->execute("DELETE FROM queue_item WHERE download_id = 'zeit-probe'");
$worker->execute('DELETE FROM download_client WHERE id = ?', [$zeitClient]);

printf("\n%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);
exit($gescheitert > 0 ? 1 : 0);
