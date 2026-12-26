<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Library\Sprachpruefung;
use App\Task\AbstractTask;
use App\Task\CommandQueue;
use App\Task\TaskProgress;

/**
 * Sucht im Bestand nach Dateien, deren Sprache das Profil nicht will.
 *
 * Der Import prueft das seit dieser Fassung selbst. Was vorher hereinkam, liegt
 * aber weiter da — und genau das ist der aergerliche Teil: man merkt es erst
 * beim Anschauen, oft Wochen spaeter, und dann ist die Folge laengst aus der
 * Aufmerksamkeit verschwunden.
 *
 * Diese Aufgabe geht deshalb einmal durch alles, was ffprobe gelesen hat. Sie
 * raeumt beanstandete Dateien in den Papierkorb, sperrt das zugehoerige
 * Release, sofern es sich im Verlauf finden laesst, und stoesst die Suche neu
 * an. Von selbst laeuft sie nicht: sie greift tief in den Bestand ein, und so
 * etwas gehoert angestossen und nicht nebenbei erledigt.
 */
final class CheckLanguagesTask extends AbstractTask
{

    /** @param array<string, mixed> $payload */
    public function run(array $payload, TaskProgress $progress): void
    {
        $pruefung   = new Sprachpruefung($this->database);
        $mover      = new \App\Library\FileMover($this->config, $this->logger);
        $queue      = new CommandQueue($this->database);
        $sperrliste = new \App\Library\Sperrliste($this->database, $this->logger);

        // Nur Dateien mit gelesenen Angaben: alles andere waere geraten.
        $dateien = $this->database->all(
            "SELECT f.*, i.id AS eintrag, i.title AS eintrag_titel, i.path AS ordner
               FROM media_file f
               JOIN media_item i ON i.id = f.item_id
              WHERE f.media_source = 'ffprobe' AND f.languages IS NOT NULL"
        );

        $geprueft = 0;
        $entfernt = 0;
        $liegengeblieben = 0;
        $nichtDa = 0;
        $betroffen = [];

        foreach ($dateien as $index => $datei) {
            $geprueft++;

            if (($index % 25) === 0) {
                $progress->report(
                    (int) round($index / max(count($dateien), 1) * 90),
                    sprintf('%d von %d geprüft', $index, count($dateien))
                );
            }

            $befund = $pruefung->beanstandung($datei, (int) $datei['eintrag']);

            if ($befund === null) {
                continue;
            }

            // Der Pfad steht relativ zum Ordner des Eintrags, nicht zum
            // Wurzelordner. Bis 0.8.10 wurde er aus dem Wurzelordner gebaut:
            // die Datei war dort nie, discard() meldete «schon weg», die
            // Zeilen verschwanden, die Datei blieb im Regal, das Release kam
            // auf die Sperrliste, und der naechste Scan las sie wieder ein.
            $pfad = \App\Library\FileMover::dateipfad(
                (string) ($datei['ordner'] ?? ''),
                (string) $datei['relative_path']
            );

            // Liegt sie nicht da (Laufwerk fort, von Hand verschoben), ist das
            // Sache des Scans. Sperren und neu suchen auf einen Befund ueber
            // eine Datei, die gerade niemand sieht, waere geraten.
            if ($pfad === null || !is_file($pfad)) {
                $nichtDa++;
                $this->logger->debug(sprintf(
                    '%s: %s liegt nicht unter %s, die Sprache wird beim nächsten Scan geprüft.',
                    $datei['eintrag_titel'],
                    basename((string) $datei['relative_path']),
                    (string) ($datei['ordner'] ?? '?')
                ));

                continue;
            }

            $satz = Sprachpruefung::satz($befund);

            $this->logger->warn(sprintf(
                '%s: %s — %s. Datei in den Papierkorb, es wird neu gesucht.',
                $datei['eintrag_titel'],
                basename((string) $datei['relative_path']),
                $satz
            ));

            // Das Release, das GENAU DIESE Datei gebracht hat.
            //
            // Es steht in der Datei selbst: `scene_name` haelt den Namen fest,
            // unter dem sie hereinkam. Vorher wurde stattdessen der Verlauf
            // nach dem Eintrag befragt — und der kennt nur den Titel, nicht
            // die Folge. Bei einer Serie bekamen deshalb alle beanstandeten
            // Dateien denselben Namen: den des zuletzt importierten Release.
            //
            // Das hatte zwei Folgen, und beide sind schlimmer als gar nichts
            // zu sperren. Erstens wurde ein Release gesperrt, an dem nichts
            // falsch war. Zweitens blieben die tatsaechlich beanstandeten
            // Releases frei — die naechste Suche holte sie wieder, die
            // Sprachpruefung warf sie wieder weg, und das im Kreis.
            //
            // Der Verlauf bleibt als Rueckfall: bei Dateien, die ueber den
            // Ordnerscan hereinkamen, ist `scene_name` der Dateiname, und bei
            // aelteren Bestaenden kann er fehlen. «download_folder_imported»
            // heisst der Import, nicht «imported»; «grabbed» deckt den Fall
            // ab, dass von Hand importiert wurde.
            $release = trim((string) ($datei['scene_name'] ?? ''));

            if ($release === '') {
                $release = (string) ($this->database->scalar(
                    "SELECT source_title FROM history
                      WHERE item_id = ?
                        AND event_type IN ('download_folder_imported', 'grabbed')
                   ORDER BY FIELD(event_type, 'download_folder_imported', 'grabbed'), id DESC
                      LIMIT 1",
                    [(int) $datei['eintrag']]
                ) ?? '');
            }

            $sperrliste->sperre(
                (int) $datei['eintrag'],
                $release,
                'falsche Sprache: ' . $satz,
                (int) ($datei['quality_id'] ?? 0),
                (int) ($datei['size'] ?? 0),
            );

            // Erst wegraeumen, dann buchen — und nur, wenn es geklappt hat.
            //
            // Andersherum entstand ein Kreislauf: die Zeile war geloescht, die
            // Datei lag noch da, weil Plex sie offen hielt, und der naechste
            // Bibliotheksscan las sie wieder ein. Nach ein paar Stunden stand
            // dieselbe fremdsprachige Datei erneut im Bestand, als waere
            // nichts gewesen.
            if (!$mover->discard($pfad)) {
                $liegengeblieben++;

                continue;
            }

            $this->database->execute('DELETE FROM unit_file WHERE file_id = ?', [(int) $datei['id']]);
            $this->database->execute('DELETE FROM media_file WHERE id = ?', [(int) $datei['id']]);

            $entfernt++;
            $betroffen[(int) $datei['eintrag']] = true;
        }

        // Je Eintrag einmal suchen, nicht je Datei: acht Folgen derselben
        // Serie ergaeben sonst acht Suchlaeufe fuer dieselbe Sache.
        foreach (array_keys($betroffen) as $eintrag) {
            $queue->push('SearchWanted', ['item_id' => $eintrag], priority: 1);
        }

        $summe = sprintf(
            '%d Dateien geprüft, %d beanstandet und weggeräumt%s%s',
            $geprueft,
            $entfernt,
            $liegengeblieben > 0 ? sprintf(
                ', %d konnte%s nicht weggeräumt werden und bleibt im Bestand',
                $liegengeblieben, $liegengeblieben === 1 ? '' : 'n'
            ) : '',
            $nichtDa > 0 ? sprintf(', %d beanstandete nicht auf der Platte gefunden', $nichtDa) : ''
        );

        $progress->report(100, $summe);
        $this->logger->info('Sprachprüfung beendet: ' . $summe);
    }
}
