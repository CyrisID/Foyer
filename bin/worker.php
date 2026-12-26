<?php

declare(strict_types=1);

/**
 * Der Hintergrunddienst.
 *
 * Unter IIS ist PHP anfragegebunden: der Webprozess lebt nur waehrend eines
 * Aufrufs. Alles Zeitgesteuerte laeuft deshalb hier, in derselben Codebasis
 * und gegen dieselbe Datenbank.
 *
 * Als Dienst einrichten (WinSW oder NSSM):
 *   nssm install FoyerWorker "C:\PHP\php.exe" "C:\Foyer\bin\worker.php"
 *   nssm set FoyerWorker AppDirectory C:\Foyer
 *   nssm set FoyerWorker AppExit Default Restart
 *
 * Der Prozess beendet sich nach der eingestellten Laufzeit selbst, damit der
 * Dienst ihn regelmaessig frisch startet. Das haelt den Speicherbedarf stabil,
 * ohne dass die Anwendung selbst aufraeumen muss.
 *
 * Mit --once arbeitet er die Warteschlange einmal leer und endet dann. Das ist
 * fuer Tests gedacht und fuer den Fall, dass jemand lieber die Windows-
 * Aufgabenplanung im Minutentakt nutzt als einen Dauerdienst.
 *
 * Mit --pruefen sagt er, ob er ueberhaupt starten koennte, und woran es sonst
 * liegt. Gedacht fuer den Fall, dass der Dienst sich nicht starten laesst:
 * dann steht die Ursache im Klartext da, statt in einem Protokoll zu fehlen,
 * das der Dienstmanager gar nicht mitschreibt.
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Core\Config;
use App\Core\Version;
use App\Core\Database;
use App\Core\Logger;
use App\Task\CommandQueue;
use App\Task\Scheduler;
use App\Task\TaskProgress;

/**
 * Bricht ab und sagt warum.
 *
 * Wichtig ist der Rueckgabewert: exit() mit einem Text liefert 0, und ein
 * Dienstmanager haelt das fuer ein sauberes Ende statt fuer einen Fehlstart.
 * Die Meldung geht auf die Fehlerausgabe, weil NSSM sie sonst nur mitschreibt,
 * wenn jemand AppStdout gesetzt hat.
 */
function abbruch(string $meldung): never
{
    fwrite(STDERR, $meldung . PHP_EOL);

    exit(1);
}

if (PHP_SAPI !== 'cli') {
    abbruch('Der Worker laeuft ausschliesslich auf der Kommandozeile. '
        . 'Trage in der Diensteinrichtung php.exe ein, nicht php-cgi.exe.');
}

$root = dirname(__DIR__);

if (in_array('--pruefen', $argv ?? [], true) || in_array('--check', $argv ?? [], true)) {
    exit(selbstpruefung($root));
}

if (!is_file($root . '/config/config.php')) {
    abbruch("Es gibt keine Konfigurationsdatei unter $root/config/config.php. "
        . 'Entweder ist die Einrichtung noch nicht gelaufen, oder das Arbeitsverzeichnis '
        . 'des Dienstes zeigt woandershin. Prüfe mit: php bin/worker.php --pruefen');
}

if (!is_file($root . '/var/installed.lock')) {
    abbruch("Die Einrichtung ist noch nicht abgeschlossen: $root/var/installed.lock fehlt. "
        . 'Rufe install.php im Browser auf und schliesse sie ab. '
        . 'Prüfe mit: php bin/worker.php --pruefen');
}

$settings = require $root . '/config/config.php';

date_default_timezone_set($settings['app']['timezone'] ?? 'Europe/Berlin');

$database = new Database($settings['db']);
$config   = new Config($database, $root . '/config/config.php');
$logger   = new Logger($database, 'worker', echoToStdout: true);

