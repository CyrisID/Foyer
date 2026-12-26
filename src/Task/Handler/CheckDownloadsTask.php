<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Core\HttpClient;
use App\Core\HttpClientInterface;
use App\Download\DownloadClientFactory;
use App\Download\DownloadClientInterface;
use App\Download\DownloadItem;
use App\Download\Wiedervorlage;
use App\Library\Importhindernis;
use App\Task\AbstractTask;
use App\Task\CommandQueue;
use App\Task\TaskProgress;

/**
 * Fragt bei den Download-Clients nach, wie es um die laufenden Auftraege steht.
 *
 * Die Aufgabe entscheidet nichts und verschiebt nichts, sie gleicht nur ab.
 * Fertige Downloads bekommen den Zustand "completed" und werden danach von
 * ProcessImports abgeholt. Diese Trennung hat einen Grund: ein Import kann
 * lange dauern und fehlschlagen, das Nachfuehren des Fortschritts soll davon
 * nicht abhaengen.
 */
class CheckDownloadsTask extends AbstractTask
{
    /** Kam oder ging ein Hindernis? Dann gehoert der Zustand neu geprueft. */
    private bool $zustandPruefen = false;

    /** So oft wird das Entpacken beim Client neu angestossen, dann aufgegeben. */
    private const ENTPACKEN_HOECHSTENS = 6;

    /** Minuten zwischen zwei Laeufen, solange nichts offen ist. */
    public const TAKT_IM_LEERLAUF = 10;

    /**
     * Ohne offene Auftraege genuegt alle zehn Minuten ein Blick auf den Client.
     *
     * Bis 0.8.29 lief der Abgleich auch dann jede Minute: rund 1.440 Auftraege
     * am Tag mit je sechs Schreibvorgaengen, fast alle ohne Befund, und die
     * Auftragstabelle machte den groessten Teil jeder Sicherung aus. Zu tun
     * gibt es im Leerlauf nur zweierlei: merken, ob der Client erreichbar ist,
     * und seinen Zustand fuer die Warteschlange. Beides vertraegt zehn Minuten.
     * Sobald etwas offen ist, gilt wieder der Takt aus dem Zeitplan; ein neuer
     * Auftrag wartet also hoechstens eine Minute.
     *
     * @return int|null Minuten bis zum naechsten Lauf, null ausserhalb des Leerlaufs
     */
    public static function leerlaufTakt(\App\Core\Database $db): ?int
    {
        return $db->scalar("SELECT 1 FROM queue_item WHERE status <> 'imported' LIMIT 1") === null
            ? self::TAKT_IM_LEERLAUF
            : null;
    }

    /**
     * Stoerungen einzelner Auftraege, die schon gemeldet sind. Der Worker
     * laeuft dauerhaft, und derselbe Fehler jede Minute im Protokoll drueckte
     * alles andere hinaus.
     *
     * @var array<string, true>
     */
    private static array $gestoert = [];

    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        $this->zustandPruefen = false;

        // Zuerst, was an einem Hindernis haengt und jetzt weiterkann. Das
        // braucht keinen Download-Client: die Dateien liegen ja schon da.
        $vorgelegt = $this->hindernisseWiedervorlegen();

        $clients = $this->database->all('SELECT * FROM download_client WHERE enabled = 1 ORDER BY id');

        if ($clients === []) {
            if ($vorgelegt > 0) {
                (new CommandQueue($this->database))->push('ProcessImports', [], 2, 'system');
            }

            $progress->report(100, 'Kein Download-Client eingerichtet.');

            return;
        }

        $factory = new DownloadClientFactory($this->httpClient());

        $updated   = 0;
        $completed = 0;
        $failed    = 0;
        $entfernt  = 0;
        $vanished  = 0;

