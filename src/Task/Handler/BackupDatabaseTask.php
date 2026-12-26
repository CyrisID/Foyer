<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Setup\Updater;
use App\Task\AbstractTask;
use App\Task\TaskProgress;

/**
 * Sichert die Datenbank nach Zeitplan.
 *
 * Die eigentliche Arbeit macht der Updater, der dieselbe Sicherung vor jeder
 * Schemaaenderung anlegt. Sie kommt ohne mysqldump aus, weil sich auf einem
 * Windows-Server nicht darauf verlassen laesst, dass es im Pfad liegt.
 */
final class BackupDatabaseTask extends AbstractTask
{

    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        $progress->report(10, 'Sicherung läuft');

        $wurzel  = dirname(__DIR__, 3);
        $updater = new Updater($this->database, $wurzel);

        try {
            $datei = $updater->backup();
        } catch (\Throwable $fehler) {
            $this->logger->error('Sicherung fehlgeschlagen: ' . $fehler->getMessage());

            throw $fehler;
        }

        $groesse = is_file($datei) ? (int) filesize($datei) : 0;

        $meldung = sprintf('%s angelegt, %.1f MB.', basename($datei), $groesse / 1024 ** 2);

        $progress->report(100, $meldung);
        $this->logger->info("Sicherung: $meldung");
    }
}