// Die eingestellte Protokollstufe gleich zu Beginn setzen. Der Logger schlaegt
// sie nicht selbst nach — protokolliert wird in Schleifen —, und ohne diese
// Zeile bliebe es bei der mittleren Stufe, obwohl jemand ausdruecklich Debug
// eingestellt hat. Genau die Zeilen, die man dann sucht, fehlten.
Logger::setzeSchwelle($config->setting('log_level'));
$queue    = new CommandQueue($database);
$scheduler = null; // wird nach der Aufgabenliste erzeugt

$once        = in_array('--once', $argv ?? [], true);
$tickSeconds = (int) ($settings['worker']['tick_seconds'] ?? 5);
$maxRuntime  = (int) ($settings['worker']['max_runtime_hours'] ?? 24) * 3600;
$startedAt   = time();
$running     = true;

// Welche Aufgaben es gibt, steht in App\Task\Registry und nur dort.
$tasks = \App\Task\Registry::TASKS;

$scheduler = new Scheduler($database, $queue, array_keys($tasks));

// Unter Windows gibt es kein SIGTERM. Der Dienst beendet den Prozess hart,
// deshalb darf keine Aufgabe die Datenbank in einem halben Zustand hinterlassen.
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$running): void {
        $running = false;
    });
}

// Bei anhaltenden Stoerungen, etwa einer abwesenden Datenbank, wird die Pause
// zwischen den Versuchen laenger und es wird nur noch gelegentlich
// protokolliert. Sonst schriebe ein zehnminuetiger Ausfall sechshundert Mal
// dieselbe Zeile und die eigentliche Ursache ginge darin unter.
$stoerungen = 0;

$recovered = $queue->recoverStaleCommands();

if ($recovered > 0) {
    $logger->warn("$recovered Auftrag/Auftraege waren beim letzten Lauf offen und wurden erneut eingereiht.");
}

foreach ($queue->aufgegeben as $name) {
    $logger->error("Bei $name wurde der Dienst dreimal beendet. Der Auftrag wird nicht noch einmal versucht.");
}

$logger->info($once ? 'Worker gestartet, arbeitet die Warteschlange einmal ab.' : 'Worker gestartet.');

/**
 * Steht diese Aufgabe in der Registry auf der Platte?
 *
 * Gelesen wird die Datei, nicht die geladene Klasse: die geladene ist ja
 * gerade die veraltete, um die es geht. Eine Neuladung der Klasse gibt es in
 * PHP nicht, also bleibt der Blick in den Quelltext.
 */
$registryAufDerPlatteKennt = static function (string $name) use ($root): bool {
    $inhalt = @file_get_contents($root . '/src/Task/Registry.php');

    return $inhalt !== false
        && preg_match("/'" . preg_quote($name, '/') . "'\s*=>/", $inhalt) === 1;
};

/**
 * Liegt auf der Platte eine neuere Fassung als die, die hier laeuft?
 *
 * Der Worker ist ein Dauerlaeufer: er laedt seine Klassen beim Start und
 * behaelt sie. Wird waehrenddessen ein Paket eingespielt, arbeitet er mit dem
 * Code von vorher weiter — und kennt neue Aufgaben nicht. Sie landen dann als
 * «Unbekannte Aufgabe» im Protokoll und gelten als fehlgeschlagen, waehrend
 * die Oberflaeche laengst die neue Fassung zeigt. Der Fehler ist von aussen
 * kaum zu deuten: die Schaltflaeche tut scheinbar nichts.
 *
 * Deshalb sieht der Worker regelmaessig in seine eigene Versionsdatei. Weicht
 * sie ab, beendet er sich mit Rueckgabewert 0; ein Dienstmanager wie NSSM
 * startet ihn dann mit dem neuen Code neu.
 *
 * Bis 0.8.7 sah der Worker nur alle dreissig Sekunden nach. In dieser Spanne
 * nahm er weiter Auftraege an, und eine Aufgabe, deren Klasse er zum ersten
 * Mal lud, kam als neue Fassung von der Platte, waehrend alles, was sie
 * benutzte, noch von vorher im Speicher lag. So lief UpcomingReleases nach
 * dem Update auf 0.8.7 gegen einen TmdbClient ohne die neue Methode
 * termine(). Die Datei ist klein; sie vor jedem Auftrag zu lesen kostet
 * nichts.
 */