        foreach ($clients as $position => $row) {
            // Die Zwischenmeldung nur bei mehreren Clients: bei einem ist sie
            // ein Schreibvorgang je Minute, den niemand zu sehen bekommt.
            if (count($clients) > 1) {
                $progress->report(
                    (int) round($position / count($clients) * 100),
                    sprintf('Frage %s ab.', $row['name'])
                );
            }

            // Was zu diesem Client in der Warteschlange steht. Auch die
            // gescheiterten kommen mit (siehe unten).
            $queue = $this->database->all(
                "SELECT q.*, (q.wieder_ab IS NULL OR q.wieder_ab <= NOW()) AS wieder_faellig
                   FROM queue_item q
                  WHERE q.download_client_id = ? AND q.status <> 'imported'",
                [(int) $row['id']]
            );

            // Steht nichts an, genuegt die Zustandsfrage: ob er erreichbar ist
            // und ob er steht. Warteschlange und Verlauf des Clients — bei
            // NZBGet der Verlauf ohne Begrenzung — wurden sonst jede Minute
            // geholt und gelesen, produktiv in drei von vier Laeufen fuer nichts.
            if ($queue === []) {
                try {
                    $client  = $factory->create($row);
                    $zustand = $client->zustand();
                } catch (\Throwable $error) {
                    $this->stoerungMelden($row, $error->getMessage());
                    continue;
                }

                $this->stoerungBeendet($row);
                $this->stillstandPruefen($row, $client, $zustand);

                continue;
            }

            try {
                $client = $factory->create($row);
                $items  = [];

                // Ohne Kategoriefilter.
                //
                // Frueher wurde je eingestellter Kategorie gefragt. Das konnte
                // genau den Auftrag verstecken, den man sucht: heisst die
                // Kategorie in Foyer «Filme» und in NZBGet «filme», oder hat
                // jemand sie dort umbenannt, ist der Auftrag fuer Foyer
                // verschwunden — waehrend der Client ihn seelenruhig zu Ende
                // laedt. Zugeordnet wird ohnehin ueber die eindeutige Kennung
                // des Auftrags, nicht ueber die Kategorie; der Filter hat also
                // nie etwas beigetragen ausser diesem Fehler.
                foreach ($client->items('') as $item) {
                    $items[$item->downloadId] = $item;
                }

                $this->logger->debug(sprintf(
                    '%s meldet %d Aufträge: %s',
                    $row['name'],
                    count($items),
                    implode(', ', array_map(
                        static fn (\App\Download\DownloadItem $i): string
                            => sprintf('%s=%s', $i->downloadId, $i->status),
                        $items
                    )) ?: 'keine'
                ));
            } catch (\Throwable $error) {
                $this->stoerungMelden($row, $error->getMessage());
                continue;
            }

            $this->stoerungBeendet($row);
            $this->stillstandPruefen($row, $client);

            // Auch die gescheiterten kommen mit (Abfrage oben).
            //
            // Sie waren bisher ausgeschlossen, und damit war «fehlgeschlagen»
            // eine Sackgasse ohne Ausgang: der Auftrag wurde nie wieder
            // angesehen, auch wenn beim Client laengst etwas Brauchbares lag.
            // Wer «Abgleichen» drueckte, bekam jedes Mal dieselbe Null.
            //
            // Sie werden allerdings nur AUFGEWERTET, nie erneut abgewertet:
            // sonst schriebe jeder Lauf im Minutentakt denselben Fehlschlag in
            // den Verlauf.

            $this->logger->debug(sprintf(
                '%d offene Aufträge in der Warteschlange zu %s: %s',
                count($queue),
                $row['name'],
                implode(', ', array_map(
                    static fn (array $q): string
                        => sprintf('%s (%s)', $q['download_id'], $q['status']),
                    $queue
                ))
            ));

            foreach ($queue as $entry) {
                // Ein Auftrag, der stoert, haelt die anderen nicht auf.
                //
                // Bis 0.8.12 brach eine einzige Ausnahme den ganzen Abgleich
                // ab, und weil derselbe Auftrag beim naechsten Lauf wieder
                // zuerst kam, jeden weiteren auch: ein Zwilling, dessen
                // Kennung schon vergeben war, liess das UPDATE am eindeutigen
                // Schluessel scheitern, und kein Download wurde mehr fertig.
                try {
                    $downloadId  = (string) $entry['download_id'];

                    // An einem Hindernis entscheidet nicht der Client.
                    //
                    // Haengt der Import (Platz, Zielordner, Ablage, Einstellung),
                    // legt hindernisseWiedervorlegen() den Auftrag vor, sobald die
                    // Ursache behoben ist — auch wenn der Client ihn laengst aus
                    // seinem Verlauf entfernt hat. Konnte der Client mangels Platz
                    // nicht entpacken, stoesst dieser Abgleich das Entpacken neu
                    // an. Ist der Client inzwischen von selbst weiter (jemand hat
                    // es dort von Hand angestossen), gilt wieder, was er meldet.
                    if ((string) $entry['status'] === 'warning' && ($entry['hindernis'] ?? null) !== null) {
                        if ($entry['hindernis'] !== Importhindernis::ENTPACKPLATZ) {
                            continue;
                        }

                        if (($items[$downloadId] ?? null)?->status === 'platzmangel') {
                            $this->entpackplatz($row, $client, $entry, $items[$downloadId]);
                            continue;
                        }
                    }

                    /*
                     * Foyer hat sich diesen Auftrag schon angesehen.
                     *
                     * «failed» ist keine Meldung des Clients, sondern das Ergebnis
                     * eines Importversuchs oder eines Fehlschlags beim Client. Er
                     * wird nur noch AUFGEWERTET, wenn beim Client inzwischen etwas
                     * Brauchbares liegt (siehe unten).
                     *
                     * «warning» gehoerte bis 0.8.12 dazu und meinte «der Import ist
                     * voruebergehend gescheitert». Das steht jetzt mit Ursache in
                     * «hindernis» (oben). Ein Hinweis ohne Ursache kommt nur noch
                     * von einem Clientstatus, den Foyer nicht kennt, und laeuft
                     * deshalb durch die normale Fortschreibung.
                     */
                    $schonRaus   = (string) $entry['status'] === 'failed';

                    // Fertig, aber noch nicht importiert: das entscheidet der
                    // Import. Kennt der Client den Auftrag nicht mehr, weil er
                    // ihn aus dem Verlauf genommen hat, ist das kein Grund, ihn
                    // als gescheitert abzuhaken und Ersatz zu suchen — die
                    // Dateien liegen ja da. Bis 0.8.12 geschah genau das, wenn
                    // der Verlauf schneller geleert wurde als importiert.
                    if ((string) $entry['status'] === 'completed' && !isset($items[$downloadId])) {
                        continue;
                    }

                    $this->logger->debug(sprintf(
                        'Auftrag %s (%s): beim Client %s',
                        $downloadId,
                        $entry['status'],
                        isset($items[$downloadId])
                            ? sprintf('%s, Ablage %s', $items[$downloadId]->status,
                                $items[$downloadId]->outputPath ?? 'keine')
                            : 'nicht gefunden'
                    ));

                    // Die Dublette weist auf ihren Zwilling.
                    //
                    // Verwirft der Client einen Auftrag als Dublette, hat ein
                    // anderer denselben Inhalt geladen — und DER ist der, auf den
                    // es ankommt. Foyer sah bisher nur auf den verworfenen: dessen
                    // Ablageordner ist leer, weil der Client die Daten der
                    // Dublette wegraeumt. Der fertige Zwilling stand daneben und
                    // wurde nie angesehen.
                    if (isset($items[$downloadId])) {
                        $zwilling = $this->zwilling($items[$downloadId], $items);

                        // Ist der Zwilling selbst ein Auftrag in Foyer, wird er
                        // dort uebernommen. Dieser hier ist dann ueberzaehlig:
                        // seine Folgen gehen an den Zwilling, er selbst ist
                        // erledigt. Seine Kennung umzuschreiben scheiterte am
                        // eindeutigen Schluessel, und mit ihm der ganze Abgleich.
                        if ($zwilling !== null && $this->zwillingVerfolgt($row, $entry, $zwilling)) {
                            continue;
                        }

                        if ($zwilling !== null) {
                            $this->logger->info(sprintf(
                                'Auftrag %s wurde als Dublette verworfen; der fertige Zwilling %s wird übernommen: %s',
                                $downloadId,
                                $zwilling->downloadId,
                                $zwilling->outputPath ?? 'ohne Ablageordner'
                            ));

                            $items[$downloadId] = $zwilling;
                        }
                    }

                    if (!isset($items[$downloadId]) && $schonRaus) {
                        // Kennt der Client ihn nicht mehr, bleibt es dabei. Das ist
                        // keine neue Erkenntnis und gehoert nicht noch einmal in
                        // den Verlauf.
                        continue;
                    }

                    if ($schonRaus) {
                        $item = $items[$downloadId];

                        // Nur der eine Fall zaehlt: beim Client liegt etwas, das
                        // sich importieren laesst.
                        //
                        // «completed» allein genuegt dafuer nicht. Der Client meldet
                        // das auch fuer einen Auftrag, dessen Ablageordner keine
                        // einzige Videodatei enthaelt — und genau daran war der
                        // Import ja gescheitert. Wer diesen Auftrag darauf hin
                        // wieder auf «fertig» setzt, schickt ihn in denselben
                        // Fehlschlag zurueck. Entscheidend ist nicht, was der
                        // Client sagt, sondern ob inzwischen etwas da liegt.
                        //
                        // Und auch das genuegt nicht, wenn der Import die Dateien
                        // bereits gesehen und sich gegen sie entschieden hat: dann
                        // liegt zwar etwas da, aber es lag beim letzten Mal schon
                        // da. «Es sind Dateien vorhanden» ist nur dann eine
                        // Veraenderung, wenn vorher keine vorhanden waren. Sonst
                        // beginnt der Kreislauf von vorn — eine Minute spaeter,
                        // mit demselben Ergebnis.
                        $bereitsGesehen = str_starts_with(
                            (string) ($entry['status_message'] ?? ''),
                            \App\Download\Abschluss::IMPORT
                        );

                        $brauchbar = !$bereitsGesehen
                            && in_array($item->status, ['completed', 'deleted'], true)
                            && $this->dateienLiegenDa($item->outputPath);

                        if (!$brauchbar) {
                            $this->logger->debug(sprintf(
                                'Auftrag %s bleibt auf «%s»: %s',
                                $downloadId,
                                (string) $entry['status'],
                                $bereitsGesehen ? 'der Import hat den Ablageordner bereits geprüft' : $item->status
                            ));

                            continue;
                        }

                        $this->database->update('queue_item', [
                            'status'         => 'completed',
                            'status_message' => $item->status === 'completed'
                                ? null
                                : 'Vom Download-Client verworfen, die Dateien liegen aber bereit',
                            'output_path'    => $item->outputPath,
                            'size_left'      => 0,
                            // Wurde der Zwilling uebernommen, gehoert seine Kennung
                            // in die Warteschlange: sonst sucht der naechste Lauf
                            // wieder den verworfenen Auftrag, und am Ende raeumte
                            // Foyer beim Client den falschen weg.
                            'download_id'    => $item->downloadId,
                        ], 'id = ?', [$entry['id']]);

                        $this->logger->info(sprintf(
                            'Gescheiterter Auftrag %s doch noch brauchbar: %s',
                            $entry['title'],
                            $item->outputPath ?? 'ohne Ablageordner'
                        ));

                        $completed++;
                        $updated++;
                        continue;
                    }

                    if (!isset($items[$downloadId])) {
                        // Der Client kennt den Auftrag nicht mehr. Das passiert,
                        // wenn jemand ihn dort geloescht hat.
                        $this->abschluss()->gescheitert(
                            $entry,
                            'Beim Download-Client nicht mehr vorhanden',
                            sperren: false,
                            austragen: false
                        );
                        $vanished++;
                        continue;
                    }

                    $item   = $items[$downloadId];
                    $fields = [
                        'status'      => self::spaltenstatus($item->status),
                        'size'        => $item->size > 0 ? $item->size : (int) $entry['size'],
                        'size_left'   => $item->sizeLeft,
                        'output_path' => $item->outputPath,
                        'download_id' => $item->downloadId,
                    ];

                    // Das Entpacken beim Client ist geglueckt: das Hindernis ist
                    // vorbei, und ein spaeteres beginnt wieder bei null. Solange er
                    // noch daran arbeitet, bleibt es vermerkt — scheitert er erneut,
                    // gilt der naechste Anstoss als Wiederholung, mit Abstand.
                    if (($entry['hindernis'] ?? null) === Importhindernis::ENTPACKPLATZ && $item->status === 'completed') {
                        $fields += ['hindernis' => null, 'hindernis_pfad' => null, 'hindernis_bedarf' => null,
                            'versuche' => 0, 'wieder_ab' => null, 'status_message' => null];
                    }

                    // Kommt der Download noch voran? Gemerkt wird der letzte
                    // Fortschritt, nicht das Holen: ein grosses Paket, das stetig
                    // laedt, darf dauern. Steht er aber tagelang, fehlen meist Teile,
                    // die nicht mehr kommen. Dann wird er abgebrochen, gesperrt und
                    // ersetzt.
                    //
                    // Die Uhr laeuft nur, solange der Client wirklich an ihm laedt.
                    // Wer in der Warteschlange wartet oder pausiert ist, steckt
                    // nicht fest: im Abzug vom 20.09. standen 42 Folgen an, die ein
                    // Zaehlen ab dem Holen nach drei Tagen alle verworfen haette.
                    // Und nicht bei pausiertem Client: dafuer kann der Release nichts.
                    //
                    // Und sie beginnt neu, wenn der Auftrag eben erst (wieder)
                    // zu laden begonnen hat: nach Tagen des Wartens auf Platz
                    // stand die Uhr noch beim Ende des Downloads, und das neu
                    // angestossene Entpacken galt sofort als Stillstand.
                    $fortschritt = $entry['fortschritt_am'] ?? null;
                    $laedt       = $item->status === 'downloading';

                    if ($fortschritt === null || !$laedt || (string) $entry['status'] !== 'downloading'
                        || $item->sizeLeft < (int) $entry['size_left']
                    ) {
                        $fortschritt = $fields['fortschritt_am'] = date('Y-m-d H:i:s');
                    }

                    $tage = $this->config->settingInt('download_timeout_days', 3);

                    if ($tage > 0
                        && $laedt
                        && $this->config->setting('client_pause_' . (int) $row['id']) === null
                        && strtotime((string) $fortschritt) < time() - $tage * 86400
                    ) {
                        $this->abschluss()->gescheitert(
                            ['download_id' => $item->downloadId] + $entry,
                            sprintf('Seit %d Tagen kein Fortschritt, vermutlich fehlen Teile', $tage)
                        );
                        $failed++;
                        continue;
                    }

                    // Ein einzeln pausierter Auftrag.
                    //
                    // Etwas anderes als ein pausierter Client: der kann laufen und
                    // trotzdem einen einzelnen Auftrag angehalten haben. Von aussen
                    // sieht beides gleich aus — nichts bewegt sich —, aber der
                    // globale Schalter hilft dem angehaltenen Auftrag nicht. Genau
                    // daran lief das selbsttaetige Fortsetzen zuerst vorbei.
                    if ($item->status === 'paused'
                        && (string) $this->config->setting('auto_resume_client', '1') === '1'
                    ) {
                        try {
                            $client->auftragFortsetzen($item->downloadId);
                            $this->logger->info(sprintf(
                                '«%s» war angehalten und wurde fortgesetzt.',
                                $entry['title']
                            ));

                            $fields['status'] = 'queued';
                        } catch (\Throwable $fehler) {
                            $this->logger->warn(sprintf(
                                '«%s» liess sich nicht fortsetzen: %s',
                                $entry['title'],
                                $fehler->getMessage()
                            ));
                        }
                    }

                    if ($item->status === 'platzmangel') {
                        // Der Client konnte mangels Platz nicht entpacken. Das ist
                        // kein Fehler des Releases: warten, bis Platz ist, und
                        // dann das Entpacken neu anstossen (entpackplatz()).
                        $this->entpackplatz($row, $client, $entry, $item);
                        continue;
                    } elseif ($item->status === 'failed') {
                        $this->abschluss()->gescheitert(
                            ['download_id' => $item->downloadId] + $entry,
                            $item->message ?? 'Download fehlgeschlagen'
                        );
                        $failed++;
                        continue;
                    } elseif ($item->status === 'deleted' && $this->dateienLiegenDa($item->outputPath)) {
                        // Verworfen, aber die Dateien sind da.
                        //
                        // Genau so sieht es aus, wenn NZBGet einen fertigen
                        // Download nachtraeglich als Dublette einstuft: der Inhalt
                        // liegt vollstaendig im Fertig-Ordner, nur die Buchfuehrung
                        // sagt «verworfen». Ihn deswegen als Fehlschlag abzuhaken
                        // fuehrte in eine Sackgasse, aus der Foyer nicht mehr
                        // herausfand: der Eintrag galt weiter als fehlend, die
                        // naechste Suche holte dasselbe Release, NZBGet verwarf es
                        // wieder als Dublette — und die fertige Datei blieb liegen,
                        // wo sie niemand sucht.
                        $fields['status']         = 'completed';
                        $fields['status_message'] = 'Vom Download-Client verworfen, die Dateien liegen aber bereit';
                        $completed++;
                    } elseif ($item->status === 'deleted') {
                        // Vom Download-Client entfernt, nicht gescheitert: entweder
                        // hat jemand es dort von Hand geloescht oder es wurde als
                        // Dublette verworfen, ohne dass etwas liegen blieb. Das
                        // Release kommt deshalb NICHT auf die Sperrliste — es war
                        // nichts an ihm falsch, und beim naechsten Lauf darf es
                        // wieder in Frage kommen.
                        $this->abschluss()->gescheitert(
                            $entry,
                            $item->message ?? 'Im Download-Client entfernt',
                            sperren: false,
                            austragen: false
                        );
                        $entfernt++;
                        continue;
                    } elseif ($item->status === 'completed') {
                        $completed++;
                    }

                    $this->database->update('queue_item', $fields, 'id = ?', [$entry['id']]);
                    $updated++;
                } catch (\Throwable $fehler) {
                    $this->abgleichGestoert($entry, $fehler);
                }
            }
        }

