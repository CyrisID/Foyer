<?php

declare(strict_types=1);

namespace App\Task;

use App\Core\Database;

/**
 * Auftragswarteschlange in MariaDB. Der Web-Prozess stellt Auftraege ein, der
 * Worker-Dienst arbeitet sie ab. Damit braucht die Anwendung keine
 * Zwischenschicht wie Redis.
 */
final class CommandQueue
{
    /** So oft darf der Dienst waehrend desselben Auftrags enden, dann ist Schluss. */
    private const ABBRUECHE = 3;

    /** @var list<string> Aufgaben, die recoverStaleCommands() aufgegeben hat */
    public array $aufgegeben = [];

    /** So beschriftet spaeter() einen zurueckgestellten Auftrag. */
    public const WARTET = 'wartet bis ';

    /**
     * Ist der Auftrag an der Reihe? Als SQL-Bedingung, fuer die Warteschlange
     * und fuer alle Anzeigen, die zwischen «laeuft» und «wartet» trennen.
     *
     * Zurueckgestellt ist nur, was spaeter() beschriftet hat. Ein anderer
     * Auftrag mit queued_at in der Zukunft ist ein Ueberbleibsel einer
     * zurueckgesprungenen Uhr (Ende der Sommerzeit) und ist sofort dran.
     */
    public const AN_DER_REIHE = "(queued_at <= NOW() OR COALESCE(message, '') NOT LIKE 'wartet bis %')";

    /** Das Gegenstueck: fuer spaeter eingereiht und noch nicht dran. */
    public const ZURUECKGESTELLT = "(queued_at > NOW() AND message LIKE 'wartet bis %')";

    public function __construct(private readonly Database $database)
    {
    }

    /** @param array<string, mixed> $body */
    public function push(string $name, array $body = [], int $priority = 2, string $source = 'manual'): int
    {
        // Denselben Auftrag nicht doppelt einreihen, solange er noch wartet.
        //
        // Verglichen wird mit derselben Schreibweise, mit der eingetragen
        // wird. Hier stand json_encode() ohne JSON_UNESCAPED_UNICODE: ein
        // Rumpf mit «ü» stand als \u00fc zum Vergleich und als ü in der
        // Tabelle, und derselbe Auftrag lief zweimal.
        $existing = $this->database->scalar(
            'SELECT id FROM command WHERE name = ? AND status = ? AND body <=> ? LIMIT 1',
            [$name, 'queued', $body === [] ? null : json_encode($body, JSON_UNESCAPED_UNICODE)]
        );

        if ($existing !== null) {
            return (int) $existing;
        }

        return $this->database->insert('command', [
            'name'           => $name,
            'body'           => $body === [] ? null : json_encode($body, JSON_UNESCAPED_UNICODE),
            'priority'       => $priority,
            'trigger_source' => $source,
        ]);
    }

    /**
     * Einen Auftrag fuer spaeter einreihen.
     *
     * Gebraucht, wenn ein Auftrag gerade nicht sinnvoll laufen kann, der Grund
     * aber absehbar endet: ein Indexer ist fuer ein paar Minuten ausgesetzt,
     * oder sein Kontingent wird zu einer bekannten Stunde wieder frei. Bisher
     * fiel eine gezielte Suche dann einfach aus — gemeldet als «Kein Indexer
     * eingerichtet» — und wartete bis zum naechsten planmaessigen Lauf, bis
     * zu zwoelf Stunden spaeter.
     *
     * Es gibt dafuer keine eigene Spalte. «queued_at» in der Zukunft heisst
     * «eingereiht ab»; claimNext() nimmt nur, was schon an der Reihe ist. So
     * braucht es keine Schemaaenderung, und ein Worker mit altem Code, der
     * kurz nach einem Update noch laeuft, scheitert an nichts — er nimmt den
     * Auftrag schlimmstenfalls etwas zu frueh.
     *
     * @param array<string, mixed> $body
     * @param string $ab Zeitpunkt aus der Datenbank (Y-m-d H:i:s), nicht aus
     *                   PHP: verglichen wird mit NOW() der Datenbank.
     */
    public function spaeter(string $name, array $body, string $ab, int $priority = 2): int
    {
        $rumpf = json_encode($body, JSON_UNESCAPED_UNICODE);

        $existing = $this->database->scalar(
            'SELECT id FROM command WHERE name = ? AND status = ? AND body <=> ? LIMIT 1',
            [$name, 'queued', $rumpf]
        );

        if ($existing !== null) {
            return (int) $existing;
        }

        return $this->database->insert('command', [
            'name'           => $name,
            'body'           => $rumpf,
            'priority'       => $priority,
            'trigger_source' => 'system',
            'queued_at'      => $ab,
            'message'        => self::WARTET . (substr($ab, 0, 10) === date('Y-m-d')
                ? substr($ab, 11, 5)
                : date('d.m. H:i', (int) strtotime($ab))),
        ]);
    }