// Die laufende Fassung wird hier festgehalten, nicht erst beim Vergleich
// gelesen: im Einzellauf laedt sonst womoeglich erst der Vergleich die Klasse
// Version, und zwar schon von der neuen Datei. Dann verglichen sich beide
// Seiten mit dem neuen Stand und saehen keinen Unterschied.
$laufendeFassung = Version::APP;

// Dazu der Zeitstempel der Datei. Ein Paket mit derselben Nummer tauscht alle
// Dateien, auch diese, aber die Nummer bleibt gleich: der Worker lief dann mit
// den alten Klassen weiter und lud neue daneben, genau der Fehler von 0.8.7.
$versionsdatei  = $root . '/src/Core/Version.php';
$laufenderStand = @filemtime($versionsdatei);

$neuereFassungLiegtBereit = static function () use ($versionsdatei, $laufendeFassung, $laufenderStand): bool {
    clearstatcache(true, $versionsdatei);

    if ($laufenderStand !== false && @filemtime($versionsdatei) !== $laufenderStand) {
        return true;
    }

    $inhalt = @file_get_contents($versionsdatei);

    if ($inhalt === false || preg_match("/APP\s*=\s*'([^']+)'/", $inhalt, $treffer) !== 1) {
        return false;
    }

    return $treffer[1] !== $laufendeFassung;
};

/*
 * Tauscht ein Paketupdate gerade die Dateien? Dann nimmt der Worker nichts
 * Neues an: ein Auftrag mitten im Tausch faende halb alte, halb neue Klassen
 * vor. Ist der Tausch durch, meldet die Versionsdatei die neue Fassung, und
 * der Worker beendet sich fuer den Neustart.
 *
 * Eine Sperre, die aelter als zehn Minuten ist, stammt von einem
 * abgebrochenen Update und haelt den Dienst nicht mehr auf.
 */
$paketupdateLaeuft = static function () use ($root): bool {
    $sperre = $root . '/var/' . \App\Setup\PaketUpdater::SPERRE;
    clearstatcache(true, $sperre);
    $seit = @filemtime($sperre);

    return $seit !== false && time() - $seit < 600;
};
$wartetAufUpdate = false;

/*
 * Ist die Datenbank schon auf dem Stand dieses Programms?
 *
 * Ein Paketupdate hat zwei Schritte: erst werden die Dateien getauscht, dann
 * zieht eine eigene Anfrage die Datenbank nach. Dazwischen startet der Dienst
 * den Worker schon mit dem neuen Code. Bis 0.8.18 arbeitete er dann sofort
 * weiter, gegen Tabellen und Spalten, die es noch nicht gab, und jede
 * betroffene Aufgabe scheiterte mit einem Fehler der Datenbank. Meist sind es
 * Sekunden; bleibt der zweite Schritt aber aus, etwa weil das Fenster
 * geschlossen wurde, lief das so, bis jemand «Datenbank nachziehen» drueckte.
 *
 * Jetzt wartet der Worker, bis der Schemastand erreicht ist. Nur in diese
 * Richtung: eine Datenbank, die weiter ist als das Programm, haelt ihn nicht
 * auf.
 */
$schemaFehlt = static function () use ($database): ?int {
    $stand = (int) $database->scalar('SELECT value FROM config WHERE name = ?', ['schema_version']);

    return $stand < Version::SCHEMA ? $stand : null;
};
$wartetAufSchema = false;

