<?php

declare(strict_types=1);

namespace App\Library;

use App\Core\Database;
use App\Core\Logger;

/**
 * Der eine Weg auf die Sperrliste.
 *
 * Es gab vier: der gescheiterte Download, der endgueltig gescheiterte Import,
 * die Sprachprobe beim Import und die Sprachpruefung ueber den Bestand. Alle
 * vier schrieben dieselbe Tabelle, aber jede andere Spalten — und nur eine
 * sah nach, ob der Eintrag schon da war. Das Ergebnis stand in der Datenbank:
 * Zeilen ohne Qualitaet, ohne Groesse, ohne Indexer, und dieselbe Zeile
 * doppelt.
 *
 * Die Angaben sind kein Zierrat. Wer in der Sperrliste steht, soll sich
 * spaeter beurteilen lassen: war es das 40-GB-Remux oder die 2-GB-Fassung?
 * Kam es von dem Indexer, der oefter unvollstaendige Beitraege fuehrt? Ohne
 * diese Spalten ist jede Zeile nur ein Name, und die Frage «warum liegt das
 * hier» bleibt unbeantwortet.
 */
final class Sperrliste
{
    public function __construct(
        private readonly Database $database,
        private readonly ?Logger $logger = null,
    ) {
    }

    /**
     * Sperrt ein Release, sofern es nicht schon gesperrt ist.
     *
     * Verglichen wird ueber `source_title` — genau der Schluessel, mit dem
     * `Specifications` spaeter nachsieht. Die Spalte hat eine Sortierung ohne
     * Gross-/Kleinschreibung, deshalb faellt auch die Fassung darunter, die
     * ein Indexer klein schreibt und ein anderer gemischt.
     *
     * @return bool true, wenn die Zeile neu angelegt wurde
     */
    public function sperre(
        ?int $itemId,
        ?string $releaseName,
        string $grund,
        ?int $qualityId = null,
        ?int $groesse = null,
        ?string $indexer = null,
        ?string $veroeffentlicht = null,
    ): bool {
        $name = trim((string) $releaseName);

        // Ohne Namen gibt es nichts zu sperren: eine Zeile mit leerem
        // `source_title` wuerde beim naechsten Suchlauf auf jedes Release
        // passen, das ebenfalls keinen Namen mitbringt.
        if ($name === '') {
            return false;
        }

        $vorhanden = $this->database->scalar(
            'SELECT id FROM blocklist WHERE source_title = ? LIMIT 1',
            [$name]
        );

        if ($vorhanden !== null) {
            return false;
        }

        $this->database->insert('blocklist', [
            'item_id'      => $itemId,
            'source_title' => $name,
            'quality_id'   => ($qualityId ?? 0) > 0 ? $qualityId : null,
            'size'         => ($groesse ?? 0) > 0 ? $groesse : null,
            'indexer_name' => ($indexer !== null && trim($indexer) !== '') ? trim($indexer) : null,
            'message'      => $grund,
            'published_at' => $veroeffentlicht,
        ]);

        $this->logger?->info(sprintf('%s auf die Sperrliste gesetzt: %s', $name, $grund));

        return true;
    }

    /**
     * Der Name des Indexers zu einer Kennung, soweit er noch da ist.
     *
     * Die Warteschlange fuehrt nur `indexer_id`. Wird der Indexer spaeter
     * geloescht, soll die Sperrlistenzeile trotzdem sagen koennen, woher das
     * Release kam — deshalb wird der Name hier einmal aufgeloest und
     * mitgeschrieben, statt spaeter ueber einen Fremdschluessel gesucht.
     */
    public function indexerName(mixed $indexerId): ?string
    {
        $id = (int) $indexerId;

        if ($id <= 0) {
            return null;
        }

        $name = $this->database->scalar('SELECT name FROM indexer WHERE id = ?', [$id]);

        return $name === null ? null : (string) $name;
    }
}
