<?php

declare(strict_types=1);

namespace App\Download;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpClientInterface;
use App\Core\Logger;
use App\Library\FileMover;
use App\Library\Sperrliste;
use App\Task\CommandQueue;

/**
 * Wie ein Auftrag endet, an EINER Stelle.
 *
 * Ein Download endet auf eine von vier Arten, und zu jeder gehoert fest, was
 * mit dem Auftrag, dem Release und den Dateien geschieht:
 *
 *   uebernommen    in die Bibliothek verschoben         Ablage raeumen, beim Client austragen
 *   ueberfluessig  Vorhandenes ist nicht schlechter     sperren, Ablage raeumen, austragen; keine Suche
 *   unbrauchbar    falsche Sprache, passt nicht, leer   sperren, Ablage raeumen, austragen, Ersatz suchen
 *   gescheitert    beim Client gescheitert, haengt      sperren, beim Client samt Daten loeschen, Ersatz suchen
 *
 * «Ablage raeumen»: Videodateien, die nicht uebernommen wurden, kommen in den
 * Papierkorb (Frist unter Einstellungen), Samples und alles andere werden
 * geloescht. Ohne eingestellten Papierkorb bleibt der Ordner stehen.
 *
 * Bisher war das auf den Abgleich, den Import und den FileMover verteilt, mit
 * Luecken: ein Auftrag mit «Nichts zu uebernehmen» blieb als Hinweis stehen,
 * samt Ordner in complete und Eintrag beim Client, und nur ein Knopf haette
 * ihn wieder angestossen.
 */
final class Abschluss
{
    /** Vorsatz der Meldung, wenn der Import einen Auftrag verwirft. */
    public const IMPORT = 'Import: ';

    public function __construct(
        private readonly Database $database,
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly HttpClientInterface $http,
    ) {
    }

    /** @param array<string, mixed> $auftrag */
    public function uebernommen(array $auftrag): void
    {
        $this->status($auftrag, 'imported', null);
        $this->ablageRaeumen($auftrag);
        $this->austragen($auftrag, 'remove_completed');
    }

    /** @param array<string, mixed> $auftrag */
    public function ueberfluessig(array $auftrag, string $grund): void
    {
        $this->status($auftrag, 'imported', 'Übersprungen: ' . $grund);

        // Gesperrt, obwohl nichts an ihm falsch ist: sonst holt die naechste
        // Suche denselben Release wieder, und das Spiel beginnt von vorn.
        $this->sperren($auftrag, $grund);
        $this->logger->info(sprintf(
            '«%s» übersprungen: %s. Nicht Übernommenes liegt im Papierkorb.',
            $auftrag['title'],
            $grund
        ));
        $this->ablageRaeumen($auftrag);
        $this->austragen($auftrag, 'remove_completed');
    }

    /**
     * Der Eintrag wurde geloescht, waehrend der Download lief.
     *
     * Dann gibt es nichts einzuraeumen und nichts zu ersetzen: Ablage raeumen,
     * beim Client austragen, fertig. Nichts sperren — am Release ist nichts
     * falsch. Bis 0.8.12 wurde daraus ein Hinweis, der bei jedem Versuch an
     * derselben Stelle scheiterte.
     *
     * @param array<string, mixed> $auftrag
     */
    public function ohneEintrag(array $auftrag): void
    {
        $this->status($auftrag, 'imported', 'Übersprungen: der Eintrag wurde gelöscht');
        $this->logger->info(sprintf(
            '«%s»: Der Eintrag wurde gelöscht, solange der Download lief. Nicht Übernommenes liegt im Papierkorb.',
            $auftrag['title']
        ));
        $this->ablageRaeumen($auftrag);
        $this->austragen($auftrag, 'remove_completed');
    }

    /** @param array<string, mixed> $auftrag */
    public function unbrauchbar(array $auftrag, string $grund): void
    {
        $this->status($auftrag, 'failed', self::IMPORT . $grund);
        $this->sperren($auftrag, $grund);
        $this->ablageRaeumen($auftrag);
        $this->austragen($auftrag, 'remove_failed');
        $this->ersatzSuchen($auftrag, $grund);
    }

