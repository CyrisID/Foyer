<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Task\AbstractTask;
use App\Task\TaskProgress;

/**
 * Raeumt auf, was sonst unbegrenzt weiterwaechst.
 *
 * Ohne diese Aufgabe laeuft eine Installation nach Monaten unbeaufsichtigten
 * Betriebs in drei Probleme: das Protokoll fuellt die Datenbank, der Verlauf
 * macht seine eigene Seite langsam, und im Papierkorb sammeln sich ersetzte
 * Dateien, bis die Platte voll ist.
 *
 * Geloescht wird in Haeppchen und mit grosszuegigen Fristen. Lieber ein paar
 * Zeilen zu viel behalten als eine Spur verlieren, die man beim Suchen eines
 * Fehlers gebraucht haette.
 */
class HousekeepingTask extends AbstractTask
{
    /** Wie lange die einzelnen Spuren bleiben. */
    private const FRISTEN = [
        'protokoll_debug' => 3,
        'protokoll'       => 30,
        'verlauf'         => 365,
        'auftraege'       => 14,
        'sitzungen'       => 0,   // abgelaufene sofort
        'sicherungen'     => 30,  // Datenbanksicherungen in Tagen
        'bilder'          => 60,  // zwischengespeicherte Bilder in Tagen
        // Abgelegte TMDB-Abrufe (Darsteller, Filme, Reihen) gelten drei bis
        // sieben Tage; was laenger liegt, wird ohnehin neu geholt.
        'abrufe'          => 14,
        // Welches Poster zu einem Werk unter Entdecken gehoert, gilt sechzig
        // Tage (PosterSuche); danach wird einmal neu gefragt.
        'poster'          => 60,
        'anmeldeversuche' => 7,   // Fehlversuche bei der Anmeldung
        // Importierte Auftraege blieben bisher fuer immer stehen. Was sie
        // erzaehlen, steht laengst im Verlauf; in der Warteschlange sind sie
        // nur noch Ballast, den jede Abfrage mitliest.
        'auftraege_fertig' => 14,
        // Gescheiterte kuerzer als erledigte: sie sind eine Quittung, kein
        // Nachschlagewerk. Was sie erzaehlen, steht im Verlauf, und die Suche
        // nach Ersatz laeuft laengst.
        'auftraege_kaputt' => 2,
        // Der Anfragezaehler: ein paar Zeilen je Indexer und Tag sind nichts,
        // aber ewig muessen sie auch nicht liegen.
        'anfragen'         => 90,
    ];

    /**
     * Wie viele Programmstände aufgehoben werden.
     *
     * Nicht nach Alter, sondern nach Anzahl: ein Rückweg ist so viel wert wie
     * die Fassung, zu der er zurückführt, und die letzte ist die wichtigste.
     * Bei fünf Ständen reicht es, um über ein missratenes Update
     * hinwegzukommen, und jeder kostet rund die Größe des Quellstands.
     */
    private const PROGRAMMSTAENDE = 5;

    /**
     * So viele Datenbanksicherungen bleiben in jedem Fall.
     *
     * Auch wenn sie älter sind als die Frist: ohne diese Untergrenze stünde
     * nach einer längeren Pause gar keine mehr bereit, und genau dann braucht
     * man sie.
     */
    private const SICHERUNGEN_MINDESTENS = 3;

    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        $bilanz = [];

        $progress->report(10, 'Protokoll');

        // Debug-Zeilen sind nur beim Suchen eines Fehlers interessant und
        // machen den Loewenanteil der Zeilen aus.
        $bilanz['Protokollzeilen'] =
            $this->loeschen('DELETE FROM app_log WHERE level = ? AND logged_at < DATE_SUB(NOW(), INTERVAL ? DAY)',
                ['debug', self::FRISTEN['protokoll_debug']])
            + $this->loeschen('DELETE FROM app_log WHERE logged_at < DATE_SUB(NOW(), INTERVAL ? DAY)',
                [self::FRISTEN['protokoll']]);