while ($running) {
    \App\Task\Puls::schlage($database);

    try {
        if ($paketupdateLaeuft()) {
            if (!$wartetAufUpdate) {
                $logger->info('Ein Paketupdate tauscht gerade die Dateien. Der Worker nimmt so lange nichts an.');
                $wartetAufUpdate = true;
            }

            if ($once) {
                break;
            }

            sleep(2);
            continue;
        }

        $wartetAufUpdate = false;

        if (!$once && $neuereFassungLiegtBereit()) {
            $logger->info(
                'Auf der Platte liegt ein anderer Programmstand als der laufende ('
                . \App\Core\Version::APP . '). Der Worker beendet sich, damit der '
                . 'Dienst ihn mit dem neuen Code neu startet.'
            );

            break;
        }

        $standDerDatenbank = $schemaFehlt();

        if ($standDerDatenbank !== null) {
            if (!$wartetAufSchema) {
                $logger->warn(sprintf(
                    'Die Datenbank steht auf Schema %d, dieses Programm braucht %d. Der Worker wartet, '
                    . 'bis sie nachgezogen ist (Systemseite, «Datenbank nachziehen», oder bin/update.php).',
                    $standDerDatenbank,
                    Version::SCHEMA
                ));
                $wartetAufSchema = true;
            }

            if ($once) {
                break;
            }

            sleep($tickSeconds);
            continue;
        }

        if ($wartetAufSchema) {
            $logger->info('Die Datenbank ist nachgezogen, der Worker arbeitet weiter.');
            $wartetAufSchema = false;
        }

        $scheduler->queueDueTasks();

        if ($stoerungen > 0) {
            $logger->info("Verbindung steht wieder, nach $stoerungen erfolglosen Versuchen.");
            $stoerungen = 0;
        }

        $command = $queue->claimNext();

        if ($command === null) {
            if ($once) {
                break;
            }

            sleep($tickSeconds);
        } else {
            $name    = (string) $command['name'];
            $body    = $command['body'] !== null ? (array) json_decode((string) $command['body'], true) : [];
            $started = hrtime(true);

            if (!isset($tasks[$name])) {
                // Zwei sehr verschiedene Faelle, die frueher gleich behandelt
                // wurden. Steht die Aufgabe in der Registry auf der Platte,
                // ist nicht der Auftrag kaputt, sondern dieser Worker
                // veraltet: er laeuft noch mit dem Code von vor einem Update.
                // Ihn scheitern zu lassen war irrefuehrend — die Oberflaeche
                // meldete «Keine Klasse fuer 'X' hinterlegt», und danach
                // suchte man den Fehler in der Anwendung statt im Dienst.
                if ($registryAufDerPlatteKennt($name)) {
                    $queue->requeue(
                        (int) $command['id'],
                        'Zurueckgestellt: der Hintergrunddienst lief noch mit einer aelteren Fassung.'
                    );

                    $logger->warn(
                        "Die Aufgabe '$name' gibt es erst in einer neueren Fassung als der laufenden ("
                        . Version::APP . '). Der Auftrag bleibt in der Warteschlange, der Worker '
                        . 'beendet sich, damit der Dienst ihn mit dem neuen Code neu startet.'
                    );

                    break;
                }

                $logger->warn("Unbekannte Aufgabe '$name' wird uebersprungen.");
                $queue->fail((int) $command['id'], new \RuntimeException("Keine Klasse fuer '$name' hinterlegt."));
            } else {
                // Wer eine Aufgabe von Hand anstoesst, will sie im Protokoll
                // wiederfinden. Der Zeitplan dagegen stoesst Minutenaufgaben
                // rund um die Uhr an; ihre Start- und Endmeldungen machten
                // zwei Drittel aller Zeilen aus und verdeckten das, wonach man
                // sucht. Die Aufgaben selbst melden ihr Ergebnis weiterhin —
                // das ist der Teil mit Aussage.
                $vonHand = (string) ($command['trigger_source'] ?? '') !== 'scheduled';
                $melde   = static fn (string $zeile): mixed
                    => $vonHand ? $logger->info($zeile) : $logger->debug($zeile);

                $melde("Starte $name.");

                // Jeder Auftrag mit dem Stand der Einstellungen von jetzt, nicht
                // mit dem vom Start des Workers. Eine Abfrage je Auftrag; die
                // Protokollstufe kommt dabei gleich mit.
                $config->neuLaden();
                Logger::setzeSchwelle($config->setting('log_level'));

                try {
                    $task = new $tasks[$name]($database, $config, $logger->forChannel($name));
                    $task->run($body, new TaskProgress($database, (int) $command['id']));

                    $durationMs = (int) ((hrtime(true) - $started) / 1_000_000);
                    $queue->complete((int) $command['id'], $durationMs, $name);
                    $melde("$name abgeschlossen in {$durationMs} ms.");
                } catch (\Throwable $error) {
                    // Ein Programmfehler wie «Call to undefined method», und
                    // auf der Platte liegt schon eine andere Fassung: dann hat
                    // dieser Worker alte Klassen im Speicher mit neuen von der
                    // Platte gemischt. Kaputt ist nicht der Auftrag, sondern
                    // der Stand des Workers. Zurueckstellen und neu starten.
                    if ($error instanceof \Error && $neuereFassungLiegtBereit()) {
                        $queue->requeue(
                            (int) $command['id'],
                            'Zurueckgestellt: der Hintergrunddienst lief noch mit einer aelteren Fassung.'
                        );

                        $logger->warn(
                            "$name brach ab, weil der Worker noch Code von vor dem Update geladen hatte ("
                            . $error->getMessage() . '). Der Auftrag bleibt in der Warteschlange, der '
                            . 'Worker beendet sich, damit der Dienst ihn mit dem neuen Code neu startet.'
                        );

                        break;
                    }

                    $queue->fail((int) $command['id'], $error);
                    $logger->error("$name fehlgeschlagen: " . $error->getMessage());
                }
            }
        }
    } catch (\Throwable $error) {
        // Ein Fehler in der Schleife selbst darf den Dienst nicht beenden.
        $stoerungen++;

        // Die ersten drei Male melden, danach nur noch jeden zwanzigsten.
        if ($stoerungen <= 3 || $stoerungen % 20 === 0) {
            $logger->error(sprintf(
                'Fehler in der Worker-Schleife (%d. Versuch): %s',
                $stoerungen,
                $error->getMessage()
            ));
        }

        // Pause verdoppeln bis hoechstens eine Minute.
        sleep(min(60, $tickSeconds * 2 ** min(6, $stoerungen - 1)));
    }

    if (time() - $startedAt > $maxRuntime) {
        $logger->info('Geplanter Neustart nach erreichter Laufzeit.');
        $running = false;
    }
}

