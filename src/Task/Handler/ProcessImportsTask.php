<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Core\HttpClient;
use App\Core\HttpClientInterface;
use App\Domain\MediaType;
use App\Domain\QualityProfile;
use App\Download\Wiedervorlage;
use App\Library\FileMover;
use App\Library\FileNamer;
use App\Library\FileScanner;
use App\Library\Importhindernis;
use App\Library\ScannedFile;
use App\Media\MediaInfo;
use App\Parser\ReleaseParser;
use App\Plex\PlexNotifier;
use App\Task\AbstractTask;
use App\Task\CommandQueue;
use App\Task\TaskProgress;

/**
 * Holt fertige Downloads in die Bibliothek.
 *
 * Hier schliesst sich der Kreis: was der Ordner-Scan eingelesen hat, legt diese
 * Aufgabe selbst dort ab, in derselben Struktur und mit denselben Namen. Ein
 * anschliessender Scan findet deshalb genau das wieder, was Foyer gerade
 * importiert hat, und legt nichts doppelt an.
 *
 * Ein Download kann mehrere Dateien enthalten, ein Staffelpaket sogar Folgen,
 * die gar nicht angefordert waren. Deshalb wird jede Datei einzeln zugeordnet
 * und einzeln beurteilt, statt den Auftrag als Ganzes zu uebernehmen.
 */
class ProcessImportsTask extends AbstractTask
{
    private FileScanner $scanner;
    private ReleaseParser $parser;
    private FileNamer $namer;
    private FileMover $mover;

    private ?\App\Media\MediaInfoReader $leser = null;

    /** Ausgelagert, damit Tests einen Ersatz einsetzen können. */
    protected function medienleser(): \App\Media\MediaInfoReader
    {
        return $this->leser ??= new \App\Media\MediaInfoReader(
            \App\Media\Ffprobe::nachEinstellung(dirname(__DIR__, 3), $this->config)
        );
    }

    /**
     * Nichts zu importieren, solange kein Auftrag fertig ist. Der Zeitplaner
     * spart sich dann den Lauf (siehe TaskInterface); fertige Downloads reiht
     * CheckDownloads ohnehin selbst ein.
     */
    public static function istLeerlauf(\App\Core\Database $db): bool
    {
        return $db->scalar("SELECT 1 FROM queue_item WHERE status = 'completed' LIMIT 1") === null;
    }

    /**
     * Was eine ersetzte Datei fuer die Dauer des Austauschs angehaengt bekommt.
     * Keine Videoendung: weder der Scan noch Plex halten sie dann fuer einen Film.
     */
    private const BEISEITE = '.foyer-ersetzt';

    /** @var array<string, ?MediaInfo> Was ffprobe in diesem Lauf schon gelesen hat, je Pfad. */
    private array $messungen = [];

    /** Soll der Zustand neu geprueft werden (ein Hindernis kam oder ging)? */
    private bool $zustandPruefen = false;

    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        $naming = $this->database->one('SELECT * FROM naming_config WHERE id = 1');

        if ($naming === null) {
            throw new \RuntimeException('Es gibt keine Benennungsvorlage. Ist das Schema vollständig?');
        }

        $this->scanner   = new FileScanner();
        $this->parser    = new ReleaseParser();
        $this->namer     = new FileNamer($naming);
        $this->mover     = new FileMover($this->config, $this->logger);
        $this->messungen = [];
        $this->zustandPruefen = false;

        // Von Hand angestossen heisst: jetzt, nicht erst nach Ablauf der
        // Wartezeit. Was an einem Hindernis haengt, kommt sofort wieder dran
        // (ausser dem Entpacken beim Client, das stoesst der Abgleich an).
        if (!empty($body['jetzt'])) {
            $this->database->execute(
                "UPDATE queue_item SET status = 'completed', wieder_ab = NULL
                  WHERE status = 'warning' AND hindernis IS NOT NULL AND hindernis <> ?",
                [Importhindernis::ENTPACKPLATZ]
            );
        }

        $pending = $this->database->all(
            "SELECT * FROM queue_item WHERE status = 'completed' ORDER BY added_at ASC"
        );

        if ($pending === []) {
            $progress->report(100, 'Nichts zu importieren.');

            return;
        }

        $imported = 0;
        $skipped  = 0;
        $failed   = 0;

        // Wie ein Auftrag endet, entscheidet der Abschluss: uebernommen,
        // ueberfluessig oder unbrauchbar, jeweils mit Aufraeumen.
        $abschluss = new \App\Download\Abschluss($this->database, $this->config, $this->logger, $this->httpClient());

        // Ordner, die Plex neu einlesen soll. Gesammelt statt sofort gemeldet,
        // damit ein Staffelpaket nicht zehn Anfragen auslöst.
        $angefasst = [];

        foreach ($pending as $index => $entry) {
            $progress->report(
                (int) round($index / count($pending) * 100),
                sprintf('%s (%d von %d)', $entry['title'], $index + 1, count($pending))
            );

            // Hing er an der Umgebung, steht das im Zustand, und wie immer
            // dieser Versuch ausgeht, gehoert der neu geprueft: sonst stuende
            // dort bis zur naechsten stuendlichen Pruefung ein Fehler, den es
            // nicht mehr gibt.
            if (in_array($entry['hindernis'] ?? null, Importhindernis::UMGEBUNG, true)) {
                $this->zustandPruefen = true;
            }

            // Den Eintrag gibt es nicht mehr: geloescht, waehrend der
            // Download lief. Dann gibt es auch nichts einzuraeumen, und
            // warten aendert daran nichts. Bisher wurde daraus ein Hinweis,
            // der alle halbe Stunde an derselben Stelle scheiterte.
            if ($entry['item_id'] === null
                || $this->database->scalar('SELECT 1 FROM media_item WHERE id = ?', [(int) $entry['item_id']]) === null
            ) {
                $skipped++;
                $abschluss->ohneEintrag($entry);
                continue;
            }

            try {
                $count = $this->importOne($entry);

                if ($count > 0) {
                    $imported += $count;

                    $pfad = (string) $this->database->scalar(
                        'SELECT path FROM media_item WHERE id = ?',
                        [$entry['item_id']]
                    );

                    if ($pfad !== '') {
                        $angefasst[] = $pfad;
                    }

                    $abschluss->uebernommen($entry);

                    // Ein Teil war brauchbar, ein anderer hatte die falsche
                    // Sprache: den Release sperren und fuer den Rest weitersuchen.
                    if ($this->sprachfehler !== null) {
                        $abschluss->teilweiseUnbrauchbar($entry, $this->sprachfehler);
                    }
                } elseif ($this->letzterGrund === self::NICHTS_ZU_UEBERNEHMEN) {
                    $skipped++;
                    $abschluss->ueberfluessig($entry, self::NICHTS_ZU_UEBERNEHMEN);
                } else {
                    $skipped++;
                    $abschluss->unbrauchbar($entry, $this->sprachfehler ?? $this->letzterGrund);
                }
            } catch (EndgueltigGescheitert $fehler) {
                $failed++;
                $this->logger->warn(sprintf('%s: %s', $entry['title'], $fehler->getMessage()));
                $abschluss->unbrauchbar($entry, $fehler->getMessage());
            } catch (Importhindernis $hindernis) {
                $failed++;
                $this->hindernisVermerken($entry, $hindernis, $abschluss);
            } catch (\Throwable $error) {
                // Alles Unbekannte: wiederholen, und nach fuenf Fehlversuchen
                // in Folge als unbrauchbar behandeln (siehe hindernisVermerken).
                $failed++;
                $this->hindernisVermerken(
                    $entry,
                    new Importhindernis($error->getMessage(), Importhindernis::FEHLER, ursache: $error),
                    $abschluss
                );
            }
        }

