<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Media\Ffprobe;
use App\Media\MediaInfoReader;
use App\Task\AbstractTask;
use App\Task\TaskProgress;

/**
 * Liest die Medienangaben vorhandener Dateien neu ein.
 *
 * Gebraucht aus zwei Gruenden. Erstens greift ffprobe nur beim Scan und beim
 * Import — wer seine Bibliothek vorher eingelesen hat, haette sonst nie
 * Angaben, ohne alles neu einzulesen. Zweitens waechst mit, was gelesen wird:
 * bis 0.31 waren es Aufloesung, Codec, Laufzeit und Sprachen, seit 0.32 auch
 * Tonformat, Kanalzahl, Bitrate, Bildrate und HDR. Bestehende Eintraege
 * kennen die neuen Felder nicht.
 *
 * Ohne Parameter werden nur Dateien angefasst, denen etwas fehlt. Mit
 * `alle = true` wirklich alle — das dauert, weil ffprobe je Datei einmal
 * startet, und gehoert deshalb nicht in den Zeitplan.
 *
 * `nur_hevc = true` beschraenkt sich auf HEVC. So sieht 0.8.31 den Bestand
 * einmal nach Dolby Vision 5 durch, das es nur in HEVC gibt, ohne jede
 * andere Datei auch zu lesen. Findet sich welches, kommt die Umwandlung dran.
 */
final class RefreshMediaInfoTask extends AbstractTask
{

    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        $ffprobe = Ffprobe::nachEinstellung(dirname(__DIR__, 3), $this->config);

        if ($ffprobe->pfad() === null) {
            $meldung = 'ffprobe wurde nicht gefunden. Ohne das Werkzeug gibt es keine Angaben aus der Datei.';
            $this->logger->warn($meldung);
            $progress->report(100, $meldung);

            return;
        }

        $leser = new MediaInfoReader($ffprobe);
        $alle  = (bool) ($body['alle'] ?? false);

        // Was schon gemessen ist, aber ohne Qualitaet dasteht, bekommt sie aus
        // der gespeicherten Messung, ohne die Datei neu zu lesen. Die Ableitung
        // lief bisher nur beim Messen selbst: wer vorher gemessen worden war,
        // blieb auf «Unbekannt», und jedes Release galt ihm als Aufwertung.
        $nachgetragen = $this->qualitaetNachtragen($body);

        // Ein einzelner Eintrag laesst sich gezielt auffrischen, sonst der
        // ganze Bestand.
        $wo   = [];
        $args = [];

        if (isset($body['item_id'])) {
            $wo[]   = 'f.item_id = ?';
            $args[] = (int) $body['item_id'];
        }

