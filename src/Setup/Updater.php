<?php

declare(strict_types=1);

namespace App\Setup;

use App\Core\Database;
use App\Core\Migrator;
use App\Core\Version;

/**
 * Update einer bestehenden Installation.
 *
 * Reihenfolge ist bewusst: erst sichern, dann migrieren, dann Cache leeren.
 * MariaDB kann DDL nicht zurückrollen, die Sicherung ist deshalb der einzige
 * echte Rückweg und darf nie übersprungen werden.
 */
final class Updater
{
    /**
     * Dateien, die frühere Fassungen mitbrachten und die es nicht mehr gibt.
     *
     * Beim Paketupdate räumt der Updater der *alten* Fassung auf, und der kennt
     * nur seine eigenen Ordner (src, templates, bin, public/assets). Was
     * ausserhalb davon entfallen ist, entfernt deshalb dieser Schritt — er
     * läuft schon mit dem neuen Stand.
     */
    private const ENTFALLEN = [
        // Die Werkzeuge fuer eine eigenstaendige HTML-Vorschau, entfallen mit
        // 0.8.12: weder ein Test noch die Anleitung rief sie auf.
        'tests/build_preview.py',
        'tests/fetch_pages.sh',
    ];

    public function __construct(
        private readonly Database $database,
        private readonly string $rootPath,
    ) {
    }

    public function installedSchema(): int
    {
        return $this->migrator()->currentVersion();
    }

    public function availableSchema(): int
    {
        return $this->migrator()->latestAvailable();
    }

    public function installedApp(): string
    {
        return (string) ($this->database->scalar('SELECT value FROM config WHERE name = ?', ['app_version'])
            ?? '0.0.0');
    }

    public function updateAvailable(): bool
    {
        // Jede Abweichung, nicht nur eine kleinere Nummer: mit 0.8.35 begann
        // die Zaehlung neu, und eine vorher eingetragene hoehere Nummer waere
        // sonst fuer immer «neuer» als das Programm.
        return $this->installedSchema() < $this->availableSchema()
            || $this->installedApp() !== Version::APP;
    }

    /**
     * @param callable(string):void|null $report
     * @return array{backup:?string, migrations:list<string>, from:int, to:int}
     */
    public function run(?callable $report = null, bool $skipBackup = false): array
    {
        $say  = $report ?? static function (string $message): void {};
        $from = $this->installedSchema();
        $to   = $this->availableSchema();

        $backup = null;

        if (!$skipBackup && $from < $to) {
            $say('Datenbank wird gesichert.');
            $backup = $this->backup();
            $say("Sicherung liegt unter $backup.");
        }

        $say($from === $to ? 'Schema ist aktuell.' : "Schema $from wird auf $to gehoben.");
        $migrations = $this->migrator()->migrate($say);

        $say('Vorlagen-Cache wird geleert.');
        self::cacheLeeren($this->rootPath);

        $this->database->execute(
            'INSERT INTO config (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            ['app_version', Version::APP]
        );

        $entfernt = $this->entfalleneEntfernen();

        if ($entfernt !== []) {
            $say('Entfallene Dateien entfernt: ' . implode(', ', $entfernt) . '.');
        }

        // Nach einem Update kann sich die Auslegung von Release-Namen geändert
        // haben. Ein Neuaufbau der Bibliothek erzwingen wir aber nicht, das
        // entscheidet der Betreiber selbst.
        $say('Update abgeschlossen.');

        return ['backup' => $backup, 'migrations' => $migrations, 'from' => $from, 'to' => $to];
    }

    /** @return list<string> was tatsächlich entfernt wurde */
    private function entfalleneEntfernen(): array
    {
        $entfernt = [];

        foreach (self::ENTFALLEN as $relativ) {
            $pfad = $this->rootPath . '/' . $relativ;

            if (is_file($pfad) && @unlink($pfad)) {
                $entfernt[] = $relativ;
            }
        }

        return $entfernt;
    }

    /**
     * Sicherung ohne mysqldump, damit der Updater nicht davon abhängt, dass die
     * MariaDB-Werkzeuge im PATH des Dienstkontos liegen.
     */
    public function backup(): string
    {
        $directory = $this->rootPath . '/var/backup';

        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException("Sicherungsordner $directory konnte nicht angelegt werden.");
        }

        $file   = $directory . '/' . date('Y-m-d_His') . '_schema-' . $this->installedSchema() . '.sql';
        $handle = fopen($file, 'wb');

        if ($handle === false) {
            throw new \RuntimeException("Sicherungsdatei $file konnte nicht geschrieben werden.");
        }

        $pdo = $this->database->pdo();

        fwrite($handle, "-- Sicherung vom " . date('d.m.Y H:i') . "\n");
        fwrite($handle, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");

        $tables = $this->database->all('SHOW TABLES');

        foreach ($tables as $row) {
            $table = (string) array_values($row)[0];

            $create = $this->database->one("SHOW CREATE TABLE `$table`");
            fwrite($handle, "DROP TABLE IF EXISTS `$table`;\n" . ($create['Create Table'] ?? '') . ";\n\n");

            $statement = $pdo->query("SELECT * FROM `$table`");

            if ($statement === false) {
                continue;
            }

            while ($record = $statement->fetch(\PDO::FETCH_ASSOC)) {
                $columns = implode(', ', array_map(static fn (string $c): string => "`$c`", array_keys($record)));
                $values  = implode(', ', array_map(
                    static fn (mixed $v): string => $v === null ? 'NULL' : $pdo->quote((string) $v),
                    array_values($record)
                ));

                fwrite($handle, "INSERT INTO `$table` ($columns) VALUES ($values);\n");
            }

            fwrite($handle, "\n");
        }

        fwrite($handle, "SET FOREIGN_KEY_CHECKS = 1;\n");
        fclose($handle);

        $this->pruneBackups($directory);

        return $file;
    }

    /** Ältere Sicherungen aufräumen, die letzten zehn bleiben liegen. */
    private function pruneBackups(string $directory, int $keep = 10): void
    {
        $files = glob($directory . '/*.sql') ?: [];

        if (count($files) <= $keep) {
            return;
        }

        usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
        }
    }

    /**
     * Leert den Zwischenspeicher, ausser den Bildern. Fuer den Schemanachzug
     * hier und fuer den Paket-Updater nach dem Tausch der Dateien.
     *
     * Die uebersetzten Vorlagen muessen weg, sonst laeuft nach einem Update
     * die alte Fassung weiter. Die Bilder unter var/cache/bilder haengen
     * dagegen an Plex-Pfaden, nicht an der Programmfassung: sie mitzuloeschen
     * hiesse, nach jedem Update den halben Bestand neu vom Plex-Server zu
     * holen. Bis 0.8.29 stand das zweimal da, einmal je Updater.
     */
    public static function cacheLeeren(string $wurzel): void
    {
        $cache = $wurzel . '/var/cache';

        if (!is_dir($cache)) {
            return;
        }

        foreach (glob($cache . '/*') ?: [] as $eintrag) {
            if (basename($eintrag) === 'bilder') {
                continue;
            }

            if (!is_dir($eintrag)) {
                @unlink($eintrag);
                continue;
            }

            $lauf = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($eintrag, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($lauf as $tiefer) {
                $tiefer->isDir() ? @rmdir($tiefer->getPathname()) : @unlink($tiefer->getPathname());
            }

            @rmdir($eintrag);
        }
    }

    private function migrator(): Migrator
    {
        return new Migrator($this->database, $this->rootPath . '/db/migrations');
    }
}
