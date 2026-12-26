<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;

/**
 * Duenne PDO-Huelle. Bewusst kein ORM: die Abfragen dieser Anwendung sind
 * mengenorientiert und werden von einem ORM eher verschleiert als vereinfacht.
 */
final class Database
{
    private PDO $pdo;

    /** @var array{host:string,port:int,name:string,user:string,password:string} */
    private array $settings;

    private bool $inTransaktion = false;

    /** Der Versatz, auf den die Verbindung zuletzt gestellt wurde, etwa «+02:00». */
    private string $versatz = '';

    /** @param array{host:string,port:int,name:string,user:string,password:string} $settings */
    public function __construct(array $settings)
    {
        $this->settings = $settings;
        $this->verbinde();
    }

    private function verbinde(): void
    {
        $settings = $this->settings;

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $settings['host'],
            $settings['port'],
            $settings['name']
        );

        $this->pdo = new PDO($dsn, $settings['user'], $settings['password'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);

        $this->gleicheUhrenAb();
    }

    /**
     * Baut die Verbindung neu auf, wenn sie weggebrochen ist.
     *
     * Ohne das laeuft der Worker nach jedem Neustart der Datenbank endlos
     * leer weiter: PDO stellt eine verlorene Verbindung nicht von selbst
     * wieder her, und der Dienst wuerde nur noch jede Sekunde denselben Fehler
     * protokollieren, ohne je wieder zu arbeiten.
     *
     * In einer Transaktion wird nicht erneut versucht. Sie ist mit der
     * Verbindung ohnehin verloren; die halbe Arbeit einfach zu wiederholen
     * waere gefaehrlicher als der Fehler.
     */
    private function istVerbindungWeg(\PDOException $fehler): bool
    {
        if ($this->inTransaktion) {
            return false;
        }

        $text = $fehler->getMessage();

        foreach (['server has gone away', 'Lost connection', 'Error while sending', 'no connection'] as $muster) {
            if (stripos($text, $muster) !== false) {
                return true;
            }
        }

        return in_array($fehler->getCode(), ['2006', '2013', 'HY000'], true)
            && str_contains($text, 'MySQL server');
    }

    /**
     * Bringt die Uhr der Verbindung mit der von PHP zur Deckung.
     *
     * Ohne das laufen zwei Uhren nebeneinander: dreizehn Stellen schreiben
     * Zeitpunkte mit date() aus PHP, vierundzwanzig vergleichen sie gegen
     * NOW() oder CURDATE() der Datenbank. Steht der Server auf UTC und PHP auf
     * Europe/Berlin, liegt jeder von PHP geschriebene Zeitpunkt aus Sicht der
     * Datenbank zwei Stunden in der Zukunft. Der Zeitplaner haelt seine
     * Aufgaben dann zwei Stunden lang fuer gerade erst gelaufen und ruehrt sich
     * nicht mehr; Sitzungen leben zwei Stunden zu lang; und eine Folge, die
     * heute laeuft, gilt kurz vor Mitternacht als noch nicht gesendet.
     *
     * Gesetzt wird der Zahlenversatz und kein Zonenname, weil dafuer auf dem
     * Server die Zeitzonentabellen geladen sein muessten, was selten der Fall
     * ist.
     *
     * Der Versatz gilt nicht fuer immer. Bis 0.8.10 wurde er nur beim
     * Verbindungsaufbau bestimmt, und der Worker laeuft bis zu einen Tag. Nach
     * der Umstellung auf Winterzeit stand seine Verbindung weiter auf +02:00,
     * date() aber auf +01:00: jede Aufgabe mit hoechstens sechzig Minuten Takt
     * war bei jedem Durchlauf faellig, und der Worker arbeitete sie bis zu
     * seinem Neustart ohne Pause ab. Im Fruehjahr umgekehrt: was die
     * Oberflaeche einreihte, lag fuer ihn eine Stunde in der Zukunft. Deshalb
     * sieht execute() vor jeder Anweisung nach, ob sich der Versatz geaendert
     * hat — das kostet einen Aufruf von date().
     */
    private function gleicheUhrenAb(): void
    {
        $versatz = date('P');

        // Auch bei einem Fehlschlag merken: sonst versuchte es jede weitere
        // Anweisung erneut, und das Fehlerprotokoll liefe voll.
        $this->versatz = $versatz;

        try {
            $this->pdo->exec("SET time_zone = '$versatz'");
        } catch (\PDOException $fehler) {
            // Darf die Anwendung nicht aufhalten. Steht der Server ohnehin auf
            // derselben Zone, aendert sich dadurch nichts.
            error_log('Zeitzone der Verbindung nicht gesetzt: ' . $fehler->getMessage());
        }
    }

    /** @param list<mixed> $params */
    public function execute(string $sql, array $params = []): PDOStatement
    {
        if (date('P') !== $this->versatz) {
            $this->gleicheUhrenAb();
        }

        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);

            return $statement;
        } catch (\PDOException $fehler) {
            if (!$this->istVerbindungWeg($fehler)) {
                throw $fehler;
            }

            $this->verbinde();

            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);

            return $statement;
        }
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->execute($sql, $params)->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        return $this->execute($sql, $params)->fetchAll();
    }

    /** @param list<mixed> $params */
    public function scalar(string $sql, array $params = []): mixed
    {
        $value = $this->execute($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * Wie all(), aber nach der ersten Spalte geschluesselt.
     *
     * Gedacht fuer den Fall, dass zu einer Seite von Zeilen Kennzahlen in
     * einem Zug nachgeladen werden und anschliessend zugeordnet werden
     * muessen.
     *
     * @param list<mixed> $params
     * @return array<int|string, array<string, mixed>>
     */
    public function keyed(string $sql, array $params = []): array
    {
        $ergebnis = [];

        foreach ($this->all($sql, $params) as $zeile) {
            $schluessel = reset($zeile);
            $ergebnis[is_int($schluessel) || is_string($schluessel) ? $schluessel : (string) $schluessel] = $zeile;
        }

        return $ergebnis;
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>
     */
    public function keyValue(string $sql, array $params = []): array
    {
        $out = [];

        foreach ($this->all($sql, $params) as $row) {
            $values     = array_values($row);
            $out[(string) $values[0]] = $values[1] ?? null;
        }

        return $out;
    }

    /** @param array<string, mixed> $data */
    public function insert(string $table, array $data): int
    {
        $columns      = array_keys($data);
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $columnList   = implode(', ', array_map(static fn (string $c): string => "`$c`", $columns));

        $this->execute("INSERT INTO `$table` ($columnList) VALUES ($placeholders)", array_values($data));

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data
     * @param list<mixed>          $whereParams
     */
    public function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $assignments = implode(', ', array_map(
            static fn (string $c): string => "`$c` = ?",
            array_keys($data)
        ));

        return $this->execute(
            "UPDATE `$table` SET $assignments WHERE $where",
            [...array_values($data), ...$whereParams]
        )->rowCount();
    }

    public function transaction(callable $work): mixed
    {
        $this->pdo->beginTransaction();
        $this->inTransaktion = true;

        try {
            $result = $work($this);
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $error) {
            // Ist die Verbindung weg, gibt es nichts mehr zurueckzurollen.
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $error;
        } finally {
            $this->inTransaktion = false;
        }
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }
}
