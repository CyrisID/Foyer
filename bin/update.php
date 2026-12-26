<?php

declare(strict_types=1);

/**
 * Update auf der Kommandozeile.
 *
 *   php bin\update.php            zeigt an, was anliegt
 *   php bin\update.php --run      führt Sicherung und Migrationen aus
 *   php bin\update.php --backup   sichert nur
 *
 * Vor dem Lauf den Worker-Dienst anhalten, damit keine Aufgabe mitten in einer
 * Schemaänderung schreibt:
 *   nssm stop FoyerWorker
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Database;
use App\Core\Version;
use App\Setup\Updater;

if (PHP_SAPI !== 'cli') {
    exit("Das Update läuft ausschließlich auf der Kommandozeile.\n");
}

$root = dirname(__DIR__);

if (!is_file($root . '/config/config.php')) {
    exit("Es gibt noch keine Installation. Rufe zuerst install.php im Browser auf.\n");
}

$settings = require $root . '/config/config.php';
date_default_timezone_set($settings['app']['timezone'] ?? 'Europe/Berlin');

$updater = new Updater(new Database($settings['db']), $root);
$options = $argv ?? [];

$installedSchema = $updater->installedSchema();
$availableSchema = $updater->availableSchema();

echo "Foyer " . Version::APP . "\n";
echo str_repeat('-', 44) . "\n";
printf("Programm   installiert %-8s  Paket %s\n", $updater->installedApp(), Version::APP);
printf("Schema     installiert %-8d  Paket %d\n", $installedSchema, $availableSchema);
echo "\n";

// Startet der Worker-Dienst dasselbe PHP wie dieses Update? Nach einem
// PHP-Update in einen neuen Ordner zeigt er sonst ins Leere.
$dienst = (new \App\Setup\WorkerDienst())->pruefe();

if ($dienst !== null) {
    echo ($dienst['ok'] ? '' : 'ACHTUNG: ') . str_replace("\n", "\n  ", $dienst['text']) . "\n\n";
}

if (in_array('--backup', $options, true)) {
    echo "Sichere Datenbank ...\n";
    echo 'Fertig: ' . $updater->backup() . "\n";
    exit(0);
}

if (!$updater->updateAvailable()) {
    echo "Alles aktuell, nichts zu tun.\n";
    exit(0);
}

if (!in_array('--run', $options, true)) {
    echo "Ein Update steht an. Zum Ausführen:\n\n    php bin\\update.php --run\n\n";
    echo "Die Datenbank wird dabei vorher automatisch gesichert.\n";
    exit(0);
}

try {
    $result = $updater->run(static function (string $message): void {
        echo '  ' . $message . "\n";
    });

    echo "\n";

    if ($result['migrations'] === []) {
        echo "Keine Schemaänderung nötig.\n";
    } else {
        echo "Ausgeführt:\n";
        foreach ($result['migrations'] as $migration) {
            echo "  - $migration\n";
        }
    }

    echo "\nWorker wieder starten:  nssm start FoyerWorker\n";
    exit(0);
} catch (\Throwable $error) {
    echo "\nUPDATE ABGEBROCHEN\n";
    echo $error->getMessage() . "\n\n";
    echo "Die Sicherung liegt unter var\\backup. Der Schemastand blieb auf dem\n";
    echo "letzten vollständig ausgeführten Schritt stehen.\n";
    exit(1);
}