    /**
     * @param array<string, mixed> $auftrag
     * @param bool $ersatz sofort Ersatz suchen; ohne bleibt es beim naechsten
     *                     planmaessigen Suchlauf (wenn ein Ersatz am selben
     *                     Hindernis scheitern wuerde)
     */
    public function gescheitert(
        array $auftrag,
        string $grund,
        bool $sperren = true,
        bool $austragen = true,
        bool $ersatz = true,
    ): void {
        $this->status($auftrag, 'failed', $grund);

        if ($sperren) {
            $this->sperren($auftrag, $grund);
        }

        if ($austragen) {
            $this->austragen($auftrag, 'remove_failed');
        }

        $this->ersatzSuchen($auftrag, $grund, $ersatz);
    }

    /**
     * Sperrt den Release und sucht Ersatz, ohne den Auftrag zu beenden: fuer
     * ein Staffelpaket, aus dem ein Teil uebernommen wurde, ein anderer aber
     * die falsche Sprache hatte.
     *
     * @param array<string, mixed> $auftrag
     */
    public function teilweiseUnbrauchbar(array $auftrag, string $grund): void
    {
        $this->sperren($auftrag, $grund);
        $this->ersatzSuchen($auftrag, $grund);
    }

    /** @param array<string, mixed> $auftrag */
    private function status(array $auftrag, string $status, ?string $meldung): void
    {
        $felder = ['status' => $status,
            'status_message' => $meldung === null ? null : mb_substr(mb_scrub($meldung, 'UTF-8'), 0, 500)];

        if ($status === 'imported') {
            $felder['size_left'] = 0;
        }

        $this->database->update('queue_item', $felder, 'id = ?', [(int) $auftrag['id']]);
    }

    /** @param array<string, mixed> $auftrag */
    private function sperren(array $auftrag, string $grund): void
    {
        $sperre = new Sperrliste($this->database, $this->logger);
        $sperre->sperre(
            $auftrag['item_id'] === null ? null : (int) $auftrag['item_id'],
            (string) $auftrag['title'],
            $grund,
            (int) ($auftrag['quality_id'] ?? 0),
            (int) ($auftrag['size'] ?? 0),
            $sperre->indexerName($auftrag['indexer_id'] ?? null),
        );
    }

    /** @param array<string, mixed> $auftrag */
    private function ablageRaeumen(array $auftrag): void
    {
        $pfad = (string) ($auftrag['output_path'] ?? '');

        if ($pfad === '') {
            return;
        }

        $mover = new FileMover($this->config, $this->logger);

        if (is_dir($pfad)) {
            $mover->removeDownloadFolder($pfad);
        } elseif (is_file($pfad)) {
            $mover->discard($pfad);
        }
    }

    /** @param array<string, mixed> $auftrag */
    private function austragen(array $auftrag, string $schalter): void
    {
        (new Abmeldung($this->database, $this->http, $this->logger))->loeschen($auftrag, $schalter);
    }

    /** @param array<string, mixed> $auftrag */
    private function ersatzSuchen(array $auftrag, string $grund, bool $sofort = true): void
    {
        $einheiten = $this->database->all('SELECT unit_id FROM queue_unit WHERE queue_id = ?', [(int) $auftrag['id']]);

        foreach ($einheiten as $einheit) {
            $this->database->insert('history', [
                'item_id'      => $auftrag['item_id'],
                'unit_id'      => (int) $einheit['unit_id'],
                'event_type'   => 'download_failed',
                'source_title' => (string) $auftrag['title'],
                'quality_id'   => (int) ($auftrag['quality_id'] ?? 0),
                'download_id'  => (string) $auftrag['download_id'],
                'data'         => json_encode(['message' => $grund], JSON_UNESCAPED_UNICODE),
            ]);
        }

        if ($auftrag['item_id'] === null) {
            return;
        }

        $this->database->execute(
            'UPDATE media_item SET im_zulauf = 0 WHERE id = ? AND im_zulauf = 1',
            [(int) $auftrag['item_id']]
        );

        if (!$sofort) {
            return;
        }

        (new CommandQueue($this->database))->push('SearchWanted', ['item_id' => (int) $auftrag['item_id']], priority: 1);
        $this->logger->info(sprintf('«%s»: %s. Release gesperrt, es wird sofort nach Ersatz gesucht.', $auftrag['title'], $grund));
    }
}
