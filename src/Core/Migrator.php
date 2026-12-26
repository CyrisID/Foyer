<?php

declare(strict_types=1);

namespace App\Core;


/**
 * Führt Migrationen aus db/migrations aus.
 *
 * Erstinstallation und Update laufen bewusst über denselben Weg: die
 * Installation ist einfach eine Migration ab Stand 0. Damit gibt es keinen
 * zweiten Codepfad, der beim Update auseinanderlaufen könnte, und ein frisch
 * installiertes System hat garantiert dasselbe Schema wie ein gewachsenes.
 */
final class Migrator
{
    public function __construct(
        private readonly Database $database,
        private readonly string $migrationPath,
    ) {
    }

    /** Erreichter Stand. 0 bedeutet: noch nichts angelegt. */
    public function currentVersion(): int
    {
        try {
            $value = $this->database->scalar('SELECT value FROM config WHERE name = ?', ['schema_version']);
        } catch (\Throwable) {
            return 0; // Tabelle config gibt es noch nicht.
        }

        return $value === null ? 0 : (int) $value;
    }

    /**
     * @return list<array{version:int, name:string, path:string}>
     */
    public function pending(): array
    {
        $current = $this->currentVersion();
        $pending = [];

        foreach ($this->allMigrations() as $migration) {
            if ($migration['version'] > $current) {
                $pending[] = $migration;
            }
        }

        return $pending;
    }

    public function latestAvailable(): int
    {
        $all = $this->allMigrations();

        return $all === [] ? 0 : (int) end($all)['version'];
    }

    /**
     * Führt alle ausstehenden Migrationen aus.
     *
     * @param callable(string):void|null $report Fortschrittsmeldung je Schritt
     * @return list<string> Namen der ausgeführten Migrationen
     */
    public function migrate(?callable $report = null): array
    {
        $say     = $report ?? static function (string $message): void {};
        $applied = [];

        foreach ($this->pending() as $migration) {
            $say("Migration {$migration['name']} wird ausgeführt.");

            $sql = file_get_contents($migration['path']);

            if ($sql === false) {
                throw new \RuntimeException("Migration {$migration['name']} ist nicht lesbar.");
            }

            $this->runScript($sql, $migration['name']);
            $this->setVersion($migration['version']);

            $applied[] = $migration['name'];
        }

        return $applied;
    }

    /**
     * MariaDB kann DDL nicht zurückrollen. Eine fehlgeschlagene Migration
     * hinterlässt daher einen Zwischenstand, den nur die nächste Migration
     * bereinigen kann. Deshalb bricht der Lauf beim ersten Fehler ab und die
     * Versionsnummer bleibt auf dem letzten vollständigen Stand stehen.
     */
    private function runScript(string $sql, string $name): void
    {
        $pdo = $this->database->pdo();

        foreach ($this->splitStatements($sql) as $index => $statement) {
            try {
                $pdo->exec($statement);
            } catch (\PDOException $error) {
                throw new \RuntimeException(
                    sprintf('Migration %s brach bei Anweisung %d ab: %s', $name, $index + 1, $error->getMessage()),
                    0,
                    $error
                );
            }
        }
    }

    /**
     * Zerlegt ein SQL-Skript in einzelne Anweisungen. Semikolons innerhalb von
     * Zeichenketten und Kommentaren dürfen dabei nicht trennen.
     *
     * @return list<string>
     */
    private function splitStatements(string $sql): array
    {
        $statements = [];
        $buffer     = '';
        $inString   = null;
        $length     = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($inString === null) {
                // Zeilenkommentar überspringen
                if (($char === '-' && $next === '-') || $char === '#') {
                    $end     = strpos($sql, "\n", $i);
                    $i       = $end === false ? $length : $end;
                    $buffer .= "\n";
                    continue;
                }

                // Blockkommentar überspringen
                if ($char === '/' && $next === '*') {
                    $end = strpos($sql, '*/', $i + 2);
                    $i   = $end === false ? $length : $end + 1;
                    continue;
                }

                if ($char === "'" || $char === '"' || $char === '`') {
                    $inString = $char;
                } elseif ($char === ';') {
                    $trimmed = trim($buffer);

                    if ($trimmed !== '') {
                        $statements[] = $trimmed;
                    }

                    $buffer = '';
                    continue;
                }
            } elseif ($char === '\\') {
                // Maskiertes Zeichen mitnehmen, ohne es zu deuten.
                $buffer .= $char . $next;
                $i++;
                continue;
            } elseif ($char === $inString) {
                $inString = null;
            }

            $buffer .= $char;
        }

        $trimmed = trim($buffer);

        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }

    private function setVersion(int $version): void
    {
        $this->database->execute(
            'INSERT INTO config (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            ['schema_version', (string) $version]
        );
    }

    /**
     * @return list<array{version:int, name:string, path:string}>
     */
    private function allMigrations(): array
    {
        $files = glob($this->migrationPath . '/[0-9][0-9][0-9]_*.sql') ?: [];
        sort($files, SORT_STRING);

        $migrations = [];

        foreach ($files as $file) {
            $name = basename($file);

            $migrations[] = [
                'version' => (int) substr($name, 0, 3),
                'name'    => $name,
                'path'    => $file,
            ];
        }

        return $migrations;
    }
}
