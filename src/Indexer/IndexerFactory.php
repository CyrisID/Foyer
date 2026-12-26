<?php

declare(strict_types=1);

namespace App\Indexer;

use App\Core\Database;

/**
 * Liefert die eingerichteten Indexer und haelt fest, wenn einer ausfaellt.
 *
 * Faellt ein Indexer aus, wird er zeitweise stillgelegt statt bei jedem
 * Durchlauf erneut in einen Zeitablauf zu laufen. Die Sperrzeit waechst mit
 * der Zahl der Fehlversuche.
 */
final class IndexerFactory
{
    private const BACKOFF_MINUTES = [5, 15, 30, 60, 180, 360, 720];

    public function __construct(private readonly Database $database)
    {
    }

    /** @return list<array<string, mixed>> */
    public function forRss(): array
    {
        return $this->available('enable_rss');
    }

    /** @return list<array<string, mixed>> */
    public function forSearch(): array
    {
        return $this->available('enable_auto_search');
    }

    /**
     * Fuer die Suche von Hand.
     *
     * Eigenes Merkmal, weil es eine eigene Entscheidung ist: ein Indexer mit
     * knappem Tageskontingent taugt vielleicht fuer die selbsttaetige Suche
     * nicht, fuer den gezielten Blick von Hand aber sehr wohl — oder
     * umgekehrt.
     *
     * @return list<array<string, mixed>>
     */
    public function forInteractive(): array
    {
        return $this->available('enable_interactive_search');
    }

    /**
     * Indexer fuer die selbsttaetige Suche, die gerade ausgesetzt sind.
     *
     * forSearch() laesst sie weg, und ohne diese Liste sah «alle ausgesetzt»
     * genauso aus wie «keiner eingerichtet»: die Suche meldete dann «Kein
     * Indexer für die Suche eingerichtet» — und fiel aus, obwohl der Indexer
     * fuenf Minuten spaeter wieder bereitstand.
     *
     * @return list<array{id: int, name: string, bis: string}> frueheste Freigabe zuerst
     */
    public function ausgesetztFuerSuche(): array
    {
        return array_map(
            static fn (array $zeile): array => [
                'id'   => (int) $zeile['id'],
                'name' => (string) $zeile['name'],
                'bis'  => (string) $zeile['disabled_till'],
            ],
            $this->database->all(
                'SELECT id, name, disabled_till FROM indexer
                  WHERE enable_auto_search = 1 AND disabled_till > NOW()
               ORDER BY disabled_till ASC, priority ASC, id ASC'
            )
        );
    }

    /**
     * Bis wann ein Indexer ausgesetzt ist, oder null, wenn er bereitsteht.
     *
     * Als Zeitpunkt der Datenbank: verglichen wird spaeter mit deren NOW().
     */
    public function ausgesetztBis(int $indexerId): ?string
    {
        $bis = $this->database->scalar(
            'SELECT disabled_till FROM indexer WHERE id = ? AND disabled_till > NOW()',
            [$indexerId]
        );

        return $bis === null ? null : (string) $bis;
    }

    /** @return list<array<string, mixed>> */
    private function available(string $flag): array
    {
        $rows = $this->database->all(
            "SELECT * FROM indexer
              WHERE $flag = 1
                AND (disabled_till IS NULL OR disabled_till <= NOW())
           ORDER BY priority ASC, id ASC"
        );

        foreach ($rows as $index => $row) {
            $rows[$index]['settings'] = json_decode((string) $row['settings'], true) ?: [];
        }

        return $rows;
    }

    public function markFailure(int $indexerId, int $consecutiveFailures): void
    {
        $step    = min($consecutiveFailures, count(self::BACKOFF_MINUTES)) - 1;
        $minutes = self::BACKOFF_MINUTES[max($step, 0)];

        $this->database->execute(
            'UPDATE indexer SET disabled_till = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id = ?',
            [$minutes, $indexerId]
        );
    }

    /**
     * Der Indexer hat geantwortet.
     *
     * last_rss_sync steht in den Einstellungen als «zuletzt». Hat der Indexer
     * einen eigenen RSS-Takt, ist es zugleich dessen Uhr, und die stellt nur
     * ein RSS-Abruf. Bis 0.8.45 tat es auch jede Suche, und der naechste
     * Abruf rueckte jedes Mal um einen ganzen Takt nach hinten.
     */
    public function markSuccess(int $indexerId, bool $rss = false): void
    {
        $this->database->execute(
            'UPDATE indexer
                SET disabled_till = NULL,
                    last_rss_sync = IF(? = 1 OR enable_rss = 0 OR COALESCE(rss_interval_minutes, 0) = 0,
                                       ?, last_rss_sync)
              WHERE id = ?',
            [$rss ? 1 : 0, date('Y-m-d H:i:s'), $indexerId]
        );
    }
}