$logger->info('Worker beendet.');

/**
 * Sagt, ob der Dienst starten koennte, und woran es sonst liegt.
 *
 * Der Dienstmanager zeigt bei einem Fehlstart nur, dass etwas nicht ging.
 * Dieser Aufruf sagt, was.
 */
function selbstpruefung(string $root): int
{
    $zeilen = [];
    $offen  = 0;

    $melde = static function (bool $ok, string $was, string $angabe = '') use (&$zeilen, &$offen): void {
        $zeilen[] = sprintf('  [%s] %-34s %s', $ok ? 'ok' : '--', $was, $angabe);

        if (!$ok) {
            $offen++;
        }
    };

    echo 'Foyer ' . \App\Core\Version::APP . ', Selbstprüfung des Dienstes' . PHP_EOL . PHP_EOL;

    $melde(PHP_SAPI === 'cli', 'PHP für die Befehlszeile', PHP_BINARY);
    $melde(PHP_VERSION_ID >= 80300, 'PHP 8.3 oder neuer', PHP_VERSION);

    foreach (['pdo_mysql', 'curl', 'mbstring', 'simplexml', 'openssl', 'fileinfo'] as $erweiterung) {
        $melde(extension_loaded($erweiterung), "Erweiterung $erweiterung",
            extension_loaded($erweiterung) ? '' : 'fehlt in der php.ini der Befehlszeile');
    }

    $melde(is_file($root . '/vendor/autoload.php'), 'Abhängigkeiten', $root . '/vendor');
    $melde(is_file($root . '/config/config.php'), 'Konfigurationsdatei', $root . '/config/config.php');
    $melde(is_file($root . '/var/installed.lock'), 'Einrichtung abgeschlossen', $root . '/var/installed.lock');
    $melde(is_writable($root . '/var/log'), 'Schreibrecht auf var/log');

    // Der Dienst holt alles über HTTPS. Ohne Wurzelzertifikate läuft er
    // scheinbar, findet aber nie etwas.
    $tls = (new \App\Core\TlsProbe())->pruefe();
    $melde($tls['ok'], 'Gesicherte Verbindungen',
        $tls['ok'] ? \App\Core\Zertifikate::herkunft() : $tls['meldung']);
    $melde(!\App\Core\Zertifikate::veraltet(), 'Wurzelzertifikate',
        \App\Core\Zertifikate::veraltet()
            ? 'beigelegtes Bündel von ' . \App\Core\Zertifikate::standLesbar() . ', bitte erneuern'
            : \App\Core\Zertifikate::standLesbar());

    if (!$tls['ok'] && $tls['grund'] === 'zertifikat') {
        $zeilen[] = '';
        $zeilen[] = '  ' . wordwrap($tls['rat'], 96, PHP_EOL . '  ');
    }

    // Ohne Konfiguration hat der Rest keinen Sinn mehr.
    if (!is_file($root . '/config/config.php')) {
        echo implode(PHP_EOL, $zeilen) . PHP_EOL . PHP_EOL;
        echo "Ohne Konfigurationsdatei geht es nicht weiter." . PHP_EOL;
        echo 'Läuft der Dienst mit dem richtigen Arbeitsverzeichnis? '
            . 'Bei NSSM: nssm set <Dienst> AppDirectory "' . $root . '"' . PHP_EOL;

        return 1;
    }

    $settings = require $root . '/config/config.php';
    date_default_timezone_set($settings['app']['timezone'] ?? 'Europe/Berlin');

    try {
        $datenbank = new Database($settings['db']);
        $melde(true, 'Datenbankverbindung', sprintf(
            '%s@%s/%s', $settings['db']['user'], $settings['db']['host'], $settings['db']['name']
        ));

        $stand = (int) $datenbank->scalar('SELECT value FROM config WHERE name = ?', ['schema_version']);
        $melde($stand === \App\Core\Version::SCHEMA, 'Schemastand',
            $stand === \App\Core\Version::SCHEMA
                ? (string) $stand
                : "$stand, erwartet " . \App\Core\Version::SCHEMA . ' — führe bin/update.php aus');

        // Die beiden Uhren muessen uebereinstimmen, sonst haelt der Zeitplaner
        // seine Aufgaben stundenlang fuer gerade erst gelaufen.
        // Wanduhr gegen Wanduhr, beide auf demselben Weg gelesen: gegen
        // time() verglichen, wichen sie in der doppelten Stunde am Ende der
        // Sommerzeit scheinbar um 3600 Sekunden ab.
        $abweichung = abs((int) strtotime((string) $datenbank->scalar('SELECT NOW()'))
            - (int) strtotime(date('Y-m-d H:i:s')));
        $melde($abweichung <= 60, 'Uhren von PHP und Datenbank',
            $abweichung <= 60 ? 'stimmen überein' : "weichen um $abweichung Sekunden ab");

        $aufgaben = (int) $datenbank->scalar('SELECT COUNT(*) FROM scheduled_task WHERE enabled = 1');
        $melde($aufgaben > 0, 'Geplante Aufgaben', "$aufgaben aktiv");
    } catch (\Throwable $fehler) {
        $melde(false, 'Datenbankverbindung', $fehler->getMessage());
    }

    echo implode(PHP_EOL, $zeilen) . PHP_EOL . PHP_EOL;

    echo $offen === 0
        ? 'Alles in Ordnung. Der Dienst kann starten.' . PHP_EOL
        : "$offen Punkt(e) offen. Der Dienst würde sich sofort wieder beenden." . PHP_EOL;

    return $offen === 0 ? 0 : 1;
}