        $progress->report(30, 'Verlauf');
        $bilanz['Verlaufszeilen'] = $this->loeschen(
            'DELETE FROM history WHERE occurred_at < DATE_SUB(NOW(), INTERVAL ? DAY)',
            [self::FRISTEN['verlauf']]
        );

        $progress->report(45, 'Abgearbeitete Aufträge');
        $bilanz['Aufträge'] = $this->loeschen(
            "DELETE FROM command WHERE status IN ('completed', 'failed', 'aborted')
               AND ended_at < DATE_SUB(NOW(), INTERVAL ? DAY)",
            [self::FRISTEN['auftraege']]
        );

        $bilanz['Anfragezähler'] = $this->loeschen(
            'DELETE FROM indexer_usage WHERE stunde < DATE_SUB(NOW(), INTERVAL ? DAY)',
            [self::FRISTEN['anfragen']]
        );

        // Erst beim Client abgeben, dann vergessen. Der Eintrag war die einzige
        // Verbindung zum Ordner in «complete»; nach zwei Tagen verschwand er,
        // und der Ordner blieb liegen, ohne dass ihn noch jemand kannte.
        $bilanz['beim Client gelöschte Downloads'] = $this->gescheiterteAbgeben();

        $bilanz['Gescheiterte Downloads'] = $this->loeschen(
            // Ein Hinweis ohne Ursache gehoert dazu: dort passiert nichts
            // mehr, und bisher blieben diese Zeilen fuer immer stehen.
            // Einer mit Hindernis nicht: dort liegt ein fertiger Download und
            // wartet auf Platz, einen Zielordner oder eine Einstellung. Ihn
            // nach zwei Tagen zu vergessen hiesse, die Daten aufzugeben.
            "DELETE FROM queue_item WHERE (status = 'failed' OR (status = 'warning' AND hindernis IS NULL))
               AND added_at < DATE_SUB(NOW(), INTERVAL ? DAY)",
            [self::FRISTEN['auftraege_kaputt']]
        );

        $progress->report(50, 'Erledigte Downloads');
        // Die Verknuepfungen zu den Folgen gehen per Fremdschluessel mit.
        $bilanz['Erledigte Downloads'] = $this->loeschen(
            "DELETE FROM queue_item WHERE status = 'imported'
               AND added_at < DATE_SUB(NOW(), INTERVAL ? DAY)",
            [self::FRISTEN['auftraege_fertig']]
        );

        $progress->report(55, 'Abgelaufene Sitzungen');
        $bilanz['Sitzungen'] = $this->loeschen('DELETE FROM app_session WHERE expires_at < NOW()');

        $progress->report(50, 'Alte Sicherungen');
        [$bilanz['Datenbanksicherungen'], $bilanz['Programmstände']] = $this->sicherungenAufraeumen();

        // Ueber loeschen() wie alle anderen Posten. execute() gibt die
        // Anweisung zurueck, nicht die Zahl: die Bilanz rechnete ein Objekt
        // zusammen, PHP warnte jede Nacht, und die geloeschten
        // Anmeldeversuche standen in keiner Meldung.
        $bilanz['Anmeldeversuche'] = $this->loeschen(
            'DELETE FROM login_attempt WHERE versucht_am < DATE_SUB(NOW(), INTERVAL ? DAY)',
            [self::FRISTEN['anmeldeversuche']]
        );

        $progress->report(52, 'Zwischengespeicherte Bilder');
        $bilanz['Bilder'] = $this->bilderAufraeumen();
        $bilanz['abgelegte Abrufe'] = $this->abrufeAufraeumen();

        $progress->report(55, 'Tabellenstatistiken');
        $this->statistikenAuffrischen();

        $progress->report(60, 'Hängengebliebener Zulauf');
        $bilanz['aufgelöste Zulaufeinträge'] = $this->zulaufAufloesen();

        $progress->report(65, 'Verwaiste Einträge');
        $bilanz['verwaiste Dateien'] = $this->verwaisteDateien();

