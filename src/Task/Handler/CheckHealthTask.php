<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Task\AbstractTask;
use App\Task\TaskProgress;

/**
 * Prueft, was im laufenden Betrieb stillschweigend kaputtgehen kann.
 *
 * Die Befunde landen in health_check und erscheinen auf der Systemseite. Der
 * Sinn ist, dass jemand von einem Problem erfaehrt, bevor er es an ausbleibenden
 * Downloads bemerkt: ein Wurzelordner, den ein Netzlaufwerk nicht mehr
 * hergibt, faellt sonst erst Wochen spaeter auf.
 */
final class CheckHealthTask extends AbstractTask
{

    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        $befunde = [];

        $progress->report(10, 'Wurzelordner');

        foreach ($this->database->all('SELECT * FROM root_folder') as $ordner) {
            $pfad = (string) $ordner['path'];

            $quelle = 'root_folder_' . (int) $ordner['id'];

            if (!is_dir($pfad)) {
                $befunde[] = ['error', $quelle, "Der Wurzelordner $pfad ist nicht erreichbar."];
            } elseif (!is_writable($pfad)) {
                $befunde[] = ['error', $quelle, "In den Wurzelordner $pfad darf nicht geschrieben werden."];
            } else {
                $frei = (int) @disk_free_space($pfad);

                if ($frei > 0 && $frei < 5 * 1024 ** 3) {
                    $befunde[] = ['warning', $quelle, sprintf(
                        'Auf %s sind nur noch %.1f GB frei.', $pfad, $frei / 1024 ** 3
                    )];
                }
            }
        }

        if ($this->database->scalar('SELECT id FROM root_folder LIMIT 1') === null) {
            $befunde[] = ['error', 'root_folder', 'Es ist kein Wurzelordner eingerichtet.'];
        }

        /*
         * Die Platte, auf der geladen wird, ist nicht die, auf der die
         * Bibliothek liegt — und sie wurde bisher nicht beobachtet.
         *
         * Geprueft wurden nur die Wurzelordner. Der Download-Client arbeitet
         * aber woanders: Zwischenablage, entpackter Zwischenstand und der
         * fertige Ordner liegen bei NZBGet unter «MainDir», und das steht im
         * Auslieferungszustand auf dem Systemlaufwerk. Ein 60-GB-Remux braucht
         * dort waehrend des Entpackens kurzzeitig das Doppelte. Laeuft die
         * Platte voll, bleibt alles stehen — und Foyer sagte dazu nichts, weil
         * dieser Pfad in keiner seiner Tabellen als Wurzelordner steht.
         *
         * Gefragt wird nicht der Client, sondern die eigene Buchfuehrung: in
         * «queue_item.output_path» steht, wohin er zuletzt abgelegt hat. Das
         * genuegt, denn Zwischen- und Zielordner liegen bei beiden Clients im
         * Auslieferungszustand auf demselben Laufwerk.
         */
        $ablagen = [];

        foreach ($this->database->all(
            'SELECT DISTINCT output_path FROM queue_item
              WHERE output_path IS NOT NULL AND output_path <> \'\'
           ORDER BY id DESC LIMIT 20'
        ) as $zeile) {
            // Nicht der Auftragsordner selbst, sondern der Ordner darueber:
            // der einzelne Auftrag ist oft schon weggeraeumt, die Kategorie
            // bleibt.
            $pfad = dirname((string) $zeile['output_path']);

            if ($pfad !== '' && is_dir($pfad)) {
                $ablagen[$pfad] = true;
            }
        }

        foreach (array_keys($ablagen) as $pfad) {
            $frei = (int) @disk_free_space($pfad);

            if ($frei > 0 && $frei < 20 * 1024 ** 3) {
                $befunde[] = ['warning', 'download_pfad', sprintf(
                    'Im Ablageordner %s sind nur noch %.1f GB frei. '
                    . 'Dort entpackt der Download-Client, und das braucht '
                    . 'vorübergehend das Doppelte der Dateigröße.',
                    $pfad, $frei / 1024 ** 3
                )];
            }
        }

