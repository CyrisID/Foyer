<?php

declare(strict_types=1);

namespace App\Download;

use App\Core\Database;
use App\Core\HttpClientInterface;
use App\Core\Logger;

/**
 * Gibt einen Auftrag beim Download-Client ab, samt der geladenen Dateien.
 *
 * Der Eintrag in der Warteschlange ist Foyers einzige Verbindung zu dem, was
 * beim Client liegt. Verschwand er, ohne dass der Client Bescheid bekam,
 * lief der Download weiter oder blieb in «complete» liegen, und niemand
 * kannte ihn mehr. Drei Stellen hatten das: «Entfernen» in der Oberflaeche,
 * gescheiterte Downloads (die Einstellung «gescheiterte entfernen» wurde nie
 * gelesen) und das Aufraeumen alter Eintraege nach zwei Tagen.
 */
final class Abmeldung
{
    public function __construct(
        private readonly Database $database,
        private readonly HttpClientInterface $http,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $eintrag Zeile aus queue_item
     * @param string|null          $nurWenn Schalter des Clients, der gesetzt sein
     *                                      muss (remove_completed, remove_failed);
     *                                      null heisst: immer
     * @return bool ob der Client den Auftrag abgenommen hat
     */
    public function loeschen(array $eintrag, ?string $nurWenn = null): bool
    {
        $downloadId = (string) ($eintrag['download_id'] ?? '');
        $client     = $this->database->one(
            'SELECT * FROM download_client WHERE id = ?',
            [(int) ($eintrag['download_client_id'] ?? 0)]
        );

        if ($client === null || $downloadId === '') {
            return false;
        }

        if ($nurWenn !== null && !(bool) ($client[$nurWenn] ?? false)) {
            return false;
        }

        try {
            (new DownloadClientFactory($this->http))
                ->create($client)
                ->remove($downloadId, deleteData: true);
        } catch (\Throwable $fehler) {
            $this->logger->warn(sprintf(
                'Auftrag «%s» liess sich bei %s nicht löschen: %s',
                (string) ($eintrag['title'] ?? $downloadId),
                (string) $client['name'],
                $fehler->getMessage()
            ));

            return false;
        }

        return true;
    }
}
