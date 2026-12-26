<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Decision\ReleaseCandidate;
use App\Domain\Kennung;
use App\Indexer\ReleaseInfo;
use App\Library\ReleaseMatcher;
use App\Task\TaskProgress;

/**
 * Holt ein von Hand ausgewaehltes Release.
 *
 * Der Weg ist derselbe wie bei der selbsttaetigen Suche: derselbe Zuordner,
 * derselbe GrabService, derselbe Verlauf. Nur die Auswahl kam von einem
 * Menschen statt von den Pruefungen — und deshalb wird hier auch nicht noch
 * einmal geprueft. Wer ein abgelehntes Release ausdruecklich waehlt, hat den
 * Grund gelesen und darf ihn uebergehen.
 */
class GrabReleaseTask extends AbstractAcquisitionTask
{

    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        $titel = trim((string) ($body['titel'] ?? ''));
        $url   = trim((string) ($body['download'] ?? ''));

        if ($titel === '' || $url === '') {
            throw new \RuntimeException('Es fehlen Angaben zum Release.');
        }

        $progress->report(20, $titel);

        $eintrag = $this->database->one(
            'SELECT * FROM media_item WHERE id = ?',
            [(int) ($body['item_id'] ?? 0)]
        );

        if ($eintrag === null) {
            throw new \RuntimeException('Den Eintrag dazu gibt es nicht.');
        }

        $treffer = (new ReleaseMatcher($this->database))->match(
            $titel,
            (int) $eintrag['id'],
            Kennung::nummer($body['tmdb_id'] ?? null),
            Kennung::imdb($body['imdb_id'] ?? null),
        );

        if ($treffer === null) {
            throw new \RuntimeException(
                "«{$titel}» liess sich keinem Eintrag zuordnen. Der Name weicht zu stark ab."
            );
        }

        // Bei einer Suche zu einer Folge muss das Release sie auch enthalten.
        $unitId = $body['unit_id'] === null ? null : (int) $body['unit_id'];

        if ($unitId !== null) {
            $ids = array_map(static fn (array $e): int => (int) $e['id'], $treffer['units']);

            if (!in_array($unitId, $ids, true)) {
                throw new \RuntimeException('Dieses Release enthält die gewählte Folge nicht.');
            }
        }

        $progress->report(50, 'wird an den Download-Client übergeben');

        $kandidat = new ReleaseCandidate(
            release: new ReleaseInfo(
                title:       $titel,
                downloadUrl: $url,
                guid:        (string) ($body['guid'] ?? $url),
                size:        0,
                publishedAt: null,
                indexerId:   (int) ($body['indexer'] ?? 0),
                indexerName: (string) $this->database->scalar(
                    'SELECT name FROM indexer WHERE id = ?',
                    [(int) ($body['indexer'] ?? 0)]
                ) ?: 'von Hand',
            ),
            parsed:  $treffer['parsed'],
            item:    $treffer['item'],
            units:   $treffer['units'],
            profile: [],
        );

        $queueId = $this->grabService()->grab($kandidat);

        if ($queueId === null) {
            throw new \RuntimeException(
                'Der Download-Client hat den Auftrag nicht angenommen. '
                . 'Prüfe ihn unter Einstellungen, Download.'
            );
        }

        $meldung = sprintf('%s an den Download-Client übergeben.', $titel);

        $progress->report(100, $meldung);
        $this->logger->info("Von Hand geholt: $meldung");
    }
}