        // Ein Client, der nichts wegräumt, füllt die Platte zuverlässig.
        foreach ($this->database->all(
            'SELECT name FROM download_client WHERE enabled = 1 AND remove_completed = 0'
        ) as $zeile) {
            $befunde[] = ['warning', 'download_client_aufraeumen', sprintf(
                '%s räumt fertige Aufträge nicht weg. Die Ablage wächst dann, '
                . 'bis die Platte voll ist.',
                (string) $zeile['name']
            )];
        }

        $progress->report(30, 'Indexer');

        $indexer = $this->database->all('SELECT * FROM indexer');

        if ($indexer === []) {
            $befunde[] = ['warning', 'indexer', 'Es ist kein Indexer eingerichtet, es kann nichts gefunden werden.'];
        }

        foreach ($indexer as $eintrag) {
            if ($eintrag['disabled_till'] !== null && strtotime((string) $eintrag['disabled_till']) > time()) {
                $befunde[] = ['warning', 'indexer_' . (int) $eintrag['id'], sprintf(
                    'Indexer %s ist nach Fehlern stillgelegt bis %s.',
                    $eintrag['name'], date('d.m. H:i', strtotime((string) $eintrag['disabled_till']))
                )];
            }
        }

        $progress->report(50, 'Download-Clients');

        if ($this->database->scalar('SELECT id FROM download_client WHERE enabled = 1 LIMIT 1') === null) {
            $befunde[] = ['warning', 'download_client', 'Es ist kein aktiver Download-Client eingerichtet.'];
        }

        $progress->report(65, 'Metadaten');

        if ((string) $this->config->setting('tmdb_api_key', '') === '') {
            $befunde[] = ['warning', 'metadata_key', 'Ohne TMDB-Schlüssel gibt es weder Beschreibungen noch Folgenlisten.'];
        }

        $ohneMetadaten = (int) $this->database->scalar(
            'SELECT COUNT(*) FROM media_item WHERE last_info_sync IS NULL'
        );

        if ($ohneMetadaten > 0) {
            $befunde[] = ['warning', 'metadata_missing', sprintf(
                '%d %s ohne Metadaten. Zu ihnen kann nicht gezielt gesucht werden.',
                $ohneMetadaten, $ohneMetadaten === 1 ? 'Eintrag' : 'Einträge'
            )];
        }

        $progress->report(80, 'Warteschlange und Protokoll');

        // Was an einem Hindernis haengt, steht hier sofort, mit Ursache: der
        // Import meldet es selbst und stoesst diese Pruefung an. Bis 0.8.12
        // zaehlte ein Hinweis erst nach einem Tag, ohne zu sagen, woran es
        // lag.
        foreach ($this->hindernisse() as $befund) {
            $befunde[] = $befund;
        }

        // Ein Download, der laedt und nicht vorankommt. Die Frist fuer den
        // Abbruch (download_timeout_days) ist bewusst grosszuegig; gemeldet
        // wird es vorher, nach zwei Stunden ohne Fortschritt.
        $festgefahren = (int) $this->database->scalar(
            "SELECT COUNT(*) FROM queue_item
              WHERE status = 'downloading' AND fortschritt_am < DATE_SUB(NOW(), INTERVAL 2 HOUR)"
        );

        if ($festgefahren > 0) {
            $befunde[] = ['warning', 'queue', sprintf(
                '%d %s seit über zwei Stunden nicht voran. Steht der Newsserver, oder ist das Kontingent erschöpft?',
                $festgefahren,
                $festgefahren === 1 ? 'Download kommt' : 'Downloads kommen'
            )];
        }