    /**
     * Setzt Auftraege zurueck, die beim letzten Lauf mittendrin abgebrochen
     * wurden. Unter Windows beendet der Dienstmanager den Prozess hart, ein
     * laufender Auftrag bekommt davon nichts mit und bliebe sonst fuer immer
     * auf "started" stehen.
     *
     * Aber nicht endlos: bringt ein Auftrag den Dienst jedes Mal zu Fall, etwa
     * weil ihm der Speicher ausgeht, kam er nach jedem Neustart wieder als
     * erster dran, und nichts anderes lief mehr. Beim dritten Mal wird er
     * aufgegeben. Gezaehlt wird in einer Datei neben den Sperren; laesst sie
     * sich nicht schreiben, bleibt es beim Wiederholen.
     *
     * @return int Anzahl der zurueckgesetzten Auftraege
     */
    public function recoverStaleCommands(): int
    {
        $ablage = dirname(__DIR__, 2) . '/var/abbrueche.json';
        $bisher = json_decode((string) @file_get_contents($ablage), true);
        $bisher = is_array($bisher) ? $bisher : [];
        $merken = [];
        $wieder = 0;

        foreach ($this->database->all('SELECT id, name FROM command WHERE status = ?', ['started']) as $auftrag) {
            $id  = (int) $auftrag['id'];
            $mal = (int) ($bisher[$id] ?? 0) + 1;

            if ($mal >= self::ABBRUECHE) {
                $this->aufgegeben[] = (string) $auftrag['name'];
                $this->fail($id, new \RuntimeException(sprintf(
                    'Der Hintergrunddienst wurde bei diesem Auftrag %d-mal beendet; er wird nicht noch einmal versucht.',
                    $mal
                )));

                continue;
            }

            $merken[$id] = $mal;

            // Gekuerzt: die Spalte fasst 512 Zeichen. Passte der Zusatz nicht
            // mehr hinein, scheiterte das UPDATE und mit ihm jeder Neustart.
            $wieder += $this->database->execute(
                'UPDATE command
                    SET status = ?, progress = 0,
                        message = CONCAT(LEFT(COALESCE(message, \'\'), 450), \' (nach Neustart erneut eingereiht)\')
                  WHERE id = ?',
                ['queued', $id]
            )->rowCount();
        }

        $merken === [] ? @unlink($ablage) : @file_put_contents($ablage, (string) json_encode($merken));

        return $wieder;
    }

    /** Wann zuletzt ein Auftrag begann oder endete; null, wenn es noch keinen gab. */
    public function zuletztTaetig(): ?string
    {
        // Je Zustand ein MAX ueber den Index (status, ended_at) statt eines
        // Ausdrucks ueber alle Zeilen: die Tabelle hat sechzigtausend davon,
        // und die alte Fassung las jede einzelne (21 ms gegen 0,4 ms).
        $letzter = (string) $this->database->scalar(
            "SELECT GREATEST(
                    COALESCE((SELECT MAX(ended_at) FROM command WHERE status = 'completed'), '1000-01-01'),
                    COALESCE((SELECT MAX(ended_at) FROM command WHERE status = 'failed'), '1000-01-01'),
                    COALESCE((SELECT MAX(ended_at) FROM command WHERE status = 'aborted'), '1000-01-01'),
                    COALESCE((SELECT MAX(started_at) FROM command WHERE status = 'started'), '1000-01-01'))"
        );

        return $letzter === '' || str_starts_with($letzter, '1000-01-01') ? null : $letzter;
    }

    /**
     * Stellt einen bereits angenommenen Auftrag zurueck in die Warteschlange.
     *
     * Gedacht fuer den Fall, dass nicht der Auftrag das Problem ist, sondern
     * der Worker: laeuft er noch mit dem Code von vor einem Update, kennt er
     * neue Aufgaben nicht. Ihn scheitern zu lassen waere falsch — er ist in
     * Ordnung und soll gleich noch einmal drankommen, nur eben von einem
     * Worker mit dem aktuellen Code.
     */
    public function requeue(int $commandId, string $grund): void
    {
        $this->database->execute(
            'UPDATE command SET status = ?, progress = 0, started_at = NULL, message = ? WHERE id = ?',
            ['queued', $grund, $commandId]
        );
    }

    /**
     * Holt den naechsten Auftrag und markiert ihn als gestartet. Das UPDATE mit
     * LIMIT 1 wirkt als Sperre, falls doch einmal zwei Worker laufen.
     *
     * @return array<string, mixed>|null
     */
    public function claimNext(): ?array
    {
        return $this->database->transaction(function (Database $db): ?array {
            // Nur, was schon an der Reihe ist: ein Auftrag mit queued_at in
            // der Zukunft ist fuer spaeter eingereiht (siehe spaeter()).
            //
            // Aber nur dann. Springt die Uhr am Ende der Sommerzeit eine
            // Stunde zurueck, liegt alles, was kurz vorher eingereiht wurde,
            // ebenfalls in der Zukunft — und blockierte als wartender Auftrag
            // jede neue Einreihung derselben Aufgabe, eine Stunde lang.
            // Zurueckgestellt ist nur, was spaeter() so beschriftet hat.
            $row = $db->one(
                'SELECT * FROM command WHERE status = ? AND ' . self::AN_DER_REIHE . '
              ORDER BY priority ASC, queued_at ASC LIMIT 1 FOR UPDATE',
                ['queued']
            );

            if ($row === null) {
                return null;
            }

            $db->update('command', [
                'status'     => 'started',
                'started_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$row['id']]);

            return $row;
        });
    }

    public function complete(int $commandId, int $durationMs, ?string $name = null): void
    {
        // Der Worker kennt den Namen; nachgeschlagen wird nur fuer andere Aufrufer.
        $name ??= (string) $this->database->scalar('SELECT name FROM command WHERE id = ?', [$commandId]);

        $this->database->update('command', [
            'status'   => 'completed',
            'progress' => 100,
            'ended_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$commandId]);

        // Die Dauer gehoert an die geplante Aufgabe, nicht an den einzelnen
        // Auftrag: dort steht sie auf der Systemseite und laesst erkennen, ob
        // etwas ueber die Zeit langsamer wird. started_at und ended_at haben
        // nur Sekundenaufloesung und taugen dafuer nicht.
        $this->database->execute(
            'UPDATE scheduled_task SET last_duration_ms = ? WHERE name = ?',
            [$durationMs, $name]
        );
    }

    public function fail(int $commandId, \Throwable $error): void
    {
        $this->database->update('command', [
            'status'    => 'failed',
            // Bereinigt und nach Zeichen gekuerzt: ein zerschnittenes
            // Umlaut-Byte oder fremd codierter Text liess das UPDATE im
            // strengen Modus scheitern, und der Auftrag blieb bis zum Neustart
            // des Workers auf «started».
            'message'   => mb_substr(mb_scrub($error->getMessage(), 'UTF-8'), 0, 500),
            'exception' => $error->getTraceAsString(),
            'ended_at'  => date('Y-m-d H:i:s'),
        ], 'id = ?', [$commandId]);
    }
}
