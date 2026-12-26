<?php

declare(strict_types=1);

namespace App\Download;

use App\Core\Database;
use App\Core\HttpClient;
use App\Core\Logger;
use App\Decision\ReleaseCandidate;
use App\Domain\MediaType;

/**
 * Uebergibt ein angenommenes Release an den Download-Client und schreibt fest,
 * dass es unterwegs ist.
 *
 * Reihenfolge und Fehlerbehandlung sind hier wichtiger als anderswo: wenn der
 * Client das Release annimmt, die Datenbank aber nicht mitbekommt, laedt das
 * System dieselbe Folge beim naechsten Durchlauf noch einmal.
 */
final class GrabService
{
    public function __construct(
        private readonly Database $database,
        private readonly Logger $logger,
        private readonly ?DownloadClientFactory $factory = null,
    ) {
    }

    /**
     * Warum der letzte Zugriff nicht zustande kam.
     *
     * Das Protokoll wusste es immer, die Liste «In Bearbeitung» nicht: dort
     * stand «204 Treffer» und sonst nichts. Wer einen Treffer findet und ihn
     * nicht holen kann, will genau das lesen.
     */
    private ?string $letzterGrund = null;

    public function letzterGrund(): ?string
    {
        return $this->letzterGrund;
    }

    /**
     * Ab wann der letzte gescheiterte Zugriff wieder Aussicht hat.
     *
     * Nur gesetzt, wenn das Scheitern vorübergehend war und sein Ende
     * feststeht: die eigene Zugriffsgrenze wird zu einer bekannten Stunde
     * wieder frei, ein abwinkender Indexer ist bis zu einem bekannten
     * Zeitpunkt ausgesetzt. Damit kann die Suche den Zugriff gezielt
     * nachholen, statt bis zum naechsten planmaessigen Lauf zu warten.
     */
    private ?string $wiederAb = null;

    public function wiederMoeglichAb(): ?string
    {
        return $this->wiederAb;
    }

    /**
     * Lag es beim letzten Fehlschlag am Indexer (Zugriffsgrenze, Absage beim
     * Abholen der NZB) und nicht am Download-Client? Dann kann ein Release
     * eines anderen Indexers noch klappen.
     */
    private bool $amIndexer = false;

    public function lagAmIndexer(): bool
    {
        return $this->amIndexer;
    }

    /** @return null Immer null — zum Zurueckgeben an der Abbruchstelle. */
    private function scheitert(string $grund): mixed
    {
        $this->letzterGrund = $grund;

        return null;
    }