        /*
         * Geholt, aber nirgends vermerkt.
         *
         * Ein Zugriff hinterlaesst zwei Spuren: eine Zeile im Verlauf und eine
         * in der Warteschlange. Bleibt die zweite aus, laedt der Client
         * trotzdem — nur sieht Foyer nie etwas davon. `ProcessImports` laeuft
         * ueber die Warteschlange, also wird die fertige Datei nie eingeraeumt.
         * Sie liegt im Ablageordner, bis jemand von Hand nachsieht.
         *
         * Das geschieht zum Beispiel, wenn NZBGet nach dem Leeren seines
         * Verlaufs wieder kleine Kennungen vergibt, und ohne diese Pruefung
         * faellt es niemandem auf.
         *
         * Gezaehlt wird eng: nur was noch offen ist. Ein Zugriff, der ins
         * Leere lief und dessen Folge inzwischen auf anderem Weg da ist,
         * braucht keine Meldung mehr. Sonst ginge der eine Befund, der zaehlt,
         * zwischen den erledigten unter.
         *
         * Zwei Minuten Karenz, damit ein Zugriff von eben nicht mitten im
         * Schreiben erwischt wird. Zurueck wird nur einen Tag geblickt: nach
         * zwei Tagen raeumt die Wartung gescheiterte Auftraege weg, und mit
         * dem frueheren Fenster von drei Tagen galt jeder davon am dritten Tag
         * als «geholt, aber in keiner Warteschlange».
         */
        $verwaist = $this->database->all(
            "SELECT h.source_title, i.title AS eintrag
               FROM history h
               JOIN media_item i ON i.id = h.item_id
              WHERE h.event_type = 'grabbed'
                AND h.occurred_at BETWEEN DATE_SUB(NOW(), INTERVAL 1 DAY)
                                      AND DATE_SUB(NOW(), INTERVAL 2 MINUTE)
                AND NOT EXISTS (SELECT 1 FROM queue_item q WHERE q.title = h.source_title)
                AND NOT EXISTS (SELECT 1 FROM media_file f WHERE f.scene_name = h.source_title)
                AND NOT EXISTS (SELECT 1 FROM media_unit u
                                  JOIN unit_file uf ON uf.unit_id = u.id
                                 WHERE u.item_id = h.item_id
                                   AND (h.unit_id IS NULL OR u.id = h.unit_id))
           ORDER BY h.occurred_at DESC
              LIMIT 10"
        );

        if ($verwaist !== []) {
            $namen = array_slice(array_column($verwaist, 'eintrag'), 0, 3);

            $befunde[] = ['warning', 'zugriff_ohne_auftrag', sprintf(
                '%d %s wurde geholt, steht aber in keiner Warteschlange: %s%s. '
                . 'Der Download-Client lädt womöglich, ohne dass Foyer es einräumt.',
                count($verwaist),
                count($verwaist) === 1 ? 'Release' : 'Releases',
                implode(', ', $namen),
                count($verwaist) > 3 ? ' und weitere' : ''
            )];
        }

        $fehler = (int) $this->database->scalar(
            "SELECT COUNT(*) FROM app_log WHERE level = 'error' AND logged_at > DATE_SUB(NOW(), INTERVAL 1 DAY)"
        );

        if ($fehler > 0) {
            $befunde[] = ['warning', 'log', "In den letzten 24 Stunden sind $fehler Fehler protokolliert worden."];
        }

        // Der Datenbankstand muss zum Programm passen, sonst fehlen Spalten,
        // die der Code voraussetzt.
        $schema = $this->config->settingInt('schema_version');

        if ($schema < \App\Core\Version::SCHEMA) {
            $befunde[] = ['error', 'schema', sprintf(
                'Die Datenbank steht auf Stand %d, das Programm erwartet %d. Führe das Update aus.',
                $schema, \App\Core\Version::SCHEMA
            )];
        }

        // Alte Befunde verwerfen und die neuen hinschreiben: die Tabelle ist
        // eine Momentaufnahme, keine Chronik. Die Spalte source ist eindeutig,
        // deshalb bekommt jeder Befund eine eigene Quelle.
        $this->database->execute('DELETE FROM health_check');

        // Sicherheitsnetz gegen doppelte Quellen: kaeme spaeter ein zweiter
        // Befund derselben Art dazu, scheiterte sonst die ganze Pruefung an
        // einem Schluesselkonflikt, statt den Befund anzuzeigen.
        $vergeben = [];