        // Plex erfährt erst am Ende Bescheid: erst dann liegt alles an Ort
        // und Stelle, und ein Fehlschlag hier darf den Import nicht gefährden.
        $this->plexNotifier()->bibliothekAktualisiert($angefasst);

        // Ein Hindernis an der Umgebung gehoert sofort auf die Systemseite,
        // nicht erst mit der naechsten stuendlichen Pruefung; und wieder weg,
        // sobald es behoben ist.
        if ($this->zustandPruefen) {
            (new CommandQueue($this->database))->push('CheckHealth', [], 3, 'system');
        }

        $summary = sprintf('%d Dateien importiert, %d ohne Zuordnung, %d fehlgeschlagen', $imported, $skipped, $failed);

        $progress->report(100, $summary);
        $this->logger->info("Import beendet: $summary");
    }

    /**
     * Haelt fest, woran der Import hing, und wann es weitergeht.
     *
     * Der Auftrag wird ein Hinweis mit Ursache. Liegt sie an der Umgebung,
     * prueft der Downloadabgleich jede Minute, ob sie behoben ist, und legt
     * ihn dann sofort wieder vor; sonst nach 1, 2, 4, 8 und dann alle 15
     * Minuten. Ein unbekannter Fehler gilt nach fuenf Fehlversuchen in Folge
     * als unbrauchbar: dann wird das Release gesperrt und Ersatz gesucht,
     * statt dass der Auftrag tagelang an derselben Stelle haengt.
     *
     * Ins Protokoll kommt die Ursache, wenn sie neu ist; dieselbe Ursache beim
     * naechsten Versuch nur noch als Einzelheit. Bis 0.8.12 stand jeder
     * Versuch als eigener Fehler dort.
     *
     * @param array<string, mixed> $entry
     */
    private function hindernisVermerken(array $entry, Importhindernis $hindernis, \App\Download\Abschluss $abschluss): void
    {
        $gleich   = ($entry['hindernis'] ?? null) === $hindernis->art;
        $versuche = $gleich ? (int) ($entry['versuche'] ?? 0) + 1 : 1;

        if ($hindernis->art === Importhindernis::FEHLER && $versuche >= Wiedervorlage::UNBEKANNT_HOECHSTENS) {
            $this->logger->error(sprintf(
                '«%s»: Der Import scheiterte %d-mal in Folge: %s Release gesperrt, es wird Ersatz gesucht.',
                $entry['title'],
                $versuche,
                self::satz($hindernis->getMessage())
            ));
            $abschluss->unbrauchbar($entry, sprintf('%d-mal gescheitert: %s', $versuche, $hindernis->getMessage()));

            return;
        }

        $abstand = Wiedervorlage::abstand($versuche);
        $meldung = $this->hindernisSatz($hindernis, $versuche, $abstand);

        // Bereinigt und nach Zeichen gekuerzt, nicht nach Bytes: ein halbes
        // Umlaut-Byte oder ein Dateiname in fremder Codierung liess das UPDATE
        // im strengen Modus scheitern, und mit ihm den ganzen Lauf. Die Zeiten
        // aus der Datenbank, denn mit NOW() wird verglichen.
        $this->database->execute(
            "UPDATE queue_item
                SET status = 'warning', status_message = ?, import_versuch_am = NOW(),
                    hindernis = ?, hindernis_pfad = ?, hindernis_bedarf = ?, versuche = ?,
                    wieder_ab = NOW() + INTERVAL ? MINUTE
              WHERE id = ?",
            [
                mb_substr(mb_scrub($meldung, 'UTF-8'), 0, 500),
                $hindernis->art,
                $hindernis->pfad === null ? null : mb_substr(mb_scrub($hindernis->pfad, 'UTF-8'), 0, 1024),
                $hindernis->bedarf,
                min($versuche, 65535),
                $abstand,
                (int) $entry['id'],
            ]
        );

        $satz = sprintf('«%s»: %s', $entry['title'], $meldung);

        if ($gleich) {
            $this->logger->debug($satz);

            // Eine Datei, die nach drei Versuchen noch belegt ist, verdient
            // einen Eintrag im Zustand: da haelt sie jemand fest.
            if ($hindernis->art === Importhindernis::BELEGT && $versuche === 3) {
                $this->zustandPruefen = true;
            }

            return;
        }

        match ($hindernis->art) {
            Importhindernis::FEHLER => $this->logger->error($satz),
            Importhindernis::BELEGT => $this->logger->info($satz),
            default                 => $this->logger->warn($satz),
        };

        if ($hindernis->anDerUmgebung()) {
            $this->zustandPruefen = true;
        }
    }

    /** Die Meldung am Auftrag: was los ist und was als Naechstes geschieht. */
    private function hindernisSatz(Importhindernis $hindernis, int $versuche, int $abstand): string
    {
        $um = date('H:i', time() + $abstand * 60);

        $weiter = match ($hindernis->art) {
            Importhindernis::BELEGT => "Neuer Versuch um $um.",
            Importhindernis::FEHLER => sprintf(
                'Neuer Versuch um %s (%d von %d).',
                $um,
                $versuche + 1,
                Wiedervorlage::UNBEKANNT_HOECHSTENS
            ),
            default => 'Der Import läuft von selbst an, sobald das behoben ist.',
        };

        return self::satz($hindernis->getMessage()) . ' ' . $weiter;
    }

    /** Ein Satz mit Schlusszeichen, ohne es zu verdoppeln. */
    private static function satz(string $text): string
    {
        $text = rtrim($text);

        return preg_match('/[.!?]$/u', $text) === 1 ? $text : $text . '.';
    }

    /**
     * Warum nichts uebernommen wurde.
     *
     * Es sind zwei verschiedene Lagen, und sie brauchen verschiedene
     * Antworten. «Nichts zu uebernehmen» heisst: alles ist in Ordnung, im
     * Regal steht schon etwas Besseres — da wird kein weiterer Versuch etwas
     * aendern. «Ohne Zuordnung» heisst: da lag etwas, das sich keiner Folge
     * zuweisen liess — das ist ein Fall fuer jemanden, der hinsieht.
     *
     * Bisher stand ueber beiden derselbe Satz. Er war nicht falsch, aber er
     * sagte nichts, und CheckDownloads konnte die beiden deshalb nicht
     * auseinanderhalten.
     */
    public const NICHTS_ZU_UEBERNEHMEN = 'Nichts zu übernehmen, die vorhandene Fassung ist besser';
    public const OHNE_ZUORDNUNG        = 'Keine Datei konnte zugeordnet werden';
    public const FALSCHE_SPRACHE       = 'Weggeräumt: die Datei hat nicht die verlangte Sprache';

    /** Der Grund des letzten Durchgangs, fuer die Meldung am Auftrag. */
    private string $letzterGrund = self::OHNE_ZUORDNUNG;

    /** Hatte eine Datei dieses Auftrags die falsche Sprache? Dann mit Befund. */
    private ?string $sprachfehler = null;

    /**
     * @param array<string, mixed> $entry Zeile aus queue_item
     * @return int Anzahl importierter Dateien
     */
    private function importOne(array $entry): int
    {
        $path = (string) ($entry['output_path'] ?? '');

        if ($path === '' || !is_dir($path)) {
            // Manche Clients liefern den Pfad zur Einzeldatei statt zum Ordner.
            if ($path !== '' && is_file($path)) {
                return $this->importFiles($entry, [
                    new ScannedFile($path, basename($path), basename($path), (int) filesize($path)),
                ], dirname($path));
            }

            // Fehlt schon der Ordner darueber, ist nicht der Download weg,
            // sondern das Laufwerk: eine getrennte Netzfreigabe, eine Platte,
            // die schlaeft, oder ein Pfad, den nur der Rechner des Clients
            // kennt. Dann wird nichts gesperrt; der Import laeuft an, sobald
            // die Ablage wieder erreichbar ist.
            $darueber = $path === '' ? '' : dirname($path);

            if ($darueber !== '' && $darueber !== $path && !is_dir($darueber)) {
                throw new Importhindernis(
                    sprintf(
                        'Die Ablage %s ist nicht erreichbar (Laufwerk getrennt, Netzfreigabe weg, '
                        . 'oder der Pfad gehört zum Rechner des Download-Clients).',
                        $darueber
                    ),
                    Importhindernis::QUELLE,
                    $darueber
                );
            }

            // Der Ordner ist weg — und er kommt nicht wieder.
            //
            // NZBGet raeumt ihn selbst weg, wenn die Gesundheit eines Downloads
            // unter den kritischen Wert faellt und «HealthCheck» auf «Delete»
            // steht: der Auftrag wandert in den Verlauf, die Dateien werden
            // geloescht. Foyer stand danach vor einem leeren Pfad und schrieb
            // jede Minute denselben Hinweis.
            //
            // Ein Hinweis ist aber das Falsche: hier wartet nichts mehr, hier
            // ist etwas endgueltig schiefgegangen. Also behandeln wie einen
            // gescheiterten Download — sperren und Ersatz suchen.
            throw new EndgueltigGescheitert(
                'Ablageordner nicht gefunden: ' . ($path === '' ? '(leer)' : $path)
                . '. NZBGet hat ihn vermutlich selbst weggeräumt (HealthCheck).'
            );
        }

        $files = $this->scanner->videoFiles($path);

        // Nichts gefunden? Vielleicht ist es nur noch verpackt.
        //
        // NZBGet entpackt die oberste Ebene. Steckt darin ein weiteres Archiv
        // — und bei manchen Releases stecken drei ineinander —, bleibt es
        // liegen, und der Auftrag gilt trotzdem als erfolgreich. Im Ordner
        // liegt dann eine Kette von Unterordnern und ganz unten ein «.r00».
        if ($files === []) {
            $entpackt = $this->entpacker()->auspacken(
                $path,
                \App\Download\Kennwort::liste(
                    (string) $this->config->setting('unpack_passwords', '')
                )
            );

            if ($entpackt > 0) {
                $files = $this->scanner->videoFiles($path);
            }
        }

        if ($files === []) {
            $this->ohneVideodatei($path);
        }

        return $this->importFiles($entry, $files, $path);
    }

    /**
     * Im Ablageordner liegt keine Videodatei. Was nun?
     *
     * Bis 0.8.12 wurde daraus ein Hinweis, und der Auftrag wartete — auf
     * nichts, denn der Download ist fertig, und von selbst kommt keine
     * Videodatei mehr dazu. Jetzt wird nach der Ursache unterschieden:
     *
     * - Liegen noch Archive da und Foyer hat kein unrar, fehlt eine
     *   Einstellung. Das Release ist nicht schuld; der Import laeuft an,
     *   sobald unrar gefunden wird.
     * - Scheiterte das Nachentpacken am Schreiben, ist die Platte voll.
     * - Sonst ist das Release unbrauchbar: leerer Ordner, nur Beiwerk, ein
     *   Archiv, das sich nicht oeffnen laesst. Dann wird es gesperrt und
     *   sofort Ersatz gesucht.
     *
     * Die Meldung sagt dabei immer, WO nichts liegt und WAS stattdessen dort
     * liegt: «keine Videodatei» allein ist als Auskunft zu duenn.
     */
    private function ohneVideodatei(string $path): never
    {
        $befund = sprintf('Im Ablageordner liegt keine Videodatei. %s: %s', $path, $this->wasLiegtDa($path));

        if ($this->entpacker()->hatArchive($path)) {
            if (!$this->entpacker()->bereit()) {
                throw new Importhindernis(
                    $befund . '. Foyer könnte nachentpacken, findet aber kein unrar: den Pfad unter '
                    . 'Einstellungen, Medien eintragen (NZBGet bringt es mit)',
                    Importhindernis::EINSTELLUNG,
                    'unrar'
                );
            }

            if ($this->entpacker()->scheiterteAmSchreiben()) {
                $belegt = self::ordnergroesse($path);

                throw new Importhindernis(
                    $befund . '. Beim Nachentpacken war die Platte voll oder der Ordner gesperrt',
                    Importhindernis::PLATZ,
                    $path,
                    Wiedervorlage::mitPolster($belegt)
                );
            }

            throw new EndgueltigGescheitert(
                $befund . '. Die Archive lassen sich nicht öffnen: beschädigt, oder das Kennwort fehlt.'
            );
        }

        throw new EndgueltigGescheitert($befund . '.');
    }

    /** Wie viel im Ordner liegt, in Bytes. */
    private static function ordnergroesse(string $ordner): int
    {
        $summe = 0;

        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($ordner, \FilesystemIterator::SKIP_DOTS)
        ) as $datei) {
            if ($datei instanceof \SplFileInfo && $datei->isFile()) {
                $summe += (int) $datei->getSize();
            }
        }

        return $summe;
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<ScannedFile>    $files
     */
    private function importFiles(array $entry, array $files, string $sourceFolder): int
    {
        $item = $this->database->one('SELECT * FROM media_item WHERE id = ?', [$entry['item_id']]);

        if ($item === null) {
            throw new \RuntimeException('Der zugehörige Bibliothekseintrag existiert nicht mehr.');
        }

        $type      = MediaType::from((string) $item['media_type']);
        $profile   = $this->profileFor((int) $item['quality_profile_id']);
        $itemPath  = $this->ensureItemPath($item);
        $imported  = 0;
        $this->letzterGrund = self::OHNE_ZUORDNUNG;
        $this->sprachfehler = null;

        // Erst nachsehen, ob am Ziel ueberhaupt geschrieben werden kann. Sonst
        // liefe vorher fuer jede Datei ffprobe, und das Ergebnis waere am Ende
        // dasselbe: ein fehlender oder gesperrter Wurzelordner.
        $this->zielPruefen($itemPath);

        // Groesste Datei zuerst. Bei einem Film landen alle Videodateien eines
        // Downloads auf derselben Einheit: die erste gewinnt, jede weitere muss
        // sie schlagen. Alphabetisch kam «…-sample.mkv» vor «….mkv» ('-' vor
        // '.'), das Sample wuerde der Film, und der echte Film gaelte danach als
        // «nicht besser» und ginge mit dem Ablageordner verloren.
        usort($files, static fn (ScannedFile $a, ScannedFile $b): int => $b->size <=> $a->size);

        foreach ($files as $file) {
            $parsed = $this->parser->parse($file->nameWithoutExtension());
            $units  = $type === MediaType::Movie
                ? $this->movieUnit((int) $item['id'])
                : $this->episodeUnits((int) $item['id'], $file, $parsed);

            if ($units === []) {
                $this->logger->warn(sprintf(
                    '%s ließ sich keiner Folge von %s zuordnen.',
                    $file->filename,
                    $item['title']
                ));
                $this->letzterGrund = self::OHNE_ZUORDNUNG;
                continue;
            }

            // Qualitaet aus dem Dateinamen; sagt der nichts, gilt die des
            // Auftrags, denn danach wurde er ja angenommen.
            $qualityId = $parsed?->quality?->qualityId ?: (int) $entry['quality_id'];
            $revision  = $parsed?->quality?->revision ?: (int) $entry['quality_revision'];

            $replaced = $this->nochVorhanden($this->existingFiles($units), $itemPath);

            $sprachtausch = false;

            if (!$this->worthReplacing($profile, $replaced, $qualityId, $revision,
                    $this->hoeheDesKandidaten($parsed, $qualityId))) {
                $sprachtausch = $this->sprachlicherErsatz($item, $replaced, $file);

                if (!$sprachtausch) {
                    $this->logger->info(sprintf(
                        '%s übersprungen, vorhandene Fassung ist nicht schlechter.',
                        $file->filename
                    ));
                    $this->letzterGrund = self::NICHTS_ZU_UEBERNEHMEN;
                    continue;
                }
            }

            /*
             * Die Datei befragen, VOR dem Verschieben.
             *
             * ffprobe braucht keinen Zielpfad, es liest die Datei, wo immer
             * sie liegt. Bis 0.8.12 las es sie zweimal, vorher fuer die
             * Sprache und nachher fuer die Aufloesung; jetzt einmal, und
             * beide Antworten stehen fest, solange noch nichts angefasst ist.
             *
             * Die Sprache: faellt die neue Fassung durch, bleibt die
             * Altdatei unberuehrt stehen, das Release kommt auf die
             * Sperrliste und es wird neu gesucht. Kaeme die Probe erst nach
             * dem Austausch, waere die gute Datei weg und nichts dafuer da.
             */
            $medien       = $this->messung($file->path);
            $sprachfehler = $this->sprachlichUnbrauchbar($item, $medien);

            if ($sprachfehler !== null) {
                $this->logger->warn(sprintf(
                    '%s nicht übernommen: %s. Die vorhandene Fassung bleibt.',
                    $file->filename,
                    $sprachfehler
                ));

                $this->mover->discard($file->path);
                $this->sprachfehler = 'falsche Sprache: ' . $sprachfehler;
                $this->letzterGrund = self::FALSCHE_SPRACHE;
                continue;
            }

            // Die Aufloesung: der Name hat bis hierher geraten, ffprobe weiss
            // es. Berichtigt wird vor der Benennung, damit Name und Datenbank
            // dasselbe sagen — und vor dem Austausch: ein «2160p», das in
            // Wahrheit 1080p ist, verdraengt keine echte 2160p-Datei.
            if ($medien !== null && $medien->normierteHoehe() !== null) {
                $berichtigt = \App\Domain\Quality::mitAufloesung($qualityId, $medien->normierteHoehe());

                if ($berichtigt !== $qualityId) {
                    $this->logger->debug(sprintf(
                        '%s: Auflösung aus der Datei %dp, Qualität berichtigt.',
                        $file->filename,
                        $medien->normierteHoehe()
                    ));

                    $qualityId = $berichtigt;

                    if (!$sprachtausch && $replaced !== []
                        && !$this->worthReplacing($profile, $replaced, $qualityId, $revision, $medien->normierteHoehe())
                    ) {
                        $this->logger->info(sprintf(
                            '%s übersprungen: laut Datei nur %dp, die vorhandene Fassung ist nicht schlechter.',
                            $file->filename,
                            $medien->normierteHoehe()
                        ));
                        $this->letzterGrund = self::NICHTS_ZU_UEBERNEHMEN;
                        continue;
                    }
                }
            }

            $target = $this->targetPath($item, $type, $itemPath, $units, $file, $qualityId, $profile, $parsed?->releaseGroup);

            /*
             * Der Austausch, in einer Reihenfolge, die sich zuruecknehmen laesst.
             *
             * Bis 0.8.12: verschieben, die alten Dateien wegraeumen und ihre
             * Zeilen loeschen, dann die neue Zeile schreiben. Scheiterte das
             * Schreiben, war die alte Fassung weg und die neue unverbucht; der
             * naechste Versuch fand im Ablageordner nichts mehr. Hiess die
             * neue Datei wie die alte, bekam sie obendrein ein «(2)», weil
             * die alte beim Verschieben noch dalag. Und liess sich eine alte
             * Datei nicht wegraeumen, weil Plex sie offen hielt, verschwand
             * trotzdem ihre Zeile, und der naechste Scan las sie als neu ein.
             *
             * Jetzt:
             * 1. die alten Dateien beiseite, neben sich selbst umbenannt. Ist
             *    eine in Benutzung, scheitert der Import hier, bevor etwas
             *    passiert ist, und wird bald wiederholt.
             * 2. die neue Datei an ihren Platz, unter ihrem richtigen Namen.
             * 3. in einem Zug die alten Zeilen loeschen, die neue schreiben.
             * 4. erst dann die alten Dateien in den Papierkorb.
             *
             * Scheitert 2 oder 3, wird zurueckgelegt, was schon bewegt wurde.
             */
            $beiseite = $this->altdateienBeiseite($replaced, $itemPath);

            try {
                $moved = $this->mover->moveIntoLibrary($file->path, $target);
            } catch (\Throwable $fehler) {
                $this->altdateienZurueck($beiseite, ueberschreiben: false);

                throw $fehler;
            }

            // Konnte ffprobe die Datei am Ursprungsort nicht lesen, gibt es
            // hier eine zweite Gelegenheit. Faellt sie dann durch, kommt sie
            // weg und die alte Fassung zurueck.
            if ($medien === null) {
                $medien = $this->medienleser()->lies($moved);
                $sprachfehler = $this->sprachlichUnbrauchbar($item, $medien);

                if ($sprachfehler !== null) {
                    $this->logger->warn(sprintf(
                        '«%s» hat die falsche Sprache: %s. Datei in den Papierkorb, Release gesperrt, es wird weitergesucht.',
                        $entry['title'],
                        $sprachfehler
                    ));

                    // Die neue Datei ist unerwuenscht: liess sie sich nicht
                    // wegraeumen, darf die alte sie ersetzen.
                    $this->mover->discard($moved);
                    $this->altdateienZurueck($beiseite, ueberschreiben: true);
                    $this->sprachfehler = 'falsche Sprache: ' . $sprachfehler;
                    $this->letzterGrund = self::FALSCHE_SPRACHE;
                    continue;
                }

                // Und die Aufloesung, wie oben: ein «2160p», das laut Messung
                // 1080p ist, verdraengt auch hier keine bessere Fassung.
                if ($medien !== null && $medien->normierteHoehe() !== null) {
                    $berichtigt = \App\Domain\Quality::mitAufloesung($qualityId, $medien->normierteHoehe());

                    if ($berichtigt !== $qualityId) {
                        $qualityId = $berichtigt;

                        if (!$sprachtausch && $replaced !== []
                            && !$this->worthReplacing($profile, $replaced, $qualityId, $revision, $medien->normierteHoehe())
                        ) {
                            $this->logger->info(sprintf(
                                '%s übersprungen: laut Datei nur %dp, die vorhandene Fassung ist nicht schlechter.',
                                $file->filename,
                                $medien->normierteHoehe()
                            ));

                            // Zurueck in die Ablage; von dort kaeme sie mit dem
                            // Abschluss ohnehin in den Papierkorb. Geht das
                            // nicht, gleich dorthin, damit die alte Fassung
                            // ihren Platz zurueckbekommt.
                            if (!$this->mover->zuruecklegen($moved, $file->path)) {
                                $this->mover->discard($moved);
                            }

                            $this->altdateienZurueck($beiseite, ueberschreiben: false);
                            $this->letzterGrund = self::NICHTS_ZU_UEBERNEHMEN;
                            continue;
                        }

                        // Der Name trug die geratene Stufe. Damit Name und
                        // Datenbank dasselbe sagen, ein Umbenennen im selben
                        // Ordner; misslingt es, bleibt der Name.
                        $richtig = $this->targetPath($item, $type, $itemPath, $units, $file, $qualityId, $profile, $parsed?->releaseGroup);

                        if ($richtig !== $moved && !file_exists($richtig) && @rename($moved, $richtig)) {
                            $moved = $richtig;
                        }
                    }
                }
            }

            try {
                $this->database->transaction(
                    function ($db) use ($item, $itemPath, $moved, $qualityId, $revision, $parsed, $units, $file, $medien, $replaced): int {
                        // Die alten Zeilen zuerst: die neue Datei kann denselben
                        // Namen tragen. Die Verknuepfungen zu den Folgen gehen
                        // per Fremdschluessel mit.
                        foreach ($replaced as $alt) {
                            $db->execute('DELETE FROM media_file WHERE id = ?', [(int) $alt['id']]);
                        }

                        $id = $db->insert('media_file', [
                            'item_id'          => (int) $item['id'],
                            'relative_path'    => $this->relativeTo($itemPath, $moved),
                            'size'             => (int) (@filesize($moved) ?: $file->size),
                            'quality_id'       => $qualityId,
                            'quality_revision' => $revision,
                            'release_group'    => $parsed?->releaseGroup,
                            'scene_name'       => $file->nameWithoutExtension(),
                            'original_path'    => $file->path,
                            ...MediaInfo::spalten($medien),
                        ]);

                        foreach ($units as $unit) {
                            $db->execute(
                                'INSERT IGNORE INTO unit_file (unit_id, file_id) VALUES (?, ?)',
                                [(int) $unit['id'], $id]
                            );
                        }

                        // Der Zulauf ist zu Ende: es liegt etwas da. Ab jetzt
                        // gehoert der Eintrag in den Bestand.
                        $db->execute(
                            'UPDATE media_item SET im_zulauf = 0 WHERE id = ? AND im_zulauf = 1',
                            [(int) $item['id']]
                        );

                        return $id;
                    }
                );
            } catch (\Throwable $fehler) {
                // Die neue Datei zurueck in die Ablage, die alte an ihren Platz.
                // Liess sich die neue nicht zuruecklegen, wird die alte nicht
                // ueber sie benannt: dann blieben beide stehen, statt dass der
                // neue Download verloren geht.
                $this->mover->zuruecklegen($moved, $file->path);
                $this->altdateienZurueck($beiseite, ueberschreiben: false);

                throw $fehler;
            }

            $this->altdateienWegraeumen($beiseite);
            $this->beidateienUebernehmen($file->path, $moved);
            $this->recordHistory($item, $units, $entry, $qualityId, $revision, $moved);

            // Dolby Vision 5 zeigt ein Fernseher ohne Dolby Vision Gruen-Violett,
            // und zu viele Spuren bringen manchen Fernseher aus dem Tritt. Ist
            // das Umwandeln oder Aufraeumen eingeschaltet, soll es gleich dran
            // sein, nicht erst beim stuendlichen Lauf.
            $umwandeln = $medien?->nurDolbyVision() === true
                && $this->config->settingBool(\App\Media\Umwandlung::SCHALTER);
            $aufraeumen = $medien !== null && str_ends_with(mb_strtolower($moved), '.mkv')
                && $this->config->settingBool(\App\Media\Umwandlung::SPUREN_SCHALTER)
                && \App\Media\Spurenwahl::ueberzaehlig($medien->alsArray(), \App\Media\Spurenwahl::behalten(
                    $profile->sprachen(), isset($item['original_language']) ? (string) $item['original_language'] : null
                )) > 0;

            if ($umwandeln || $aufraeumen) {
                (new CommandQueue($this->database))->push('ConvertVideos', [], 2, 'system');
            }

            $this->logger->info(sprintf(
                'Importiert: %s -> %s',
                $file->filename,
                $this->relativeTo($itemPath, $moved)
            ));

            $imported++;
        }

        return $imported;
    }

    /** Was ffprobe ueber diese Datei sagt; je Lauf einmal gefragt. */
    private function messung(string $pfad): ?MediaInfo
    {
        if (!array_key_exists($pfad, $this->messungen)) {
            $this->messungen[$pfad] = $this->medienleser()->lies($pfad);
        }

        return $this->messungen[$pfad];
    }

    /**
     * Laesst sich am Ziel schreiben?
     *
     * Gefragt wird der Ordner des Eintrags, oder, solange es ihn noch nicht
     * gibt, der Wurzelordner darueber. Fehlt der, ist das Laufwerk weg; darf
     * Foyer dort nichts anlegen, fehlt ein Recht. Beides liegt nicht am
     * Release, und beides meldet sich sofort im Zustand.
     */
    private function zielPruefen(string $itemPath): void
    {
        $ordner = is_dir($itemPath) ? $itemPath : dirname($itemPath);

        if (!is_dir($ordner)) {
            throw new Importhindernis(
                sprintf('Der Wurzelordner %s ist nicht erreichbar (Laufwerk getrennt oder Netzfreigabe weg).', $ordner),
                Importhindernis::ZIEL,
                $ordner
            );
        }

        if (!Wiedervorlage::beschreibbar($ordner)) {
            throw new Importhindernis(
                sprintf('In %s darf Foyer nicht schreiben. Das Dienstkonto braucht dort das Recht «Ändern».', $ordner),
                Importhindernis::ZIEL,
                $ordner
            );
        }
    }

    /**
     * Legt die Dateien, die ersetzt werden, neben sich selbst beiseite.
     *
     * Ein Umbenennen im selben Ordner: sofort fertig, auf jeder Platte, und
     * genauso schnell wieder rueckgaengig. Laesst sich eine nicht bewegen,
     * haelt sie jemand offen (meist Plex, das sie gerade abspielt). Dann wird
     * zurueckgelegt, was schon beiseite war, und der Import wartet kurz.
     *
     * @param list<array<string, mixed>> $replaced
     * @return list<array{alt: string, beiseite: string}>
     */
    private function altdateienBeiseite(array $replaced, string $itemPath): array
    {
        $beiseite = [];

        foreach ($replaced as $alt) {
            $pfad = FileMover::dateipfad($itemPath, (string) $alt['relative_path']);

            if ($pfad === null || !is_file($pfad)) {
                continue;
            }

            $neben = $pfad . self::BEISEITE;

            if (!@rename($pfad, $neben)) {
                $this->altdateienZurueck($beiseite, ueberschreiben: false);

                throw new Importhindernis(
                    sprintf(
                        'Die vorhandene Datei %s ist in Benutzung und lässt sich nicht ersetzen. Läuft sie gerade in Plex?',
                        basename($pfad)
                    ),
                    Importhindernis::BELEGT,
                    $pfad
                );
            }

            $beiseite[] = ['alt' => $pfad, 'beiseite' => $neben];
        }

        return $beiseite;
    }

    /**
     * Benennt beiseitegelegte Dateien zurueck.
     *
     * rename() ersetzt ein vorhandenes Ziel, unter Windows wie anderswo. Ohne
     * «ueberschreiben» bleibt eine Datei deshalb beiseite liegen, wenn an
     * ihrem alten Platz inzwischen etwas liegt, und das steht im Protokoll.
     *
     * @param list<array{alt: string, beiseite: string}> $beiseite
     */
    private function altdateienZurueck(array $beiseite, bool $ueberschreiben): void
    {
        foreach ($beiseite as $eintrag) {
            if (!$ueberschreiben && file_exists($eintrag['alt'])) {
                $this->logger->error(sprintf(
                    'An der Stelle von %s liegt inzwischen eine andere Datei; die alte bleibt als %s liegen. '
                    . 'Bitte von Hand nachsehen.',
                    basename($eintrag['alt']),
                    basename($eintrag['beiseite'])
                ));

                continue;
            }

            if (!@rename($eintrag['beiseite'], $eintrag['alt'])) {
                $this->logger->warn(sprintf(
                    '%s liess sich nicht zurückbenennen und liegt als %s im Ordner.',
                    basename($eintrag['alt']),
                    basename($eintrag['beiseite'])
                ));
            }
        }
    }

    /**
     * Die ersetzten Dateien in den Papierkorb, unter ihrem alten Namen.
     *
     * @param list<array{alt: string, beiseite: string}> $beiseite
     */
    private function altdateienWegraeumen(array $beiseite): void
    {
        foreach ($beiseite as $eintrag) {
            if (!$this->mover->discard($eintrag['beiseite'], basename($eintrag['alt']))) {
                $this->logger->warn(sprintf(
                    'Die ersetzte Datei liegt noch als %s im Ordner und kann gelöscht werden.',
                    $eintrag['beiseite']
                ));
            }
        }
    }

    /**
     * Der Nachentpacker, einmal je Lauf gebaut.
     *
     * Mit dem eingestellten unrar, sonst einem an den ueblichen Orten
     * (Entpacker::finde). Ohne unrar tut er nichts und verspricht nichts.
     */
    private function entpacker(): \App\Library\Entpacker
    {
        return $this->entpacker ??= new \App\Library\Entpacker(
            \App\Library\Entpacker::finde((string) $this->config->setting('unrar_path', '')),
            $this->logger
        );
    }

    private ?\App\Library\Entpacker $entpacker = null;

    /**
     * Was statt einer Videodatei im Ordner liegt.
     *
     * Archive heissen hier beim Namen: liegen noch .rar oder .7z da, wurde
     * nicht entpackt — und dann ist die Frage nicht «wo ist der Film», sondern
     * «warum hat NZBGet nicht ausgepackt». Das ist ein anderer Handgriff.
     */
    private function wasLiegtDa(string $pfad): string
    {
        if (!is_dir($pfad)) {
            return 'der Ordner existiert nicht';
        }

        $eintraege = @scandir($pfad) ?: [];
        $zaehlung  = [];

        foreach ($eintraege as $eintrag) {
            if ($eintrag === '.' || $eintrag === '..') {
                continue;
            }

            $endung = is_dir($pfad . DIRECTORY_SEPARATOR . $eintrag)
                ? 'Ordner'
                : mb_strtolower(pathinfo($eintrag, PATHINFO_EXTENSION) ?: 'ohne Endung');

            $zaehlung[$endung] = ($zaehlung[$endung] ?? 0) + 1;
        }

        if ($zaehlung === []) {
            return 'der Ordner ist leer';
        }

        arsort($zaehlung);

        $teile = [];

        foreach (array_slice($zaehlung, 0, 4, true) as $art => $anzahl) {
            $teile[] = $anzahl > 1 ? $anzahl . '×' . $art : (string) $art;
        }

        $satz = implode(', ', $teile);

        // Der haeufigste Fall verdient einen Hinweis, keine Raterei.
        if (isset($zaehlung['rar']) || isset($zaehlung['7z']) || isset($zaehlung['zip'])) {
            $satz .= ' — es wurde nicht entpackt';
        }

        return $satz;
    }

    /**
     * Scheitert diese Datei an der Sprachforderung des Profils?
     *
     * Vor dem Download hatte Foyer nur einen Namen, und «MULTi» galt als
     * Treffer fuer jede geforderte Sprache. In aller Regel stimmt das; wenn
     * nicht, laegen sechzig Gigabyte im Regal, die niemand anschauen kann.
     * Mit den gelesenen Tonspuren wird die Annahme geprueft statt geglaubt,
     * und zwar mit denselben Angaben, die danach in media_file stehen.
     *
     * Gibt den Grund zurueck, oder null wenn alles passt. Konnte ffprobe die
     * Datei nicht lesen, gilt sie als unverdaechtig: Nichtwissen ist kein
     * Grund, eine Datei abzuweisen.
     *
     * @param array<string, mixed> $item
     */
    private function sprachlichUnbrauchbar(array $item, ?MediaInfo $angaben): ?string
    {
        if ($angaben === null) {
            return null;
        }

        $befund = (new \App\Library\Sprachpruefung($this->database))->beanstandung(
            MediaInfo::spalten($angaben),
            (int) $item['id']
        );

        return $befund === null ? null : \App\Library\Sprachpruefung::satz($befund);
    }

    /**
     * Baut den Zielpfad. Ohne aktivierte Umbenennung bleibt der urspruengliche
     * Dateiname stehen, der Ordner wird aber trotzdem bestimmt.
     *
     * @param array<string, mixed>       $item
     * @param list<array<string, mixed>> $units
     */
    private function targetPath(
        array $item,
        MediaType $type,
        string $itemPath,
        array $units,
        ScannedFile $file,
        int $qualityId,
        QualityProfile $profile,
        ?string $releaseGroup,
    ): string {
        $extension = pathinfo($file->filename, PATHINFO_EXTENSION);
        $quality   = $profile->title($qualityId);

        if ($type === MediaType::Movie) {
            $stem = $this->namer->renamingEnabled()
                ? $this->namer->movieFile($item, $quality, $releaseGroup)
                : $file->nameWithoutExtension();

            return $itemPath . DIRECTORY_SEPARATOR . "$stem.$extension";
        }

        $season = (int) ($this->database->scalar(
            'SELECT g.number FROM media_group g WHERE g.id = ?',
            [$units[0]['group_id']]
        ) ?? 0);

        $folder = (bool) $item['season_folder']
            ? $itemPath . DIRECTORY_SEPARATOR . $this->namer->seasonFolder($season)
            : $itemPath;

        $stem = $this->namer->renamingEnabled()
            ? $this->namer->episodeFile($item, $season, $units, $quality, $releaseGroup)
            : $file->nameWithoutExtension();

        return $folder . DIRECTORY_SEPARATOR . "$stem.$extension";
    }

    /**
     * Legt den Ordner des Eintrags fest und speichert ihn, falls er fehlt. Das
     * betrifft Eintraege, die ueber einen Antrag entstanden sind und noch nie
     * eine Datei hatten.
     *
     * @param array<string, mixed> $item
     */
    private function ensureItemPath(array $item): string
    {
        $path = (string) ($item['path'] ?? '');

        if ($path !== '') {
            return rtrim($path, '/\\');
        }

        $root = $this->database->scalar(
            'SELECT path FROM root_folder WHERE id = ? OR media_type IN (?, ?) ORDER BY id LIMIT 1',
            [$item['root_folder_id'], (string) $item['media_type'], 'both']
        );

        // Eine fehlende Einstellung, kein kaputtes Release: der Import laeuft
        // an, sobald es einen Wurzelordner gibt.
        if ($root === null) {
            throw new Importhindernis(
                sprintf(
                    'Es ist kein Wurzelordner für %s eingerichtet (Einstellungen, Medien)',
                    (string) $item['media_type'] === 'series' ? 'Serien' : 'Filme'
                ),
                Importhindernis::EINSTELLUNG,
                'wurzel:' . (string) $item['media_type']
            );
        }

        $path = rtrim((string) $root, '/\\') . DIRECTORY_SEPARATOR . $this->namer->itemFolder($item);

        $this->database->update('media_item', ['path' => $path], 'id = ?', [$item['id']]);

        return $path;
    }

    /**
     * @param list<array<string, mixed>> $units
     * @return list<array<string, mixed>>
     */
    private function existingFiles(array $units): array
    {
        $ids = array_map(static fn (array $u): int => (int) $u['id'], $units);

        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        return $this->database->all(
            "SELECT DISTINCT f.* FROM media_file f
               JOIN unit_file uf ON uf.file_id = f.id
              WHERE uf.unit_id IN ($placeholders)",
            $ids
        );
    }

    /**
     * Nur Dateien, die es auf der Platte noch gibt. Eine von Hand geloeschte
     * Datei stand sonst weiter in der Datenbank und blockierte den Import als
     * «vorhandene Fassung ist besser»: ein geloeschtes Sample hielt so den
     * echten Film draussen. Solche Eintraege werden entfernt, wie es der
     * naechste Bestandslauf ohnehin taete.
     *
     * @param list<array<string, mixed>> $dateien
     * @return list<array<string, mixed>>
     */
    private function nochVorhanden(array $dateien, string $itemPath): array
    {
        $bleiben = [];

        foreach ($dateien as $datei) {
            $pfad = $itemPath . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, (string) $datei['relative_path']);

            if (is_file($pfad)) {
                $bleiben[] = $datei;
                continue;
            }

            $this->database->execute('DELETE FROM unit_file WHERE file_id = ?', [(int) $datei['id']]);
            $this->database->execute('DELETE FROM media_file WHERE id = ?', [(int) $datei['id']]);
            $this->logger->info(sprintf(
                '%s gibt es nicht mehr; der Eintrag wurde entfernt und zählt beim Import nicht.',
                $datei['relative_path']
            ));
        }

        return $bleiben;
    }

    /** @param list<array<string, mixed>> $existing */
    private function worthReplacing(
        QualityProfile $profile,
        array $existing,
        int $qualityId,
        int $revision,
        int $hoehe = 0,
    ): bool {
        foreach ($existing as $file) {
            if (!$profile->isUpgrade((int) $file['quality_id'], (int) $file['quality_revision'], $qualityId, $revision)) {
                return false;
            }

            if (self::wuerdeVerschlechtern($file, $hoehe)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Die Aufloesung des Release, das hereinkommen will.
     *
     * Zuerst aus dem Namen. Steht dort nichts — der Ablageordner nennt sie,
     * die entpackte Datei darin oft nicht —, dann ueber die Qualitaetsstufe:
     * die kennt jede Stufe ohnehin, und sie stammt in diesem Fall aus dem
     * Auftrag, also aus dem Releasenamen, unter dem zugegriffen wurde.
     */
    private function hoeheDesKandidaten(?object $parsed, int $qualityId): int
    {
        $ausNamen = (int) ($parsed?->quality?->resolution ?? 0);

        if ($ausNamen > 0) {
            return $ausNamen;
        }

        if ($qualityId <= 0) {
            return 0;
        }

        return (int) $this->database->scalar(
            'SELECT resolution FROM quality_definition WHERE quality_id = ?',
            [$qualityId]
        );
    }

    /**
     * Waere das ein Rueckschritt in der Aufloesung?
     *
     * Die Qualitaetsstufe kommt aus dem Namen. Traegt eine Datei keinen — bei
     * einem Import heisst sie hinterher «Titel 2025.mkv» —, bleibt
     * `quality_id` auf null, und null ist schlechter als alles. Jedes Release
     * gilt dann als Aufwertung, auch ein 1080p-WEB gegen ein 4K-Remux.
     *
     * ffprobe weiss es besser, und sein Wissen steht in `media_info`. Mehr als
     * die Aufloesung laesst sich daraus nicht ableiten — ob eine Datei von der
     * Scheibe oder vom Streamdienst stammt, sieht man ihr nicht an, und die
     * Groessenbaender taugen dafuer auch nicht: ein grosses Remux liegt
     * ueber jedem davon.
     *
     * Die Aufloesung genuegt aber fuer die eine Frage, um die es hier geht.
     * Eine gemessene 2160p-Datei wird nicht durch ein 1080p-Release ersetzt,
     * ganz gleich was in der Datenbank steht.
     *
     * @param array<string, mixed> $vorhanden
     */
    private static function wuerdeVerschlechtern(array $vorhanden, int $hoehe): bool
    {
        if ($hoehe <= 0 || (string) ($vorhanden['media_source'] ?? '') !== 'ffprobe') {
            return false;
        }

        $angaben = json_decode((string) ($vorhanden['media_info'] ?? ''), true);
        $gemessen = (int) ($angaben['hoehe'] ?? 0);

        return $gemessen > 0 && $hoehe < $gemessen;
    }

    /**
     * Darf eine schlechtere Fassung eine sprachlich untaugliche ersetzen?
     *
     * `worthReplacing()` sieht allein auf die Qualitaet. Das reicht nicht,
     * solange eine vorhandene Datei die Sprachforderung des Profils verletzt:
     * sie ist dann keine Versorgung, sondern ein Platzhalter, den niemand
     * ansehen kann — und sie blockiert trotzdem jeden Ersatz gleicher oder
     * geringerer Qualitaet.
     *
     * Ein Beispiel: ein Film liegt als WEBDL-2160p mit franzoesischer und
     * englischer Tonspur da, das Profil verlangt Deutsch, und die deutsche
     * Fassung ist ebenfalls WEBDL-2160p. Gleicher Rang, keine hoehere
     * Revision, also kein Aufstieg — der Import braeche jedes Mal mit
     * «vorhandene Fassung ist nicht schlechter» ab. Auch eine schlechtere
     * deutsche Fassung scheiterte daran, denn sie ist ja noch weniger ein
     * Aufstieg.
     *
     * Zwei Bedingungen, beide streng:
     *
     * 1. JEDE vorhandene Datei muss an der Sprache scheitern. Reicht eine
     *    brauchbare, bleibt es bei der Qualitaetsregel.
     * 2. Die neue Datei muss die geforderte Sprache NACHWEISLICH mitbringen.
     *    Gelesen wird sie dafuer am Ursprungsort, bevor irgendetwas
     *    verschoben oder weggeraeumt wird. Nichtwissen genuegt hier
     *    ausdruecklich nicht: anderswo ist «ich kann es nicht beurteilen» ein
     *    Grund, eine Datei in Ruhe zu lassen — hier waere es ein Grund, eine
     *    vorhandene wegzuwerfen, und das ist etwas anderes.
     *
     * @param array<string, mixed>       $item
     * @param list<array<string, mixed>> $vorhanden
     */
    private function sprachlicherErsatz(array $item, array $vorhanden, ScannedFile $datei): bool
    {
        if ($vorhanden === []) {
            return false;
        }

        $pruefung = new \App\Library\Sprachpruefung($this->database);

        foreach ($vorhanden as $alt) {
            if ($pruefung->beanstandung($alt, (int) $item['id']) === null) {
                return false;
            }
        }

        $profil = $this->database->one(
            'SELECT languages FROM quality_profile p
               JOIN media_item i ON i.quality_profile_id = p.id
              WHERE i.id = ?',
            [(int) $item['id']]
        );

        $verlangt = \App\Parser\Sprache::ausEingabe((string) ($profil['languages'] ?? ''));

        if ($verlangt === []) {
            return false;
        }

        $angaben = $this->messung($datei->path);

        if ($angaben === null) {
            return false;
        }

        // Durch dieselbe Umrechnung wie die Sprachpruefung: ffprobe schreibt
        // je nach Datei «deu», «ger» oder «de», das Profil fuehrt «de».
        $gefunden = \App\Parser\Sprache::ausIndexer(implode(',', $angaben->sprachen()));

        if (array_intersect($gefunden, array_map('mb_strtolower', $verlangt)) === []) {
            return false;
        }

        $this->logger->info(sprintf(
            '%s ersetzt die vorhandene Fassung trotz gleicher oder geringerer Qualität: '
            . 'die vorhandene erfüllt die Sprachforderung nicht, diese schon (%s).',
            $datei->filename,
            implode(', ', $gefunden)
        ));

        return true;
    }

    /** @return list<array<string, mixed>> */
    private function movieUnit(int $itemId): array
    {
        return $this->database->all(
            'SELECT * FROM media_unit WHERE item_id = ? AND group_id IS NULL LIMIT 1',
            [$itemId]
        );
    }

    /** @return list<array<string, mixed>> */
    private function episodeUnits(int $itemId, ScannedFile $file, ?object $parsed): array
    {
        if ($parsed === null) {
            return [];
        }

        if ($parsed->airDate !== null) {
            return $this->database->all(
                'SELECT * FROM media_unit WHERE item_id = ? AND air_date = ?',
                [$itemId, $parsed->airDate]
            );
        }

        if ($parsed->episodeNumbers === []) {
            return [];
        }

        $season = $parsed->seasonNumber ?? $this->seasonFromPath($file->relativePath);

        if ($season === null) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($parsed->episodeNumbers), '?'));

        return $this->database->all(
            "SELECT u.* FROM media_unit u
               JOIN media_group g ON g.id = u.group_id
              WHERE u.item_id = ? AND g.number = ? AND u.number IN ($placeholders)
           ORDER BY u.number ASC",
            [$itemId, $season, ...$parsed->episodeNumbers]
        );
    }

    private function seasonFromPath(string $relativePath): ?int
    {
        foreach (array_reverse(explode('/', dirname($relativePath))) as $segment) {
            if (preg_match('/^(?:staffel|season|saison|temporada)[-_. ]*(\d{1,3})$/i', $segment, $m) === 1) {
                return (int) $m[1];
            }

            if (preg_match('/^s(\d{1,3})$/i', $segment, $m) === 1) {
                return (int) $m[1];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed>       $item
     * @param list<array<string, mixed>> $units
     * @param array<string, mixed>       $entry
     */
    private function recordHistory(
        array $item,
        array $units,
        array $entry,
        int $qualityId,
        int $revision,
        string $target,
    ): void {
        foreach ($units as $unit) {
            $this->database->insert('history', [
                'item_id'          => (int) $item['id'],
                'unit_id'          => (int) $unit['id'],
                'event_type'       => 'download_folder_imported',
                'source_title'     => (string) $entry['title'],
                'quality_id'       => $qualityId,
                'quality_revision' => $revision,
                'download_id'      => (string) $entry['download_id'],
                'data'             => json_encode(['path' => $target], JSON_UNESCAPED_UNICODE),
            ]);
        }
    }

    private function relativeTo(string $base, string $path): string
    {
        $normalisedBase = rtrim(str_replace('\\', '/', $base), '/');
        $normalisedPath = str_replace('\\', '/', $path);

        return ltrim(substr($normalisedPath, strlen($normalisedBase)), '/');
    }

    protected function httpClient(): HttpClientInterface
    {
        return new HttpClient();
    }

    /**
     * Nimmt Dateien mit, die neben dem Video liegen und denselben Namen tragen.
     *
     * Das sind vor allem Untertitel. Sie werden auf den neuen Namen des Videos
     * umgetauft, damit der Abspieler sie wiederfindet; ein Sprachkuerzel wie
     * ".de" oder ".en.forced" zwischen Name und Endung bleibt dabei erhalten.
     */
    private function beidateienUebernehmen(string $quelle, string $ziel): void
    {
        $endungen = array_filter(array_map(
            static fn (string $e): string => strtolower(trim($e, " \t.")),
            explode(',', (string) $this->config->setting('import_extra_files', ''))
        ));

        if ($endungen === []) {
            return;
        }

        $ordner    = dirname($quelle);
        $stamm     = pathinfo($quelle, PATHINFO_FILENAME);
        $zielStamm = dirname($ziel) . DIRECTORY_SEPARATOR . pathinfo($ziel, PATHINFO_FILENAME);
        $anzahl    = 0;

        foreach (glob($ordner . DIRECTORY_SEPARATOR . '*') ?: [] as $kandidat) {
            if (!is_file($kandidat)) {
                continue;
            }

            $name = basename($kandidat);

            if (!str_starts_with($name, $stamm . '.')) {
                continue;
            }

            // Alles zwischen dem Stamm und der Endung ist Zusatz, etwa die
            // Sprache. Er wird unveraendert uebernommen.
            $rest    = substr($name, strlen($stamm) + 1);
            $teile   = explode('.', $rest);
            $endung  = strtolower((string) array_pop($teile));

            if (!in_array($endung, $endungen, true)) {
                continue;
            }

            $zusatz    = $teile === [] ? '' : '.' . implode('.', $teile);
            $neuerName = $zielStamm . $zusatz . '.' . $endung;

            try {
                $this->mover->moveIntoLibrary($kandidat, $neuerName);
                $anzahl++;
            } catch (\Throwable $fehler) {
                $this->logger->warn("Beidatei $name nicht übernommen: " . $fehler->getMessage());
            }
        }

        if ($anzahl > 0) {
            $this->logger->debug("$anzahl Beidateien übernommen.");
        }
    }

    /** Ausgelagert, damit Tests einen Ersatz einsetzen können. */
    protected function plexNotifier(): PlexNotifier
    {
        return new PlexNotifier($this->config, $this->logger, $this->httpClient());
    }
}