        $summary = sprintf(
            '%d Aufträge abgeglichen, %d fertig, %d fehlgeschlagen, %d entfernt, %d verschwunden%s',
            $updated, $completed, $failed, $entfernt, $vanished,
            $vorgelegt > 0 ? sprintf(', %d nach einem Hindernis wieder zum Import', $vorgelegt) : ''
        );

        $progress->report(100, $summary);

        if ($completed > 0 || $vorgelegt > 0) {
            // Import gleich anstossen statt bis zum naechsten Zeitfenster zu
            // warten; wer gerade zusieht, soll die Datei zeitnah sehen.
            (new CommandQueue($this->database))->push('ProcessImports', [], 2, 'system');
        }

        if ($this->zustandPruefen) {
            (new CommandQueue($this->database))->push('CheckHealth', [], 3, 'system');
        }

        $this->logger->info("Downloadabgleich beendet: $summary");
    }

    /**
     * Uebersetzt den Status des Download-Clients in den der Spalte.
     *
     * Es sind zwei verschiedene Woerterbuecher. `DownloadItem::$status` fuehrt
     * das, was NZBGet und SABnzbd melden — darunter «deleted», das die Spalte
     * `queue_item.status` gar nicht kennt. Bisher ging der Wert unuebersetzt
     * hinein und wurde nur deshalb nie zum Problem, weil jeder Zweig weiter
     * unten ihn vorher ueberschrieb.
     *
     * Das ist eine Abhaengigkeit zwischen zwei Stellen, die nichts
     * voneinander wissen. Kommt ein neuer Clientstatus dazu, schreibt MariaDB
     * ohne strenge Betriebsart stillschweigend einen leeren String in die
     * Spalte: der Auftrag hat dann gar keinen Zustand mehr, faellt aus jeder
     * Liste und ist nirgends mehr zu sehen.
     *
     * Deshalb hier ausdruecklich und vollstaendig. Was nicht zugeordnet
     * werden kann, gilt als «warning»: sichtbar, aber ohne Behauptung.
     */
    private static function spaltenstatus(string $clientstatus): string
    {
        return match ($clientstatus) {
            'queued'      => 'queued',
            'paused'      => 'paused',
            'downloading' => 'downloading',
            'completed'   => 'completed',
            'failed'      => 'failed',
            // Wird weiter unten ohnehin entschieden — je nachdem, ob im
            // Ablageordner etwas liegt. Hier steht nur, was gilt, falls kein
            // Zweig greift.
            'deleted'     => 'failed',
            // Wartet auf Platz zum Entpacken (siehe entpackplatz()).
            'platzmangel' => 'warning',
            default       => 'warning',
        };
    }

    /**
     * Legt Auftraege wieder vor, deren Hindernis behoben ist.
     *
     * Bis 0.8.12 lag zwischen zwei Importversuchen stets eine halbe Stunde,
     * gleich woran es hing. Jetzt wird jede Minute nachgesehen, und zwar
     * gezielt: liegt es am Zielordner, ob er da und beschreibbar ist; am
     * Platz, ob genug frei ist; an der Ablage, ob sie wieder erreichbar ist.
     * Das kostet einen Blick ins Dateisystem, keinen Importversuch. Ist es
     * behoben, wird der Auftrag sofort importiert.
     *
     * Dazu der Mindestabstand aus Wiedervorlage: meldet die Pruefung «behoben»
     * und der Import scheitert trotzdem, dreht sich nichts im Minutentakt.
     *
     * @return int wie viele Auftraege wieder zum Import gehen
     */
    private function hindernisseWiedervorlegen(): int
    {
        $faellig = $this->database->all(
            "SELECT *, (import_versuch_am IS NOT NULL AND import_versuch_am < NOW() - INTERVAL 30 MINUTE) AS lange
               FROM queue_item
              WHERE status = 'warning' AND hindernis IS NOT NULL AND hindernis <> ?
                AND (wieder_ab IS NULL OR wieder_ab <= NOW())",
            [Importhindernis::ENTPACKPLATZ]
        );

        $vorgelegt = 0;

        // Je Ursache und Ort einmal fragen. Ist eine Netzfreigabe weg, kostet
        // jeder Blick darauf unter Windows die Wartezeit des SMB-Clients, und
        // zehn Auftraege auf derselben Freigabe hielten den Worker sonst jede
        // Minute zehnmal so lange auf.
        $befunde = [];

        foreach ($faellig as $auftrag) {
            $schluessel = $auftrag['hindernis'] . '|' . $auftrag['hindernis_pfad'] . '|' . $auftrag['hindernis_bedarf'];
            $befunde[$schluessel] ??= Wiedervorlage::behoben($auftrag, $this->database, $this->config);

            if (!$befunde[$schluessel]) {
                // Haengt es schon eine halbe Stunde, genuegt ein Blick alle fuenf
                // Minuten: der Import laeuft dann hoechstens so viel spaeter an.
                if ((int) $auftrag['lange'] === 1) {
                    $this->database->execute(
                        'UPDATE queue_item SET wieder_ab = NOW() + INTERVAL 5 MINUTE WHERE id = ?',
                        [(int) $auftrag['id']]
                    );
                }

                continue;
            }

            $this->database->execute(
                "UPDATE queue_item SET status = 'completed' WHERE id = ? AND status = 'warning'",
                [(int) $auftrag['id']]
            );

            $this->logger->debug(sprintf(
                '«%s» kommt wieder zum Import (zuletzt: %s, %d. Versuch).',
                $auftrag['title'],
                $auftrag['hindernis'],
                (int) $auftrag['versuche'] + 1
            ));

            $vorgelegt++;
        }

        return $vorgelegt;
    }

    /**
     * Der Client konnte nicht entpacken, weil die Platte voll war.
     *
     * Das Release ist in Ordnung, nur der Platz fehlte. NZBGet meldet das als
     * «WARNING/SPACE», SABnzbd als gescheiterten Auftrag mit «disk is full».
     * Bis 0.8.12 galt das bei NZBGet als fertig: der Import fand dann nur
     * Archive, und es hing.
     *
     * Jetzt wird es vermerkt, sofort im Zustand gemeldet, und sobald auf dem
     * Laufwerk genug frei ist, stoesst Foyer das Entpacken beim Client neu an.
     * Gemessen wird am Laufwerk der Ablage, ersatzweise mit der Angabe des
     * Clients. Scheitert es erneut, waechst der Abstand bis zum naechsten
     * Anstoss.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $entry
     */
    private function entpackplatz(array $row, DownloadClientInterface $client, array $entry, DownloadItem $item): void
    {
        $bedarf = Wiedervorlage::mitPolster(max($item->size, (int) $entry['size']));
        $pfad   = $item->outputPath !== null && $item->outputPath !== ''
            ? dirname($item->outputPath)
            : (string) ($entry['hindernis_pfad'] ?? '');
        $frei   = $pfad === '' ? null : Wiedervorlage::frei($pfad);

        if ($frei === null) {
            try {
                $platz = $client->zustand()['platz_mb'] ?? null;
                $frei  = $platz === null ? null : (int) $platz * 1048576;
            } catch (\Throwable) {
                // Ohne Auskunft entscheidet der Abstand allein.
            }
        }

        $neu     = ($entry['hindernis'] ?? null) !== Importhindernis::ENTPACKPLATZ;
        $wartet  = (string) $entry['status'] === 'warning';
        $faellig = !$neu && $wartet && (int) ($entry['wieder_faellig'] ?? 0) === 1;

        if ($faellig && ($frei === null || $frei >= $bedarf)) {
            // Nicht endlos. Scheitert das Entpacken immer wieder, obwohl hier
            // genug frei ist, misst Foyer am falschen Laufwerk (bei NZBGet
            // entpackt «InterDir» womoeglich anderswo), oder der Client nimmt
            // den Auftrag nicht mehr an. Dann wird aufgegeben, ohne Sperre und
            // ohne sofortige Ersatzsuche: ein Ersatz liefe in dasselbe
            // Hindernis. Die Daten bleiben beim Client; wer dort von Hand neu
            // entpackt, bekommt den Auftrag ueber «doch noch brauchbar» zurueck.
            if ((int) $entry['versuche'] >= self::ENTPACKEN_HOECHSTENS) {
                $this->logger->error(sprintf(
                    '«%s»: %s konnte nach %d Anläufen nicht entpacken, obwohl auf %s genug frei ist. '
                    . 'Entpackt der Client auf einem anderen Laufwerk (bei NZBGet «InterDir»)? '
                    . 'Der Auftrag wird aufgegeben, die Daten bleiben beim Client.',
                    $entry['title'],
                    $row['name'],
                    (int) $entry['versuche'],
                    $pfad !== '' ? $pfad : 'dem Laufwerk'
                ));
                $this->abschluss()->gescheitert(
                    $entry,
                    'Das Entpacken scheiterte wiederholt am Platz',
                    sperren: false,
                    austragen: false,
                    ersatz: false
                );
                $this->zustandPruefen = true;

                return;
            }

            $versuche = (int) $entry['versuche'] + 1;

            try {
                $neueKennung = $client->nachbearbeiten($item->downloadId);
            } catch (\Throwable $fehler) {
                $this->logger->warn(sprintf(
                    '«%s»: %s nimmt das Entpacken nicht wieder auf: %s',
                    $entry['title'],
                    $row['name'],
                    $fehler->getMessage()
                ));
                $this->database->execute(
                    'UPDATE queue_item SET versuche = ?, wieder_ab = NOW() + INTERVAL ? MINUTE WHERE id = ?',
                    [$versuche, Wiedervorlage::abstand($versuche), (int) $entry['id']]
                );

                return;
            }

            // Die Stillstandsuhr beginnt neu: nach Tagen des Wartens auf Platz
            // galt das Entpacken sonst sofort als «kein Fortschritt».
            $this->database->execute(
                "UPDATE queue_item SET status = 'downloading', status_message = ?, versuche = ?, fortschritt_am = NOW()
                  WHERE id = ?",
                ['Jetzt ist genug Platz frei; das Entpacken wurde neu angestoßen.', $versuche, (int) $entry['id']]
            );

            if ($neueKennung !== null && $neueKennung !== $item->downloadId) {
                $this->kennungUebernehmen($row, $entry, $neueKennung);
            }

            $this->logger->info(sprintf(
                '«%s»: Auf %s ist wieder genug Platz; %s entpackt erneut.',
                $entry['title'],
                $pfad !== '' ? $pfad : 'dem Laufwerk',
                $row['name']
            ));
            $this->zustandPruefen = true;

            return;
        }

        // Wartet schon und es ist noch nicht so weit: nichts Neues.
        if ($wartet && !$neu) {
            return;
        }

        $meldung = sprintf(
            '%s konnte nicht entpacken: zu wenig Platz%s%s. Foyer stößt das Entpacken neu an, sobald genug frei ist.',
            $row['name'],
            $pfad !== '' ? ' auf ' . $pfad : '',
            $frei === null ? '' : sprintf(
                ' (frei %s, nötig %s)',
                Importhindernis::groesse($frei),
                Importhindernis::groesse($bedarf)
            )
        );

        // Neu: sofort pruefbar. Erneut gescheitert: erst nach dem Abstand.
        $this->database->execute(
            "UPDATE queue_item
                SET status = 'warning', status_message = ?, hindernis = ?, hindernis_pfad = ?,
                    hindernis_bedarf = ?, versuche = ?, output_path = COALESCE(?, output_path),
                    wieder_ab = NOW() + INTERVAL ? MINUTE
              WHERE id = ?",
            [
                mb_substr($meldung, 0, 500),
                Importhindernis::ENTPACKPLATZ,
                $pfad === '' ? null : mb_substr($pfad, 0, 1024),
                $bedarf,
                $neu ? 0 : (int) $entry['versuche'],
                $item->outputPath,
                $neu ? 0 : Wiedervorlage::abstand((int) $entry['versuche']),
                (int) $entry['id'],
            ]
        );

        $neu
            ? $this->logger->warn(sprintf('«%s»: %s', $entry['title'], $meldung))
            : $this->logger->info(sprintf('«%s»: Das Entpacken scheiterte erneut am Platz.', $entry['title']));

        $this->zustandPruefen = true;
    }

    /**
     * Ist der fertige Zwilling selbst ein Auftrag in Foyer?
     *
     * Dann wird er dort uebernommen, und dieser verworfene ist erledigt: seine
     * Folgen gehen an den Zwilling, er selbst gilt als abgeschlossen. Bis
     * 0.8.12 bekam er die Kennung des Zwillings — die aber schon vergeben war,
     * und das UPDATE scheiterte am eindeutigen Schluessel.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $entry
     */
    private function zwillingVerfolgt(array $row, array $entry, DownloadItem $zwilling): bool
    {
        $andere = $this->database->one(
            'SELECT id, status FROM queue_item WHERE download_client_id = ? AND download_id = ? AND id <> ?',
            [(int) $row['id'], $zwilling->downloadId, (int) $entry['id']]
        );

        if ($andere === null) {
            return false;
        }

        // Eine erledigte Zeile mit dieser Kennung ist ein alter Auftrag: NZBGet
        // vergibt Nummern neu, wenn sein Verlauf geleert wurde. Sie gibt die
        // Kennung frei, und dieser Auftrag uebernimmt den Zwilling selbst.
        if (in_array((string) $andere['status'], ['imported', 'failed'], true)) {
            $this->kennungFreigeben((int) $andere['id']);

            return false;
        }

        $verfolgt = (int) $andere['id'];

        $this->database->transaction(function ($db) use ($entry, $verfolgt, $zwilling): void {
            $db->execute(
                'INSERT IGNORE INTO queue_unit (queue_id, unit_id)
                 SELECT ?, unit_id FROM queue_unit WHERE queue_id = ?',
                [(int) $verfolgt, (int) $entry['id']]
            );
            $db->update('queue_item', [
                'status'         => 'imported',
                'status_message' => sprintf('Dublette: übernommen wird über Auftrag %s', $zwilling->downloadId),
                'size_left'      => 0,
            ], 'id = ?', [(int) $entry['id']]);
        });

        $this->logger->info(sprintf(
            'Auftrag %s wurde als Dublette verworfen; sein Zwilling %s läuft schon als eigener Auftrag und übernimmt seine Folgen.',
            $entry['download_id'],
            $zwilling->downloadId
        ));

        return true;
    }

    /**
     * Uebernimmt eine neue Kennung, die der Client vergeben hat — sofern sie
     * nicht schon einem anderen Auftrag gehoert.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $entry
     */
    private function kennungUebernehmen(array $row, array $entry, string $neu): void
    {
        $vergeben = $this->database->one(
            'SELECT id, status FROM queue_item WHERE download_client_id = ? AND download_id = ? AND id <> ?',
            [(int) $row['id'], $neu, (int) $entry['id']]
        );

        if ($vergeben !== null && in_array((string) $vergeben['status'], ['imported', 'failed'], true)) {
            $this->kennungFreigeben((int) $vergeben['id']);
            $vergeben = null;
        }

        if ($vergeben !== null) {
            $this->logger->warn(sprintf(
                '«%s»: %s meldet die Kennung %s, die schon zu einem anderen Auftrag gehört.',
                $entry['title'],
                $row['name'],
                $neu
            ));

            return;
        }

        $this->database->update('queue_item', ['download_id' => $neu], 'id = ?', [(int) $entry['id']]);
    }

    /** Wie beim Holen (GrabService::kennungPruefen): die erledigte Zeile bleibt, ihre Kennung wird frei. */
    private function kennungFreigeben(int $queueId): void
    {
        $this->database->update('queue_item', ['download_id' => 'erledigt-' . $queueId], 'id = ?', [$queueId]);
    }

    /**
     * Ein einzelner Auftrag liess sich nicht abgleichen.
     *
     * Gemeldet wird einmal je Auftrag und Ursache, danach nur noch als
     * Einzelheit; der Abgleich der uebrigen geht weiter.
     *
     * @param array<string, mixed> $entry
     */
    private function abgleichGestoert(array $entry, \Throwable $fehler): void
    {
        $schluessel = (int) $entry['id'] . ':' . md5($fehler->getMessage());
        $satz       = sprintf('Abgleich von «%s» gestört: %s', $entry['title'], $fehler->getMessage());

        if (isset(self::$gestoert[$schluessel])) {
            $this->logger->debug($satz);

            return;
        }

        self::$gestoert[$schluessel] = true;
        $this->logger->error($satz . ' Die übrigen Aufträge werden weiter abgeglichen.');
    }

    private ?\App\Download\Abschluss $abschluss = null;

    /** Wie ein Auftrag endet, steht an einer Stelle: src/Download/Abschluss.php */
    private function abschluss(): \App\Download\Abschluss
    {
        return $this->abschluss ??= new \App\Download\Abschluss(
            $this->database,
            $this->config,
            $this->logger,
            $this->httpClient()
        );
    }

    protected function httpClient(): HttpClientInterface
    {
        return new HttpClient();
    }
    /**
     * Der fertige Auftrag, dessentwegen dieser hier verworfen wurde.
     *
     * Ein Client verwirft eine Dublette, weil er denselben Inhalt schon hat.
     * Die Daten des Verworfenen raeumt er weg — sein Ablageordner ist also
     * leer, und wer nur ihn ansieht, kommt zu dem Schluss, es sei nichts da.
     * Da liegt aber etwas: beim Zwilling, der durchgelaufen ist.
     *
     * Gesucht wird ueber den Namen des Releases, denn genau derselbe Griff ein
     * zweites Mal fuehrt zu genau demselben Namen. Der Client haengt an den
     * Ordner der Dublette ein «.#2» — deshalb wird der Name verglichen und
     * nicht der Pfad.
     *
     * @param array<string, DownloadItem> $items
     */
    private function zwilling(DownloadItem $verworfen, array $items): ?DownloadItem
    {
        if ($verworfen->status !== 'deleted' || $this->dateienLiegenDa($verworfen->outputPath)) {
            return null;
        }

        foreach ($items as $anderer) {
            if ($anderer->downloadId === $verworfen->downloadId
                || $anderer->status !== 'completed'
                || mb_strtolower($anderer->title) !== mb_strtolower($verworfen->title)
                || !$this->dateienLiegenDa($anderer->outputPath)
            ) {
                continue;
            }

            return $anderer;
        }

        return null;
    }

    /**
     * Ob der Client pausiert ist und warum, fuer die Warteschlange.
     *
     * Die Seite fragte bis 0.8.29 bei jedem Aufruf selbst beim Client nach und
     * wartete bis zu fuenf Sekunden auf die Antwort. Jetzt liest sie, was
     * dieser Abgleich zuletzt gesehen hat. Geschrieben wird nur ein Wechsel.
     *
     * @param array<string, mixed>                          $row
     * @param array{pausiert: bool, grund: string|null, ...} $zustand
     */
    public function zustandMerken(array $row, array $zustand): void
    {
        self::zustandSpeichern($this->config, (int) $row['id'], (bool) $zustand['pausiert'], $zustand['grund'] ?? null);
    }

    /** Auch fuer «Fortsetzen» in der Warteschlange: das soll nicht auf den naechsten Lauf warten. */
    public static function zustandSpeichern(\App\Core\Config $config, int $clientId, bool $pausiert, ?string $grund): void
    {
        $wert = (string) json_encode(['pausiert' => $pausiert, 'grund' => $pausiert ? (string) $grund : '']);

        if ($config->setting('client_zustand_' . $clientId) !== $wert) {
            $config->saveSetting('client_zustand_' . $clientId, $wert);
        }
    }

    /**
     * Steht die Warteschlange still, obwohl etwas darin liegt?
     *
     * Ein pausierter Client sieht von aussen aus wie ein langsamer. Der
     * Unterschied ist aber wesentlich: Warten hilft im einen Fall und im
     * anderen nie. Besonders tueckisch ist NZBGets «ParPauseQueue» — waehrend
     * einer Reparatur haelt es die ganze Warteschlange an, und haengt die
     * Reparatur, warten alle anderen Downloads mit, ohne dass irgendwo ein
     * Fehler steht.
     *
     * Gemeldet wird auch hier nur der WECHSEL, nicht jede Minute derselbe Satz.
     *
     * @param array<string, mixed> $row
     */
    private function stillstandPruefen(array $row, DownloadClientInterface $client, ?array $zustand = null): void
    {
        try {
            $zustand ??= $client->zustand();
        } catch (\Throwable) {
            // Der Abgleich selbst hat funktioniert; scheitert nur die
            // Zustandsfrage, ist das keine Meldung wert.
            return;
        }

        $this->zustandMerken($row, $zustand);

        $schluessel = 'client_pause_' . (int) $row['id'];
        $vermerkt   = $this->config->setting($schluessel) !== null;

        if (!$zustand['pausiert']) {
            if ($vermerkt) {
                $this->config->loeschen($schluessel);
                $this->logger->info(sprintf('%s lädt wieder.', $row['name']));
            }

            return;
        }

        // Pausiert und nichts zu tun: dann ist es niemandes Problem.
        $offen = (int) $this->database->scalar(
            "SELECT COUNT(*) FROM queue_item
              WHERE download_client_id = ? AND status NOT IN ('imported', 'failed')",
            [(int) $row['id']]
        );

        if ($offen === 0 || $vermerkt) {
            return;
        }

        $this->config->saveSetting($schluessel, date('Y-m-d H:i:s'));

        // Selbsttaetig wieder anwerfen, wenn es eingestellt ist.
        //
        // NZBGet merkt sich den Pausenzustand ueber einen Neustart hinweg: wer
        // es einmal angehalten hat, findet es beim naechsten Start angehalten
        // wieder — und jeder neue Auftrag legt sich stumm dazu. Von aussen
        // sieht das aus, als taete Foyer nichts.
        if ((string) $this->config->setting('auto_resume_client', '1') === '1') {
            try {
                $client->fortsetzen();
                $this->logger->info(sprintf(
                    '%s stand (%s) und wurde fortgesetzt; %d %s.',
                    $row['name'],
                    $zustand['grund'],
                    $offen,
                    $offen === 1 ? 'Auftrag wartete' : 'Aufträge warteten'
                ));

                // Der Vermerk kann weg: beim naechsten Lauf laeuft er wieder,
                // und dann soll die Entwarnung nicht ausbleiben.
                $this->config->loeschen($schluessel);

                return;
            } catch (\Throwable $fehler) {
                $this->logger->warn(sprintf(
                    '%s liess sich nicht fortsetzen: %s',
                    $row['name'],
                    $fehler->getMessage()
                ));
            }
        }

        $this->logger->warn(sprintf(
            '%s steht: %s, dabei warten %d %s. Bei NZBGet hält auch eine laufende '
            . 'Reparatur die ganze Warteschlange an.',
            $row['name'],
            $zustand['grund'],
            $offen,
            $offen === 1 ? 'Auftrag' : 'Aufträge'
        ));
    }

    /**
     * Ein unerreichbarer Client wird EINMAL gemeldet, nicht jede Minute.
     *
     * Der Abgleich laeuft im Minutentakt. Faellt der Client aus — ein Neustart
     * des Rechners genuegt —, schrieb er dieselbe Zeile sechzig Mal in der
     * Stunde und drueckte damit alles andere aus dem Protokoll. Nach einem
     * halben Tag Ausfall stand dort nichts mehr ausser dieser einen Meldung,
     * und genau die Zeilen, die man dann sucht, waren weg.
     *
     * Gemerkt wird der Zustand in den Einstellungen, nicht im Arbeitsspeicher:
     * jeder Lauf ist ein eigener Vorgang.
     *
     * @param array<string, mixed> $row
     */
    private function stoerungMelden(array $row, string $meldung): void
    {
        $schluessel = 'client_stoerung_' . (int) $row['id'];

        if ($this->config->setting($schluessel) !== null) {
            // Schon gemeldet. Der Zustand hat sich nicht geaendert, also gibt
            // es auch nichts Neues zu sagen.
            $this->logger->debug(sprintf('%s weiterhin nicht erreichbar: %s', $row['name'], $meldung));

            return;
        }

        $this->config->saveSetting($schluessel, date('Y-m-d H:i:s'));
        $this->logger->warn(sprintf('%s nicht erreichbar: %s', $row['name'], $meldung));
    }

    /**
     * Und die Entwarnung, wenn er wieder da ist.
     *
     * Ohne sie bliebe die erste Meldung fuer immer stehen und die naechste
     * Stoerung waere still.
     *
     * @param array<string, mixed> $row
     */
    private function stoerungBeendet(array $row): void
    {
        $schluessel = 'client_stoerung_' . (int) $row['id'];
        $seit       = $this->config->setting($schluessel);

        if ($seit === null) {
            return;
        }

        $this->config->loeschen($schluessel);
        $this->logger->info(sprintf(
            '%s ist wieder erreichbar (Ausfall seit %s).',
            $row['name'],
            $seit
        ));
    }

    /**
     * Liegt im angegebenen Ordner wirklich eine Videodatei?
     *
     * Die Frage entscheidet, ob ein verworfener Auftrag doch noch etwas wert
     * ist. Sie wird bewusst am Dateisystem gestellt und nicht am Status: NZBGet
     * loescht die Dateien einer Dublette meistens, manchmal aber eben nicht —
     * und dann ist der Inhalt vollstaendig da.
     */
    private function dateienLiegenDa(?string $pfad): bool
    {
        if ($pfad === null || $pfad === '' || !is_dir($pfad)) {
            return false;
        }

        return (new \App\Library\FileScanner())->videoFiles($pfad) !== [];
    }

}