        foreach ($befunde as [$stufe, $quelle, $meldung]) {
            $eindeutig = $quelle;

            for ($n = 2; isset($vergeben[$eindeutig]); $n++) {
                $eindeutig = $quelle . '_' . $n;
            }

            $vergeben[$eindeutig] = true;

            $this->database->insert('health_check', [
                'level'   => $stufe,
                'source'  => $eindeutig,
                'message' => $meldung,
            ]);
        }

        if ($befunde === []) {
            $this->database->insert('health_check', [
                'level'   => 'ok',
                'source'  => 'system',
                'message' => 'Alles in Ordnung.',
            ]);
        }

        $schwer = count(array_filter($befunde, static fn (array $b): bool => $b[0] === 'error'));

        $meldung = $befunde === []
            ? 'Alles in Ordnung.'
            : sprintf('%d Befunde, davon %d schwerwiegend.', count($befunde), $schwer);

        $progress->report(100, $meldung);
        $this->logger->info("Zustandsprüfung: $meldung");
    }

    /**
     * Auftraege, die an einem Hindernis haengen, zusammengefasst je Ursache
     * und Ort.
     *
     * Was an der Umgebung liegt, ist ein Fehler: es geht erst weiter, wenn
     * jemand den Zielordner, den Platz oder die Einstellung in Ordnung bringt.
     * Eine Datei in Benutzung zaehlt erst ab dem dritten Fehlversuch, ein
     * unbekannter Fehler gleich.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function hindernisse(): array
    {
        $befunde = [];

        foreach ($this->database->all(
            "SELECT hindernis, hindernis_pfad, MAX(hindernis_bedarf) AS bedarf,
                    MAX(versuche) AS versuche, COUNT(*) AS anzahl
               FROM queue_item
              WHERE status = 'warning' AND hindernis IS NOT NULL
           GROUP BY hindernis, hindernis_pfad
           ORDER BY hindernis, hindernis_pfad"
        ) as $zeile) {
            $art    = (string) $zeile['hindernis'];
            $pfad   = (string) ($zeile['hindernis_pfad'] ?? '');
            $anzahl = (int) $zeile['anzahl'];

            if ($art === \App\Library\Importhindernis::BELEGT && (int) $zeile['versuche'] < 3) {
                continue;
            }

            $wer = $anzahl === 1 ? 'Ein Import wartet' : "$anzahl Importe warten";

            $satz = match ($art) {
                'ziel'         => sprintf('%s: in %s lässt sich nicht schreiben, oder der Ordner ist nicht erreichbar.', $wer, $pfad),
                'platz'        => sprintf('%s: auf %s fehlt Platz, nötig sind %s frei.', $wer, $pfad,
                    \App\Library\Importhindernis::groesse((int) $zeile['bedarf'])),
                'quelle'       => sprintf('%s: die Ablage %s ist nicht erreichbar.', $wer, $pfad),
                'einstellung'  => $pfad === 'unrar'
                    ? sprintf('%s: im Ablageordner liegen Archive, und Foyer findet kein unrar zum Nachentpacken.', $wer)
                    : sprintf('%s: es ist kein passender Wurzelordner eingerichtet.', $wer),
                'entpackplatz' => sprintf('%s: der Download-Client konnte mangels Platz auf %s nicht entpacken.',
                    $anzahl === 1 ? 'Ein Download wartet' : "$anzahl Downloads warten", $pfad !== '' ? $pfad : 'dem Laufwerk'),
                'belegt'       => sprintf('%s: eine Datei ist seit mehreren Versuchen in Benutzung.', $wer),
                default        => sprintf('%s nach einem Fehler auf den nächsten Versuch (siehe Warteschlange).', $wer),
            };

            $umgebung = in_array($art, \App\Library\Importhindernis::UMGEBUNG, true);

            $befunde[] = [
                $umgebung ? 'error' : 'warning',
                'import_' . $art,
                $satz . ($umgebung
                    ? ($anzahl === 1 ? ' Er läuft' : ' Sie laufen') . ' von selbst an, sobald das behoben ist.'
                    : ''),
            ];
        }

        return $befunde;
    }
}
