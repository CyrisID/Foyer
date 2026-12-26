<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Domain\Kennung;
use App\Indexer\ReleaseInfo;
use App\Task\TaskProgress;

/**
 * Gibt zurueckgehaltene Releases frei, sobald ihre Wartezeit abgelaufen ist.
 *
 * Zurueckgehalten wird, was unterhalb der Wunschqualitaet liegt: vielleicht
 * kommt in den naechsten Minuten noch eine bessere Fassung. Kam sie, wurde die
 * bessere laengst geholt und die Einheit hat inzwischen eine Datei; dann ist
 * der Eintrag hinfaellig. Kam sie nicht, wird jetzt die zurueckgestellte
 * Fassung genommen.
 */
class ReleasePendingTask extends AbstractAcquisitionTask
{

    /** Nichts freizugeben, solange kein zurueckgehaltenes Release faellig ist. */
    public static function istLeerlauf(\App\Core\Database $db): bool
    {
        return $db->scalar('SELECT 1 FROM pending_release WHERE release_at <= NOW() LIMIT 1') === null;
    }

    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        $due = $this->database->all(
            'SELECT * FROM pending_release WHERE release_at <= NOW() ORDER BY release_at ASC'
        );

        if ($due === []) {
            $progress->report(100, 'Nichts zurückgehalten.');

            return;
        }

        $this->boot();

        $grabbed  = 0;
        $obsolete = 0;

        foreach ($due as $index => $row) {
            $progress->report((int) round($index / count($due) * 100), (string) $row['title']);

            $data = json_decode((string) $row['release_data'], true) ?: [];

            $release = new ReleaseInfo(
                title:       (string) $row['title'],
                downloadUrl: (string) ($data['download_url'] ?? ''),
                guid:        (string) ($data['guid'] ?? ''),
                size:        (int) ($data['size'] ?? 0),
                publishedAt: null,
                indexerId:   (int) ($data['indexer_id'] ?? 0),
                indexerName: (string) ($data['indexer_name'] ?? 'unbekannt'),
                tmdbId:      Kennung::nummer($data['tmdb_id'] ?? null),
                imdbId:      Kennung::imdb($data['imdb_id'] ?? null),
            );

            // Erneut durch dieselbe Pruefkette schicken. In der Wartezeit kann
            // die Folge laengst importiert oder ein besseres Release geholt
            // worden sein, dann faellt das Release hier von selbst durch.
            $decision = $this->evaluate($release, (int) $row['item_id']);

            $this->database->execute('DELETE FROM pending_release WHERE id = ?', [(int) $row['id']]);

            if ($decision === null || !$decision->isAccepted()) {
                $obsolete++;
                $this->logger->debug(sprintf(
                    '%s ist hinfällig: %s',
                    $row['title'],
                    $decision?->summary() ?? 'nicht mehr zuzuordnen'
                ));
                continue;
            }

            if ($this->grabber->grab($decision->candidate) !== null) {
                $grabbed++;
                $this->logger->info(sprintf('Nach Wartezeit geholt: %s', $row['title']));
            }
        }

        $summary = sprintf('%d nach Wartezeit geholt, %d hinfällig', $grabbed, $obsolete);

        $progress->report(100, $summary);
        $this->logger->info("Zurückgehaltene Releases: $summary");
    }
}