    /**
     * @return int|null ID des Warteschlangeneintrags, null bei Fehlschlag
     */
    public function grab(ReleaseCandidate $candidate): ?int
    {
        $this->wiederAb  = null;
        $this->amIndexer = false;
        $clientRow      = $this->pickClient();

        if ($clientRow === null) {
            $this->logger->warn('Kein aktiver Download-Client eingerichtet, Release wird nicht geholt.');

            return $this->scheitert('kein Download-Client eingerichtet');
        }

        $factory  = $this->factory ?? new DownloadClientFactory(new HttpClient());
        $client   = $factory->create($clientRow);
        $category = $this->category($clientRow, $candidate->mediaType());

        // Der Download-Client holt das NZB beim Indexer ab. Das zaehlt dort
        // getrennt von den Abfragen — bei manchen fuenf in 24 Stunden
        // gegenueber hundert Abfragen. Ohne diese Zeile waere die knappere der
        // beiden Grenzen die unsichtbare.
        $zaehler = new \App\Indexer\Anfragezaehler($this->database);
        $indexer = $this->database->one(
            'SELECT * FROM indexer WHERE id = ?',
            [(int) $candidate->release->indexerId]
        );

        // Erst nachsehen, dann greifen: ein abgelehnter Zugriff zaehlt beim
        // Anbieter genauso mit wie ein gelungener. Wer seine Grenze kennt,
        // hoert lieber selbst auf.
        if ($indexer !== null && $zaehler->erschoepft($indexer, \App\Indexer\Anfragezaehler::ZUGRIFF)) {
            $this->logger->warn(sprintf(
                '%s: Zugriffsgrenze erreicht (%d in 24 Stunden)%s. «%s» bleibt vorgemerkt.',
                $indexer['name'],
                $zaehler->stand((int) $indexer['id'], \App\Indexer\Anfragezaehler::ZUGRIFF),
                ($frei = $zaehler->naechsteFreigabe(
                    (int) $indexer['id'],
                    \App\Indexer\Anfragezaehler::ZUGRIFF
                )) === null ? '' : ', wieder ab ' . $frei,
                $candidate->release->title
            ));

            $this->wiederAb = $zaehler->freiAb(
                (int) $indexer['id'],
                \App\Indexer\Anfragezaehler::ZUGRIFF
            );
            $this->amIndexer = true;

            return $this->scheitert(sprintf(
                'Zugriffsgrenze von %s erreicht%s',
                $indexer['name'],
                $frei === null ? '' : ', wieder ab ' . $frei
            ));
        }

        $this->letzterGrund = null;

        // Kein Kennwort in der NZB und keins im Namen? Dann das naechste aus
        // der hinterlegten Liste — und merken, dass es dran war.
        //
        // Foyer kann die Liste nicht beim Entpacken durchprobieren, das macht
        // der Client. Es gibt deshalb je Versuch eines mit; beim naechsten Lauf
        // ist das folgende an der Reihe.
        $liste     = \App\Download\Kennwort::liste((string) $this->database->scalar(
            'SELECT value FROM config WHERE name = ?',
            ['unpack_passwords']
        ));
        $versucht  = $this->versuchteKennwoerter($candidate);
        $ausListe  = \App\Download\Kennwort::naechstes($liste, $versucht);

        if ($ausListe !== null) {
            $client = $client->mitKennwort($ausListe);
        }

        try {
            $downloadId = $client->add(
                $candidate->release,
                $category,
                0,
                $this->dublettenschluessel($candidate),
                $candidate->qualityId() * 10 + $candidate->revision(),
            );
        } catch (\App\Indexer\IndexerUeberlastet|\App\Indexer\IndexerAbgelehnt $absage) {
            // Der Indexer hat den Zugriff abgelehnt, nicht der Download-Client.
            //
            // Zugriffe zaehlen dort getrennt von Abfragen und sind knapper:
            // bei manchen fuenf in 24 Stunden gegenueber hundert
            // Abfragen. Wer das nicht auseinanderhaelt, sieht «Übergabe
            // fehlgeschlagen» und sucht den Fehler bei NZBGet — dabei liegt er
            // beim Indexer, und jeder weitere Versuch macht es schlimmer, weil
            // auch der abgelehnte Versuch dort mitzaehlt.
            //
            // Deshalb: aussetzen wie bei einer abgelehnten Suche, einmal
            // melden, und den Titel unangetastet lassen. Er wird beim naechsten
            // Lauf wieder aufgegriffen, wenn das Fenster sich geleert hat.
            $indexerListe = new \App\Indexer\IndexerFactory($this->database);
            $indexerListe->markFailure(
                (int) $candidate->release->indexerId,
                $absage instanceof \App\Indexer\IndexerAbgelehnt ? \App\Indexer\IndexerAbgelehnt::STUFE : 1
            );

            // Nur das kurze Aussetzen nach «zu viele» ist eine Frage von
            // Minuten. Eine Absage zum Zugang (falscher Schluessel, Sperre)
            // vergeht nicht von selbst; sie nachzuholen hiesse nur, sie zu
            // wiederholen.
            $this->wiederAb = $absage instanceof \App\Indexer\IndexerUeberlastet
                ? $indexerListe->ausgesetztBis((int) $candidate->release->indexerId)
                : null;

            $this->logger->warn(sprintf(
                '%s: %s Foyer fragt ihn eine Weile nicht mehr nach Downloads.',
                $candidate->release->indexerName,
                $absage->getMessage()
            ));

            $this->recordHistory($candidate, null, 'download_failed', $absage->getMessage());
            $this->amIndexer = true;

            return $this->scheitert($absage->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error(sprintf(
                'Übergabe an %s fehlgeschlagen: %s',
                $clientRow['name'],
                $error->getMessage()
            ));

            $this->recordHistory($candidate, null, 'download_failed', $error->getMessage());

            return $this->scheitert('Übergabe an den Client gescheitert: ' . $error->getMessage());
        }

        // Steht der Client, hilft der schoenste Auftrag nichts.
        //
        // NZBGet merkt sich den Pausenzustand ueber Neustarts hinweg. Ein neu
        // uebergebener Download legt sich dann stumm in die Warteschlange, und
        // von aussen sieht es aus, als taete Foyer nichts. Der Abgleich wuerde
        // es binnen einer Minute bemerken — aber eine Minute ist eine Minute
        // zu viel, wenn es beim Uebergeben schon feststand.
        try {
            $zustand = $client->zustand();

            if ($zustand['pausiert']) {
                $client->fortsetzen();
                $this->logger->info(sprintf(
                    '%s stand (%s) und wurde für die Übergabe fortgesetzt.',
                    $clientRow['name'],
                    $zustand['grund']
                ));
            }
        } catch (\Throwable) {
            // Kann der Client seinen Zustand nicht nennen, wird trotzdem
            // uebergeben: der Auftrag ist wichtiger als die Auskunft.
        }

        // Erst jetzt zaehlen, nicht vorher.
        //
        // Der Anbieter zaehlt eine ausgelieferte NZB-Datei. Ein Versuch, der
        // mit 429 abgewiesen wurde, hat nichts ausgeliefert — er steht dort
        // nicht in der Statistik. Foyer zaehlte ihn trotzdem und blockierte
        // sich damit selbst: das Konto sagte «0 von 5», Foyer sagte «8
        // erreicht». Ein Zaehler, der strenger ist als der, den er nachbildet,
        // ist schlimmer als keiner.
        $zaehler->zaehle(
            (int) $candidate->release->indexerId,
            \App\Indexer\Anfragezaehler::ZUGRIFF
        );

        // Ab hier laeuft der Download bereits.
        //
        // Kennt Foyer diesen Auftrag schon, ist das kein Fehler: der Client
        // gibt fuer dasselbe NZB dieselbe Kennung zurueck, und genau das
        // passiert, wenn zweimal nacheinander zugegriffen wird — von Hand
        // angestossen und gleich darauf von der selbsttaetigen Suche, oder
        // zweimal geklickt. Frueher lief das in einen doppelten Schluessel und
        // landete als Fehler im Protokoll, obwohl alles seinen Gang ging.
        $bekannt = $this->database->one(
            'SELECT id, item_id, status FROM queue_item
              WHERE download_client_id = ? AND download_id = ?',
            [(int) $clientRow['id'], $downloadId]
        );

        $bekannt = $this->kennungPruefen($bekannt, $clientRow, $downloadId);

        if ($bekannt !== null) {
            $this->recordHistory($candidate, $downloadId, 'grabbed');

            return $this->zusammenfuehren($candidate, $bekannt, $clientRow, $downloadId);
        }

        // Was wirklich mitging — und woher es kam. Landet im Ablageordner keine
        // Videodatei, ist genau das die Frage, die man sich stellt.
        $benutzt = $client->letztesKennwort();

        // Schlaegt das Schreiben aus einem anderen Grund fehl, muss das im
        // Protokoll stehen, sonst laedt der naechste Lauf erneut.
        try {
            return $this->database->transaction(
                function (Database $db) use ($candidate, $clientRow, $downloadId, $ausListe, $versucht, $benutzt): int {
                    $queueId = $db->insert('queue_item', [
                        'item_id'            => (int) $candidate->item['id'],
                        'download_client_id' => (int) $clientRow['id'],
                        'download_id'        => $downloadId,
                        'title'              => $candidate->release->title,
                        'quality_id'         => $candidate->qualityId(),
                        'quality_revision'   => $candidate->revision(),
                        'size'               => $candidate->release->size,
                        'size_left'          => $candidate->release->size,
                        'status'             => 'queued',
                        'indexer_id'         => $candidate->release->indexerId,
                        // Was an Kennwoertern schon dran war. Ohne dieses
                        // Gedaechtnis versuchte jeder Lauf wieder das erste.
                        'tried_passwords'    => $ausListe === null
                            ? null
                            : json_encode([...$versucht, $ausListe]),
                        // Und welches tatsaechlich mitging, samt Herkunft.
                        'unpack_password'    => $benutzt === null ? null : $benutzt['kennwort'],
                        // «keins» ist eine Aussage, leer ist keine: Auftraege
                        // von vor dieser Fassung haben nichts vermerkt, und sie
                        // als «kein Kennwort» auszugeben waere gelogen.
                        'password_source'    => $benutzt === null ? 'keins' : $benutzt['quelle'],
                    ]);

                    foreach ($candidate->unitIds() as $unitId) {
                        $db->execute(
                            'INSERT IGNORE INTO queue_unit (queue_id, unit_id) VALUES (?, ?)',
                            [$queueId, $unitId]
                        );
                    }

                    return $queueId;
                }
            );
        } catch (\Throwable $error) {
            // Zwei Laeufe gleichzeitig: der eine hat den Auftrag zwischen der
            // Abfrage oben und dem Schreiben hier angelegt. Dann gilt dasselbe
            // wie oben — nachsehen und anhaengen.
            $bekannt = $this->database->one(
                'SELECT id, item_id, status FROM queue_item
                  WHERE download_client_id = ? AND download_id = ?',
                [(int) $clientRow['id'], $downloadId]
            );

            $bekannt = $this->kennungPruefen($bekannt, $clientRow, $downloadId);

            if ($bekannt !== null) {
                return $this->zusammenfuehren($candidate, $bekannt, $clientRow, $downloadId);
            }

            $this->logger->error(sprintf(
                'Release %s läuft bereits bei %s (ID %s), konnte aber nicht vermerkt werden: %s',
                $candidate->release->title,
                $clientRow['name'],
                $downloadId,
                $error->getMessage()
            ));

            return $this->scheitert('Auftrag konnte nicht vermerkt werden: ' . $error->getMessage());
        } finally {
            $this->recordHistory($candidate, $downloadId, 'grabbed');
        }
    }

    /**
     * Welche Kennwoerter fuer dieses Release schon dran waren.
     *
     * Ohne dieses Gedaechtnis versuchte jeder Lauf wieder das erste — und die
     * Liste waere nutzlos, egal wie lang sie ist.
     *
     * @return list<string>
     */
    private function versuchteKennwoerter(ReleaseCandidate $candidate): array
    {
        $roh = $this->database->scalar(
            'SELECT tried_passwords FROM queue_item
              WHERE title = ? ORDER BY id DESC LIMIT 1',
            [$candidate->release->title]
        );

        $liste = json_decode((string) $roh, true);

        return is_array($liste) ? array_values(array_map('strval', $liste)) : [];
    }

    /**
     * Denselben Auftrag ein zweites Mal: anhaengen statt anlegen.
     *
     * Die Folgen kommen an den vorhandenen Eintrag, sofern er zum selben Titel
     * gehoert. Gehoert er zu einem anderen, wird nichts angehaengt — dann
     * traegt der Client zwei verschiedene Inhalte unter derselben Kennung, und
     * das aufzuloesen ist nicht Sache eines Zugriffs.
     *
     * @param array<string, mixed> $bekannt
     * @param array<string, mixed> $clientRow
     */
    private function zusammenfuehren(
        ReleaseCandidate $candidate,
        array $bekannt,
        array $clientRow,
        string $downloadId,
    ): ?int {
        $queueId = (int) $bekannt['id'];

        if ((int) $bekannt['item_id'] !== (int) $candidate->item['id']) {
            $this->logger->warn(sprintf(
                '%s führt %s bereits unter derselben Kennung für einen anderen Eintrag.',
                $clientRow['name'],
                $candidate->release->title
            ));

            // Kein Erfolg. Frueher gab diese Stelle die fremde Auftragsnummer
            // zurueck, und der Aufrufer hielt den Zugriff fuer gelungen —
            // obwohl weder ein Auftrag angelegt noch eine Folge angehaengt
            // wurde. In «In Bearbeitung» stand danach nichts, und niemand
            // erfuhr, warum.
            return $this->scheitert(sprintf(
                'Der Download-Client führt die Kennung %s bereits für einen anderen Eintrag.',
                $downloadId
            ));
        }

        foreach ($candidate->unitIds() as $unitId) {
            $this->database->execute(
                'INSERT IGNORE INTO queue_unit (queue_id, unit_id) VALUES (?, ?)',
                [$queueId, $unitId]
            );
        }

        $this->logger->info(sprintf(
            '%s läuft bereits bei %s (ID %s) — an den vorhandenen Auftrag angehängt.',
            $candidate->release->title,
            $clientRow['name'],
            $downloadId
        ));

        return $queueId;
    }

    /**
     * Gehoert die Kennung noch zu einem laufenden Auftrag?
     *
     * NZBGets NZBID ist keine Kennung fuer die Ewigkeit. Sie kommt aus einem
     * Zaehler, den NZBGet neben Warteschlange und Verlauf fuehrt — wird der
     * Verlauf geleert oder die Ablage neu aufgesetzt, faengt der Zaehler
     * wieder klein an und vergibt Nummern, die Foyer laengst kennt.
     *
     * Foyer hebt erledigte Auftraege vierzehn Tage auf, und der Schluessel
     * `uq_queue_download` gilt fuer alle Zeilen. Traf eine wiederverwendete
     * Nummer auf so eine alte Zeile, hielt Foyer den neuen Download fuer den
     * alten: es legte nichts an, haengte nichts an, meldete Erfolg — und
     * schrieb trotzdem «geholt» in den Verlauf. In der Oberflaeche stand
     * damit ein Zugriff, den es in der Warteschlange nicht gab, NZBGet lud
     * vor sich hin, und `ProcessImports` sah nie etwas davon, weil es ueber
     * `queue_item` laeuft. Die Datei blieb im Ablageordner liegen.
     *
     * Ein erledigter Auftrag kann den neuen also nicht meinen. Seine Kennung
     * wird deshalb umgeschrieben — die Zeile bleibt mitsamt ihren versuchten
     * Kennwoertern stehen, aber der Schluessel ist wieder frei. Gesucht wird
     * ueber `download_id` ohnehin nur bei Auftraegen, die noch laufen.
     *
     * @param array<string, mixed>|null $bekannt
     * @param array<string, mixed>      $clientRow
     * @return array<string, mixed>|null
     */
    private function kennungPruefen(?array $bekannt, array $clientRow, string $downloadId): ?array
    {
        if ($bekannt === null || !in_array((string) $bekannt['status'], self::ERLEDIGT, true)) {
            return $bekannt;
        }

        $this->database->update(
            'queue_item',
            ['download_id' => 'erledigt-' . (int) $bekannt['id']],
            'id = ?',
            [(int) $bekannt['id']]
        );

        $this->logger->info(sprintf(
            '%s vergibt die Kennung %s erneut; der erledigte Auftrag #%d gibt sie frei.',
            $clientRow['name'],
            $downloadId,
            (int) $bekannt['id']
        ));

        return null;
    }

    /**
     * Zustaende, in denen beim Client nichts mehr laeuft. Ein Auftrag in
     * einem dieser Zustaende belegt seine Kennung nur noch auf dem Papier.
     *
     * @var list<string>
     */
    private const ERLEDIGT = ['imported', 'failed'];

    /**
     * Was inhaltlich dasselbe meint.
     *
     * Der Download-Client erkennt daran Dubletten: laedt er dieselbe Folge
     * bereits, verwirft er den zweiten Auftrag — und kommt eine bessere
     * Fassung, ersetzt er die laufende schlechtere von selbst. Ohne diesen
     * Schluessel liefen beide nebeneinander, und am Ende gewaenne der Zufall.
     *
     * Bewusst aus Kennung und Folgennummern statt aus dem Titel: derselbe
     * Inhalt heisst bei zwei Indexern selten gleich.
     */
    private function dublettenschluessel(ReleaseCandidate $candidate): string
    {
        $teile = ['foyer', (string) $candidate->item['id']];

        foreach ($candidate->unitIds() as $unitId) {
            $teile[] = (string) $unitId;
        }

        return implode('-', $teile);
    }

    private function recordHistory(
        ReleaseCandidate $candidate,
        ?string $downloadId,
        string $event,
        ?string $message = null,
    ): void {
        foreach ($candidate->units as $unit) {
            $this->database->insert('history', [
                'item_id'          => (int) $candidate->item['id'],
                'unit_id'          => (int) $unit['id'],
                'event_type'       => $event,
                'source_title'     => $candidate->release->title,
                'quality_id'       => $candidate->qualityId(),
                'quality_revision' => $candidate->revision(),
                'download_id'      => $downloadId,
                'data'             => json_encode(array_filter([
                    'indexer' => $candidate->release->indexerName,
                    'size'    => $candidate->release->size,
                    'message' => $message,
                ]), JSON_UNESCAPED_UNICODE),
            ]);
        }
    }

    /**
     * Waehlt den Client: der erste eingeschaltete nach Rangfolge.
     *
     * Bis 0.8.12 fragte das zuerst den Indexer nach einem vorgeschriebenen
     * Client. Einstellen liess sich der nirgends, die Spalte blieb leer und
     * die Abfrage bei jedem Holen ohne Ergebnis.
     *
     * @return array<string, mixed>|null
     */
    private function pickClient(): ?array
    {
        return $this->database->one(
            'SELECT * FROM download_client WHERE enabled = 1 ORDER BY priority ASC, id ASC LIMIT 1'
        );
    }

    /** @param array<string, mixed> $clientRow */
    private function category(array $clientRow, MediaType $type): string
    {
        $settings = json_decode((string) $clientRow['settings'], true) ?: [];
        $key      = $type === MediaType::Movie ? 'movie_category' : 'series_category';

        return (string) ($settings[$key] ?? $settings['category'] ?? $type->value);
    }
}