        if (!$alle) {
            // Ueber den Leserstand, nicht ueber ein einzelnes Feld: sonst
            // muesste diese Abfrage bei jeder Erweiterung nachgezogen werden,
            // und wer es vergisst, merkt es nicht.
            // Entklammern und rechnen: JSON_EXTRACT liefert bei einer als
            // Zeichenkette abgelegten Zahl "2" statt 2, und "2" < 2 ist in
            // MariaDB wahr — dann laese die Aufgabe jedes Mal alles neu.
            $wo[]   = '(f.media_info IS NULL
                        OR COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(f.media_info, \'$.leser\')) AS UNSIGNED), 0) < ?)';
            $args[] = \App\Media\MediaInfo::LESERSTAND;
        }

        if ((bool) ($body['nur_hevc'] ?? false)) {
            $wo[] = "JSON_UNQUOTE(JSON_EXTRACT(f.media_info, '$.codec')) = 'hevc'";
        }

        $dateien = $this->database->all(
            'SELECT f.id, f.relative_path, f.media_source, f.quality_id, i.path
               FROM media_file f
               JOIN media_item i ON i.id = f.item_id
              WHERE i.path IS NOT NULL' . ($wo === [] ? '' : ' AND ' . implode(' AND ', $wo)) . '
           ORDER BY f.id',
            $args
        );

        $gesamt = count($dateien);

        if ($gesamt === 0) {
            $progress->report(100, $nachgetragen === 0
                ? 'Alle Dateien haben aktuelle Angaben.'
                : sprintf('Alle Dateien haben aktuelle Angaben; %d Qualitätsangabe%s aus den Messwerten nachgetragen.',
                    $nachgetragen, $nachgetragen === 1 ? '' : 'n'));

            return;
        }

        $gelesen = 0;
        $dolby   = 0;
        $fehlend = 0;
        $leer    = 0;
        $geraten = $nachgetragen;

        foreach ($dateien as $nummer => $datei) {
            $progress->report(
                (int) round($nummer / $gesamt * 100),
                sprintf('%d von %d', $nummer + 1, $gesamt)
            );

            $pfad = rtrim((string) $datei['path'], '/\\') . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, (string) $datei['relative_path']);

            if (!is_file($pfad)) {
                // Nicht loeschen: das ist Sache des Scans, der auch weiss, ob
                // bloss ein Netzlaufwerk gerade nicht da ist.
                $fehlend++;
                continue;
            }

            $info = $leser->lies($pfad);

            if ($info === null) {
                $leer++;
                continue;
            }

            $felder = [
                'media_info'   => json_encode($info->alsArray(), JSON_UNESCAPED_UNICODE),
                'media_source' => 'ffprobe',
            ];

            // Die Sprachen sind kein Beiwerk, sondern der Filter beim
            // Aussuchen. Sie werden mitgeschrieben, sonst bliebe der Bestand
            // stumm, obwohl die Datei es laengst verraet.
            if ($info->sprachen() !== []) {
                $felder['languages'] = implode(',', $info->sprachen());
            }

            // Die Qualitaetsstufe kommt sonst nur aus dem Namen. Traegt eine
            // Datei keinen, blieb sie auf «Unbekannt» — und Unbekannt ist
            // schlechter als alles, also galt jedes Release als Aufwertung.
            // Auffrischen hiess bisher: Messwerte aktualisieren und die eine
            // Angabe, die daraus folgt, liegenlassen.
            //
            // Nur wenn nichts dasteht. Eine Stufe aus dem Namen wird nicht
            // ueberschrieben: sie nennt die Quelle, die sich nicht messen
            // laesst.
            if ((int) ($datei['quality_id'] ?? 0) <= 0) {
                $abgeleitet = (new \App\Media\QualitaetAusMessung($this->database))
                    ->fuer(['media_source' => 'ffprobe', 'media_info' => $felder['media_info']]);

                if ($abgeleitet > 0) {
                    $felder['quality_id'] = $abgeleitet;
                    $geraten++;

                    $this->logger->info(sprintf(
                        '%s hatte keine Qualitätsangabe; aus den Messwerten abgeleitet: %s.',
                        (string) $datei['relative_path'],
                        (string) $this->database->scalar(
                            'SELECT title FROM quality_definition WHERE quality_id = ?',
                            [$abgeleitet]
                        )
                    ));
                }
            }

            $this->database->update('media_file', $felder, 'id = ?', [(int) $datei['id']]);
            $gelesen++;

            if ($info->nurDolbyVision()) {
                $dolby++;
            }
        }

        if ($dolby > 0 && $this->config->settingBool(\App\Media\Umwandlung::SCHALTER)) {
            (new \App\Task\CommandQueue($this->database))->push('ConvertVideos', [], 2, 'system');
        }

        $bilanz = sprintf(
            '%d Dateien gelesen%s%s%s%s.',
            $gelesen,
            $dolby > 0 ? sprintf(', %d mit Dolby Vision 5', $dolby) : '',
            $geraten > 0 ? sprintf(', %d Qualitätsangabe%s aus den Messwerten',
                $geraten, $geraten === 1 ? '' : 'n') : '',
            $fehlend > 0 ? sprintf(', %d nicht auffindbar', $fehlend) : '',
            $leer > 0 ? sprintf(', %d ohne verwertbare Angaben', $leer) : ''
        );

        $this->logger->info($bilanz);
        $progress->report(100, $bilanz);
    }

    /**
     * Traegt die Qualitaet fuer gemessene Dateien ohne Angabe nach.
     *
     * @param array<string, mixed> $body
     */
    private function qualitaetNachtragen(array $body): int
    {
        $wo   = ["f.media_source = 'ffprobe'", 'f.media_info IS NOT NULL', 'COALESCE(f.quality_id, 0) <= 0'];
        $args = [];

        if (isset($body['item_id'])) {
            $wo[]   = 'f.item_id = ?';
            $args[] = (int) $body['item_id'];
        }

        $messung = new \App\Media\QualitaetAusMessung($this->database);
        $anzahl  = 0;

        foreach ($this->database->all(
            'SELECT f.id, f.media_source, f.media_info FROM media_file f WHERE ' . implode(' AND ', $wo),
            $args
        ) as $datei) {
            $stufe = $messung->fuer($datei);

            if ($stufe > 0) {
                $this->database->update('media_file', ['quality_id' => $stufe], 'id = ?', [(int) $datei['id']]);
                $anzahl++;
            }
        }

        if ($anzahl > 0) {
            $this->logger->info(sprintf(
                '%d Datei%s ohne Qualitätsangabe aus den gespeicherten Messwerten nachgetragen.',
                $anzahl,
                $anzahl === 1 ? '' : 'en'
            ));
        }

        return $anzahl;
    }

}
