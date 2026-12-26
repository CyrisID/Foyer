<?php

declare(strict_types=1);

/**
 * Wandelt Dateien mit Dolby Vision 5 nach HDR10 um (siehe App\Media\Umwandlung).
 *
 * Gestartet von der Aufgabe ConvertVideos, als eigener Prozess neben dem
 * Worker: eine Umwandlung dauert Stunden, und der Worker arbeitet seine
 * Auftraege nacheinander ab. Der Laeufer nimmt sich die wartenden Auftraege
 * einen nach dem anderen und endet, wenn keiner mehr da ist. Ein zweiter
 * Aufruf, waehrend einer rechnet, endet sofort.
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Media\Umwandlung;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);

if (!is_file($root . '/config/config.php')) {
    fwrite(STDERR, "Es gibt keine Konfigurationsdatei unter $root/config/config.php." . PHP_EOL);
    exit(1);
}

$settings = require $root . '/config/config.php';
date_default_timezone_set($settings['app']['timezone'] ?? 'Europe/Berlin');

$database = new Database($settings['db']);
$config   = new Config($database, $root . '/config/config.php');
$logger   = new Logger($database, 'ConvertVideos', echoToStdout: true);
Logger::setzeSchwelle($config->setting('log_level'));

exit((new Umwandlung($database, $config, $logger, $root))->arbeite());