        $progress->report(80, 'Papierkorb');
        $bilanz['Papierkorbdateien'] = $this->papierkorbLeeren();

        $progress->report(95, 'Tabellen optimieren');
        $this->tabellenOptimieren();

        $gesamt = array_sum($bilanz);
        $teile  = [];

        foreach ($bilanz as $was => $wieviel) {
            if ($wieviel > 0) {
                $teile[] = "$wieviel $was";
            }
        }

        $meldung = $gesamt === 0 ? 'Nichts aufzuräumen.' : 'Entfernt: ' . implode(', ', $teile) . '.';

        $progress->report(100, $meldung);
        $this->logger->info("Aufräumen: $meldung");
    }

    /**
     * Holt Eintraege aus dem Zulauf zurueck, um die sich niemand mehr kuemmert.
     *
     * Der Zulauf endet normalerweise beim Import oder beim gemeldeten
     * Fehlschlag. Beides kann ausbleiben: der Dienst stand still, der
     * Download-Client wurde neu aufgesetzt, jemand hat den Auftrag von Hand
     * entfernt. Der Eintrag waere dann fuer immer aus dem Bestand heraus, und
     * niemand wuesste, dass es ihn gibt.
     *
     * Einen Tag Frist, damit ein laufender Download nicht mitten hinein
     * auftaucht.
     */
    private function zulaufAufloesen(): int
    {
        return $this->database->execute(
            "UPDATE media_item i
                SET i.im_zulauf = 0
              WHERE i.im_zulauf = 1
                AND i.added_at < DATE_SUB(NOW(), INTERVAL 1 DAY)
                AND NOT EXISTS (
                    SELECT 1 FROM queue_item q
                     WHERE q.item_id = i.id AND q.status NOT IN ('imported', 'failed')
                )"
        )->rowCount();
    }

    /**
     * Loescht in Haeppchen von tausend Zeilen. Ein einzelnes DELETE ueber
     * Hunderttausende Zeilen haelt die Tabelle waehrenddessen fest; die
     * Oberflaeche stuende so lange still.
     *
     * @param list<mixed> $parameter
     */
    private function loeschen(string $sql, array $parameter = []): int
    {
        $gesamt = 0;

        do {
            $anzahl = $this->database->execute($sql . ' LIMIT 1000', $parameter)->rowCount();
            $gesamt += $anzahl;

            if ($anzahl === 1000) {
                usleep(50_000);
            }
        } while ($anzahl === 1000 && $gesamt < 500_000);

        return $gesamt;
    }

    /**
     * Dateieintraege ohne Verknuepfung zu einer Einheit.
     *
     * Sie entstehen, wenn ein Import zwischen dem Anlegen der Datei und dem
     * Verknuepfen abbricht. Sie zaehlen sonst stillschweigend in den belegten
     * Platz hinein und tauchen nirgends auf.
     */
    private function verwaisteDateien(): int
    {
        return $this->loeschen(
            'DELETE FROM media_file
              WHERE added_at < DATE_SUB(NOW(), INTERVAL 1 DAY)
                AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.file_id = media_file.id)'
        );
    }

    /** Loescht im Papierkorb, was laenger liegt als eingestellt. */
    private function papierkorbLeeren(): int
    {
        $korb = trim((string) $this->config->setting('recycle_bin_path', ''));
        $tage = max(0, $this->config->settingInt('recycle_bin_days', 7));

        if ($korb === '' || $tage === 0 || !is_dir($korb)) {
            return 0;
        }

        $grenze   = time() - $tage * 86400;
        $geloescht = 0;

        // Der Papierkorb ist nach Tagen gegliedert; es reicht, die Ordner
        // durchzugehen, die zu alt sind.
        foreach (glob(rtrim($korb, '/\\') . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $ordner) {
            if (filemtime($ordner) > $grenze) {
                continue;
            }

            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($ordner, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            ) as $eintrag) {
                if ($eintrag->isDir() ? @rmdir($eintrag->getPathname()) : @unlink($eintrag->getPathname())) {
                    $geloescht += $eintrag->isDir() ? 0 : 1;
                }
            }

            @rmdir($ordner);
        }

        return $geloescht;
    }

    /**
     * Räumt var/backup auf.
     *
     * Bisher tat das niemand: weder das Aufräumen noch der Updater löschten
     * dort je etwas. Jedes eingespielte Paket legt zwei Dateien ab — eine
     * Datenbanksicherung und ein ZIP des bisherigen Programmstands — und der
     * Zeitplan eine weitere je Woche. Nach zwanzig Updates liegen dort vierzig
     * Dateien, die nie jemand wieder anfasst; der Programmstand allein wiegt
     * je Stück so viel wie der Quellstand.
     *
     * Zwei verschiedene Regeln, weil es zwei verschiedene Dinge sind:
     * Datenbanksicherungen altern (eine von gestern ist besser als eine von
     * vorletztem Jahr), Programmstände dagegen zählen (der Rückweg zur
     * vorigen Fassung ist der einzige, den man je geht).
     *
     * @return array{0:int, 1:int} gelöschte Sicherungen und Programmstände
     */
    private function sicherungenAufraeumen(): array
    {
        $ordner = dirname(__DIR__, 3) . '/var/backup';

        if (!is_dir($ordner)) {
            return [0, 0];
        }

        $weg = static function (array $dateien): int {
            $n = 0;

            foreach ($dateien as $datei) {
                if (@unlink($datei)) {
                    $n++;
                }
            }

            return $n;
        };

        // Datenbanksicherungen: nach Alter, aber nie unter die Untergrenze.
        $dumps = glob($ordner . '/*.sql') ?: [];
        usort($dumps, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        $grenze = time() - self::FRISTEN['sicherungen'] * 86400;
        $alte   = array_filter(
            array_slice($dumps, self::SICHERUNGEN_MINDESTENS),
            static fn (string $d): bool => filemtime($d) < $grenze
        );

        // Programmstände: nach Anzahl.
        $staende = glob($ordner . '/*_programm-*.zip') ?: [];
        usort($staende, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        return [$weg($alte), $weg(array_slice($staende, self::PROGRAMMSTAENDE))];
    }

    /**
     * Wirft zwischengespeicherte Bilder weg, die lange niemand wollte.
     *
     * Nach Zugriff, nicht nach Alter: ein Poster, das jede Woche gebraucht
     * wird, soll bleiben, auch wenn es vor einem Jahr geholt wurde. Wechselt
     * ein Bild bei Plex, aendert sich sein Pfad und damit der Schluessel — die
     * alte Datei wird dann von selbst nicht mehr angefasst und faellt hier
     * heraus.
     */
    private function bilderAufraeumen(): int
    {
        $ordner = dirname(__DIR__, 3) . '/var/cache/bilder';

        if (!is_dir($ordner)) {
            return 0;
        }

        $grenze = time() - self::FRISTEN['bilder'] * 86400;
        $weg    = 0;

        foreach (glob($ordner . '/*/*') ?: [] as $datei) {
            if (is_file($datei) && fileatime($datei) < $grenze && @unlink($datei)) {
                $weg++;
            }
        }

        return $weg;
    }

    /**
     * Wirft abgelegte TMDB-Abrufe weg, die niemand mehr liest.
     *
     * Jede besuchte Darstellerseite legt eine Datei ab, jede Vorschau und
     * jede Reihe ebenso, und unter Entdecken jedes Werk die Zuordnung zu
     * seinem Poster. Gelesen werden sie nur innerhalb ihrer Frist; danach
     * holt die Seite neu und schreibt darueber. Wer nie wieder besucht wird,
     * blieb bisher bis zum naechsten Update liegen.
     */
    private function abrufeAufraeumen(): int
    {
        $weg = 0;

        // Ohne GLOB_BRACE: das kennt nicht jede Plattform.
        foreach (['person' => 'abrufe', 'film' => 'abrufe', 'reihe' => 'abrufe', 'poster' => 'poster'] as $art => $frist) {
            $grenze = time() - self::FRISTEN[$frist] * 86400;

            foreach (glob(dirname(__DIR__, 3) . '/var/cache/' . $art . '-*.json') ?: [] as $datei) {
                if (is_file($datei) && filemtime($datei) < $grenze && @unlink($datei)) {
                    $weg++;
                }
            }
        }

        return $weg;
    }

    /**
     * Frischt die Tabellenstatistiken auf, nach denen der Optimierer plant.
     *
     * InnoDB schaetzt sie und rechnet sie erst nach, wenn sich ein guter Teil
     * der Tabelle geaendert hat. Ein grosser Scan oder Import haengt aber auf
     * einen Schlag zehntausende Zeilen an, und danach plant der Optimierer nach
     * veralteten Zahlen. Gemessen: dieselbe Abfrage fuer «In Bearbeitung» brauchte
     * mit alten Statistiken 96 Millisekunden und mit frischen 0,8 — der
     * Optimierer griff die falsche Tabelle zuerst und musste am Ende alles
     * sortieren, statt den vorhandenen Index rueckwaerts zu lesen.
     *
     * ANALYZE liest nur Stichproben und dauert bei diesen Groessen
     * Millisekunden.
     */
    private function statistikenAuffrischen(): void
    {
        $tabellen = ['media_item', 'media_unit', 'media_group', 'media_file', 'unit_file', 'queue_item'];

        foreach ($tabellen as $tabelle) {
            try {
                $this->database->execute("ANALYZE TABLE `$tabelle`");
            } catch (\Throwable $fehler) {
                $this->logger->warn("Statistik von $tabelle nicht aufgefrischt: " . $fehler->getMessage());
            }
        }
    }

    /**
     * Gibt den Platz frei, den geloeschte Zeilen belegt halten.
     *
     * InnoDB gibt ihn von sich aus nicht ans Dateisystem zurueck. Bei den
     * kleinen Tabellen hier dauert das Sekunden, nicht Minuten.
     */
    private function tabellenOptimieren(): void
    {
        foreach (['app_log', 'history', 'command', 'app_session'] as $tabelle) {
            try {
                $this->database->execute("OPTIMIZE TABLE `$tabelle`");
            } catch (\Throwable $fehler) {
                $this->logger->debug("Tabelle $tabelle nicht optimiert: " . $fehler->getMessage());
            }
        }
    }

    /**
     * Gibt die gescheiterten Auftraege, die gleich vergessen werden, beim
     * Client ab, sofern er so eingestellt ist.
     *
     * «failed» ist ein gescheiterter Download, dafuer gilt «gescheiterte
     * entfernen». Ein Hinweis ohne Ursache stammt aus einem Clientstatus, den
     * Foyer nicht kannte; dafuer gilt «fertige entfernen». Einer mit Hindernis
     * wartet noch und bleibt (siehe oben).
     */
    private function gescheiterteAbgeben(): int
    {
        $abmeldung = new \App\Download\Abmeldung($this->database, $this->httpClient(), $this->logger);
        $anzahl    = 0;

        foreach ($this->database->all(
            "SELECT * FROM queue_item WHERE (status = 'failed' OR (status = 'warning' AND hindernis IS NULL))
               AND added_at < DATE_SUB(NOW(), INTERVAL ? DAY)",
            [self::FRISTEN['auftraege_kaputt']]
        ) as $eintrag) {
            $schalter = $eintrag['status'] === 'failed' ? 'remove_failed' : 'remove_completed';

            if ($abmeldung->loeschen($eintrag, $schalter)) {
                $anzahl++;
            }
        }

        return $anzahl;
    }

    /** Ueberschreibbar, damit Tests ein Doppel unterschieben koennen. */
    protected function httpClient(): \App\Core\HttpClientInterface
    {
        return new \App\Core\HttpClient();
    }

}
