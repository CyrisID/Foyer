<?php

declare(strict_types=1);

/**
 * Paketupdate aus einer ZIP-Datei.
 *
 * Geprueft wird an einer echten Kopie der Installation, nicht am Original:
 * ein Test, der die eigene Programmdatei tauscht, waehrend er laeuft, ist
 * keine gute Idee.
 *
 * Aufruf: php tests/paketupdate_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/doubles/Vorlage.php';

use App\Core\Database;
use App\Setup\PaketUpdater;

$bestanden = 0;
$gescheitert = 0;

function pruefe(string $was, mixed $ist, mixed $soll): void
{
    global $bestanden, $gescheitert;

    if ($ist === $soll) {
        printf("  %-58s ok\n", $was);
        $bestanden++;

        return;
    }

    printf("  %-58s FEHLGESCHLAGEN (erwartet %s, war %s)\n", $was,
        var_export($soll, true), var_export($ist, true));
    $gescheitert++;
}

$quelle   = dirname(__DIR__);
$settings = require $quelle . '/config/config.php';
date_default_timezone_set('Europe/Berlin');

$spielwiese = sys_get_temp_dir() . '/foyer-updatetest';
$paketOrdner = sys_get_temp_dir() . '/foyer-paketbau';
$paketDatei  = sys_get_temp_dir() . '/foyer-testpaket.zip';

exec('rm -rf ' . escapeshellarg($spielwiese) . ' ' . escapeshellarg($paketOrdner));
@unlink($paketDatei);

// --- Eine Installation nachbauen --------------------------------------------

echo "\n== 1  Aufbau\n";

exec(sprintf('cp -a %s %s', escapeshellarg($quelle), escapeshellarg($spielwiese)));
exec('rm -rf ' . escapeshellarg($spielwiese . '/var/backup'));

// Zwei Dateien, die geschont werden muessen.
file_put_contents($spielwiese . '/config/config.php', "<?php\n// UNVERWECHSELBAR\nreturn " . var_export($settings, true) . ";\n");
@mkdir($spielwiese . '/tools', 0o775, true);
file_put_contents($spielwiese . '/tools/ffprobe.exe', 'die eigene ffprobe des Betreibers');
@mkdir($spielwiese . '/var/backup', 0o775, true);
file_put_contents($spielwiese . '/var/log/worker.log', 'altes Protokoll');
file_put_contents($spielwiese . '/var/installed.lock', '1');

// Eine Datei, die es im neuen Paket nicht mehr gibt.
file_put_contents($spielwiese . '/src/Core/Ueberholt.php', "<?php\n// faellt beim Update weg\n");
file_put_contents($spielwiese . '/templates/alt.twig', 'alte Vorlage');

pruefe('Kopie steht', is_file($spielwiese . '/src/Core/Version.php'), true);

// --- Ein Paket bauen, das eine Fassung weiter ist ---------------------------

exec(sprintf('cp -a %s %s', escapeshellarg($quelle), escapeshellarg($paketOrdner . '-inhalt')));
@mkdir($paketOrdner, 0o775, true);
exec(sprintf('mv %s %s', escapeshellarg($paketOrdner . '-inhalt'), escapeshellarg($paketOrdner . '/foyer')));

$paketWurzel = $paketOrdner . '/foyer';
exec('rm -rf ' . escapeshellarg($paketWurzel . '/var/backup') . ' ' . escapeshellarg($paketWurzel . '/var/log/*'));
@unlink($paketWurzel . '/config/config.php');
@unlink($paketWurzel . '/var/installed.lock');
@unlink($paketWurzel . '/tools/ffprobe.exe');
@unlink($paketWurzel . '/src/Core/Ueberholt.php');
@unlink($paketWurzel . '/templates/alt.twig');

// Version hochziehen und eine Migration beilegen, damit es wirklich etwas zu
// tun gibt. Die alte Nummer wird gelesen, nicht hineingeschrieben: ein Test,
// der '0.27.0' fest verdrahtet, scheitert bei der naechsten Fassung an sich
// selbst statt an einem Fehler.
$version = (string) file_get_contents($paketWurzel . '/src/Core/Version.php');
file_put_contents($paketWurzel . '/src/Core/Version.php', preg_replace(
    ["/APP(\s*)=(\s*)'[^']+'/", '/SCHEMA(\s*)=(\s*)\d+/'],
    // ${2} geklammert: $299 laese PHP als Rueckverweis auf Gruppe 299.
    ["APP$1=$2'0.99.0'", 'SCHEMA$1=${2}99'],
    $version
));
file_put_contents($paketWurzel . '/db/migrations/099_testmigration.sql',
    "CREATE TABLE IF NOT EXISTS pruefspur (id INT PRIMARY KEY);\n");
file_put_contents($paketWurzel . '/templates/ganzneu.twig', 'neue Vorlage');

exec(sprintf('cd %s && zip -qr %s foyer', escapeshellarg($paketOrdner), escapeshellarg($paketDatei)));

pruefe('Paket gebaut', is_file($paketDatei), true);

// --- 2  Hineinsehen, ohne etwas zu verändern --------------------------------

echo "\n== 2  Paket prüfen\n";

$db      = new Database($settings['db']);
$updater = new PaketUpdater($db, $spielwiese);

$info = $updater->pruefePaket($paketDatei);

pruefe('Version wird gelesen', $info['version'], '0.99.0');
pruefe('Schema wird gelesen', $info['schema'], 99);
pruefe('Paketwurzel erkannt', $info['wurzel'], 'foyer/');
pruefe('Die neue Migration ist dabei',
    in_array('099_testmigration.sql', $info['migrationen'], true), true);

$fremd = sys_get_temp_dir() . '/kein-foyer.zip';
@unlink($fremd);
exec(sprintf('cd /tmp && echo hallo > egal.txt && zip -q %s egal.txt', escapeshellarg($fremd)));

try {
    $updater->pruefePaket($fremd);
    $abgewiesen = false;
} catch (\RuntimeException $problem) {
    $abgewiesen = str_contains($problem->getMessage(), 'Foyer-Paket');
}

pruefe('Ein fremdes ZIP wird abgewiesen', $abgewiesen, true);

try {
    $updater->pruefePaket(__FILE__);
    $keinZip = false;
} catch (\RuntimeException $problem) {
    $keinZip = str_contains($problem->getMessage(), 'ZIP');
}

pruefe('Was kein ZIP ist, auch', $keinZip, true);

// --- 3  Einspielen ----------------------------------------------------------

echo "\n== 3  Einspielen\n";

pruefe('Voraussetzungen erfüllt', $updater->bereit(), true);

$schritte = [];
$sperreBeimTausch = null;
$sperre = $spielwiese . '/var/' . \App\Setup\PaketUpdater::SPERRE;
$bericht  = $updater->einspielen($paketDatei, static function (string $m) use (&$schritte, &$sperreBeimTausch, $sperre): void {
    $schritte[] = $m;

    if ($m === 'Dateien werden ersetzt.') {
        $sperreBeimTausch = is_file($sperre);
    }
});

// Waehrend des Tauschs nimmt der Worker nichts an; danach muss er wieder
// duerfen. Bis 0.8.7 lief er einfach weiter und mischte alte mit neuen Klassen.
pruefe('Während des Tauschs liegt die Sperre für den Worker', $sperreBeimTausch, true);
pruefe('Danach ist sie wieder weg', is_file($sperre), false);

pruefe('Von der alten auf die neue Fassung',
    $bericht['von'] . '→' . $bericht['nach'], \App\Core\Version::APP . '→0.99.0');
pruefe('Es wurden Dateien ersetzt', $bericht['ersetzt'] > 50, true);
pruefe('Die neue Vorlage kam dazu', is_file($spielwiese . '/templates/ganzneu.twig'), true);
pruefe('Die neue Migration liegt bereit',
    is_file($spielwiese . '/db/migrations/099_testmigration.sql'), true);
pruefe('Die neue Version steht in der Datei',
    str_contains((string) file_get_contents($spielwiese . '/src/Core/Version.php'), "'0.99.0'"), true);

echo "\n== 4  Was geschont werden musste\n";

// Der Kern der Sache: eine überschriebene config.php legt die Installation lahm.
pruefe('config/config.php ist unverändert',
    str_contains((string) file_get_contents($spielwiese . '/config/config.php'), 'UNVERWECHSELBAR'), true);
pruefe('Die eigene ffprobe liegt noch da',
    (string) file_get_contents($spielwiese . '/tools/ffprobe.exe'), 'die eigene ffprobe des Betreibers');
pruefe('Das Protokoll wurde nicht geleert',
    (string) file_get_contents($spielwiese . '/var/log/worker.log'), 'altes Protokoll');
pruefe('Die Sperrdatei blieb liegen', is_file($spielwiese . '/var/installed.lock'), true);

echo "\n== 5  Was weichen musste\n";

pruefe('Entfallene Klasse ist weg', is_file($spielwiese . '/src/Core/Ueberholt.php'), false);
pruefe('Entfallene Vorlage ist weg', is_file($spielwiese . '/templates/alt.twig'), false);
pruefe('Und das wurde gezählt', $bericht['geloescht'] >= 2, true);

echo "\n== 6  Der Rückweg\n";

pruefe('Es gibt eine Datenbanksicherung', is_file((string) $bericht['sicherung_db']), true);
pruefe('Und eine des Programmstands', is_file($bericht['sicherung_dateien']), true);

$rueck = new ZipArchive();
$rueck->open($bericht['sicherung_dateien']);
$hatAlt = $rueck->locateName('src/Core/Ueberholt.php') !== false;
$hatVendor = false;

for ($i = 0; $i < $rueck->numFiles; $i++) {
    if (str_starts_with((string) $rueck->getNameIndex($i), 'vendor/')) {
        $hatVendor = true;
        break;
    }
}

$rueck->close();

pruefe('Die Sicherung enthält den alten Stand', $hatAlt, true);
// vendor kommt unverändert aus dem Paket und würde die Sicherung verzehnfachen.
pruefe('Aber nicht vendor', $hatVendor, false);

echo "\n== 7  Ein zweiter Lauf ändert nichts mehr\n";

$zweiter = $updater->einspielen($paketDatei);
pruefe('Nichts Neues, nichts Gelöschtes', $zweiter['neu'] + $zweiter['geloescht'], 0);
pruefe('config/config.php immer noch unverändert',
    str_contains((string) file_get_contents($spielwiese . '/config/config.php'), 'UNVERWECHSELBAR'), true);

exec('rm -rf ' . escapeshellarg($spielwiese) . ' ' . escapeshellarg($paketOrdner));
@unlink($paketDatei);
@unlink($fremd);

echo "\n== 8  Das Update prüft den Worker-Dienst\n";

// Beim Wechsel von PHP 8.5.12 auf 8.6.0 lief die Weboberflaeche mit dem neuen
// PHP weiter, der Dienst zeigte auf das geloeschte alte. Der Worker startete
// nach dem naechsten Paketupdate nicht mehr, und nirgends stand etwas.
// Geprueft wird nur unter Windows; die Zugriffe auf das System sind hier
// ersetzt. So saehe es auf einem Windows-Server aus:
$web     = 'C:\\Program Files\\php-8.6.0\\php-cgi.exe';
$neu     = 'C:\\Program Files\\php-8.6.0\\php.exe';
$alt     = 'C:\\Program Files\\php-8.5.12\\php.exe';
$nssm    = 'C:\\Tools\\nssm.exe';
$dienst  = static fn (?string $eingetragen, array $dateien, array $versionen = [], ?string $fehler = null,
    ?string $nssmPfad = 'C:\\Tools\\nssm.exe')
    => (new \App\Setup\WorkerDienst(
        $web,
        '8.6.0',
        true,
        static function () use ($eingetragen, $fehler): ?string {
            if ($fehler !== null) {
                throw new \RuntimeException($fehler);
            }

            return $eingetragen;
        },
        static fn (string $pfad): bool => in_array($pfad, $dateien, true),
        static fn (string $exe): ?string => $versionen[$exe] ?? null,
        static fn (): ?string => $nssmPfad,
    ))->pruefe();

pruefe('Ausserhalb von Windows wird nichts geprüft',
    (new \App\Setup\WorkerDienst($web, '8.6.0', false, static fn (): ?string => $alt))->pruefe(), null);
pruefe('Ohne Dienst dieses Namens auch nicht', $dienst(null, [$neu]), null);

$weg = $dienst($alt, [$neu]);
pruefe('Ein fehlendes php.exe wird gemeldet', [$weg['ok'] ?? null, str_contains($weg['text'] ?? '', 'gibt es nicht mehr')],
    [false, true]);
pruefe('Mit dem Befehl auf das php.exe neben dem PHP des Updates',
    str_contains($weg['text'] ?? '', "\n$nssm set FoyerWorker Application \"$neu\"\n")
    && str_ends_with($weg['text'] ?? '', "\n$nssm restart FoyerWorker"), true);

// Ein blosses «nssm» fanden weder cmd noch PowerShell. Der Befehl nennt
// nssm.exe mit dem Pfad, unter dem der Dienst es startet, und sagt, wo er
// laeuft: ohne Leerzeichen im Pfad in beiden, mit Leerzeichen nur in cmd.
pruefe('Ohne Leerzeichen im Pfad: cmd oder PowerShell',
    str_contains($weg['text'] ?? '', 'in der Eingabeaufforderung oder in PowerShell:'), true);
$mitLeer = $dienst($alt, [$neu], [], null, 'C:\\Program Files\\NSSM\\nssm.exe');
pruefe('Mit Leerzeichen im Pfad in Anführungszeichen, nur für cmd', [
    str_contains($mitLeer['text'] ?? '', "\n\"C:\\Program Files\\NSSM\\nssm.exe\" set FoyerWorker Application \"$neu\"\n"),
    str_contains($mitLeer['text'] ?? '', '(cmd), nicht in PowerShell:'),
], [true, true]);
$ohneNssm = $dienst($alt, [$neu], [], null, null);
pruefe('Ist nssm.exe nicht zu finden, steht «nssm» da, mit Hinweis',
    str_contains($ohneNssm['text'] ?? '', "\nnssm set FoyerWorker Application \"$neu\"\n")
    && str_contains($ohneNssm['text'] ?? '', 'vollen Pfad zu nssm.exe'), true);
pruefe('Kein Komma oder «danach» hinter einem Befehl',
    preg_match('/(exe"|FoyerWorker)[,.]|danach/', $weg['text'] ?? '') === 0, true);

$anders = $dienst($alt, [$alt, $neu], [$alt => '8.5.12']);
pruefe('Eine andere PHP-Version wird gemeldet', [$anders['ok'] ?? null,
    str_contains($anders['text'] ?? '', 'startet PHP 8.5.12') && str_contains($anders['text'] ?? '', 'mit PHP 8.6.0')],
    [false, true]);

// Dieselbe Version in einem anderen Ordner ist kein Grund zur Meldung.
$gleich = $dienst('C:\\PHP\\php.exe', ['C:\\PHP\\php.exe', $neu], ['C:\\PHP\\php.exe' => '8.6.0']);
pruefe('Dieselbe Version passt, auch aus einem anderen Ordner', [$gleich['ok'] ?? null,
    str_contains($gleich['text'] ?? '', 'startet PHP 8.6.0')], [true, true]);

$kaputt = $dienst($alt, [$alt, $neu]);
pruefe('Ein php.exe, das nicht startet, wird gemeldet', [$kaputt['ok'] ?? null,
    str_contains($kaputt['text'] ?? '', 'nicht ausführen')], [false, true]);

$ohneZiel = $dienst($alt, []);
pruefe('Ohne php.exe neben dem PHP des Updates ein Platzhalter',
    str_contains($ohneZiel['text'] ?? '', '"<Pfad zu php.exe>"'), true);

$gesperrt = $dienst(null, [$neu], [], 'FEHLER: Zugriff verweigert');
pruefe('Lässt sich der Dienst nicht lesen, steht das da', [$gesperrt['ok'] ?? null,
    str_contains($gesperrt['text'] ?? '', 'Zugriff verweigert')
    && str_ends_with($gesperrt['text'] ?? '', "\n$nssm get FoyerWorker Application")], [false, true]);

// So gibt reg.exe den Wert aus; NSSM legt ihn als REG_EXPAND_SZ an.
putenv('FOYER_PROBE=C:\\Program Files');
pruefe('Die Ausgabe von reg.exe wird gelesen', \App\Setup\WorkerDienst::ausRegAusgabe(
    "\r\nHKEY_LOCAL_MACHINE\\SYSTEM\\CurrentControlSet\\Services\\FoyerWorker\\Parameters\r\n"
    . "    Application    REG_EXPAND_SZ    %FOYER_PROBE%\\php-8.6.0\\php.exe\r\n\r\n"), $neu);
pruefe('Ohne den Wert gibt es nichts', \App\Setup\WorkerDienst::ausRegAusgabe('FEHLER: nicht gefunden'), null);

// ImagePath eines NSSM-Dienstes: nssm.exe, mit Leerzeichen in Anfuehrungszeichen.
$image = static fn (string $wert): ?string => \App\Setup\WorkerDienst::ausImagePath(
    "\r\nHKEY_LOCAL_MACHINE\\SYSTEM\\CurrentControlSet\\Services\\FoyerWorker\r\n"
    . "    ImagePath    REG_EXPAND_SZ    $wert\r\n\r\n");
pruefe('nssm.exe aus ImagePath gelesen', [
    $image('C:\\Tools\\nssm.exe'),
    $image('"C:\\Program Files\\NSSM\\nssm.exe"'),
    $image('C:\\Program Files\\NSSM\\nssm.exe'),
    $image('%FOYER_PROBE%\\NSSM\\nssm.exe'),
], ['C:\\Tools\\nssm.exe', 'C:\\Program Files\\NSSM\\nssm.exe', 'C:\\Program Files\\NSSM\\nssm.exe',
    'C:\\Program Files\\NSSM\\nssm.exe']);
pruefe('Ohne ImagePath kein Pfad', \App\Setup\WorkerDienst::ausImagePath('FEHLER: nicht gefunden'), null);

// Der Aufruf selbst, mit dem PHP, das diesen Test ausfuehrt.
$versionVon = new ReflectionMethod(\App\Setup\WorkerDienst::class, 'versionVon');
pruefe('Die Version eines PHP wird erfragt', $versionVon->invoke(null, PHP_BINARY), PHP_VERSION);
pruefe('Ein Programm, das es nicht gibt, liefert keine', $versionVon->invoke(null, '/gibt/es/nicht/php'), null);

// Gemeldet wird beim Nachziehen der Datenbank, im Browser und in bin/update.php.
$system = (string) file_get_contents(dirname(__DIR__) . '/src/Web/Controller/SystemController.php');
$seite  = \App\Testing\Vorlage::lesen(dirname(__DIR__) . '/templates/settings/system.twig');
$cli    = (string) file_get_contents(dirname(__DIR__) . '/bin/update.php');
pruefe('Die Systemseite fragt beim Nachziehen nach',
    str_contains($system, 'WorkerDienst())->pruefe()') && str_contains($system, "'dienst'      => \$dienst"), true);
pruefe('Und zeigt die Meldung nach dem Update an',
    substr_count($seite, ".dienst.ok ? 'ok' : 'fehler'"), 2);
pruefe('bin/update.php fragt ebenso', str_contains($cli, 'WorkerDienst())->pruefe()'), true);

// Die Meldungen eines Updates stehen ganz da, nicht mit «…» abgeschnitten:
// gerade am Ende steht der Befehl.
$css = (string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css');
pruefe('Das Protokoll des Updates bricht um statt abzuschneiden', [
    str_contains($seite, 'id="updateprotokoll" class="rows rows--protokoll"'),
    preg_match('/\.rows--protokoll \.row__title \{[^}]*white-space: pre-line[^}]*\}/', $css) === 1,
    preg_match('/\.rows--protokoll \.row__title \{[^}]*overflow: visible[^}]*\}/', $css) === 1,
], [true, true, true]);

echo "\n";
printf("%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);

exit($gescheitert === 0 ? 0 : 1);
