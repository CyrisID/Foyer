<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Core\HttpClient;
use App\Core\HttpClientInterface;
use App\Domain\Kennung;
use App\Domain\MediaType;
use App\Metadata\ItemMetadata;
use App\Metadata\SearchHit;
use App\Metadata\MetadataFactory;
use App\Metadata\MetadataProvider;
use App\Metadata\TmdbClient;
use App\Parser\ReleaseParser;
use App\Task\AbstractTask;
use App\Task\TaskProgress;

/**
 * Ordnet eingelesene Einträge einem TMDB-Eintrag zu und holt die Metadaten.
 *
 * Der Scan kennt nur, was im Ordnernamen stand: Titel, vielleicht ein Jahr. Ab
 * hier bekommt ein Eintrag Beschreibung, Poster, Genres und vor allem die
 * vollständige Folgenliste. Erst damit weiß die Anwendung, dass von Staffel 5
 * nicht vier, sondern zehn Folgen existieren, und kann die fehlenden suchen.
 *
 * Zwei Wege führen hier hinein. Einträge ohne Kennung müssen erst gefunden
 * werden, das ist die heikle Stelle. Einträge mit Kennung werden nur
 * aufgefrischt, das ist unkritisch.
 */
class RefreshMetadataTask extends AbstractTask
{
    /** Nach dieser Zeit gilt ein Eintrag als auffrischungsbedürftig. */
    private const MAX_AGE_HOURS = 24;

    /**
     * Wie viele Eintraege ein gewoehnlicher Lauf anfasst.
     *
     * Bewusst niedrig: eine Serie kostet je Staffel eine Abfrage, und der
     * Abgleich soll nicht die halbe Nacht an der Quelle haengen.
     */
    private const GRENZE = 200;

    /** Und wie viele, wenn nach einer Standerhoehung alles einmal durch muss. */
    private const NACHZUG_GRENZE = 1000;

    /**
     * Was aus einer Quelle gelesen wird, waechst mit den Versionen. Diese
     * Nummer steht an jedem Eintrag; liegt sie darunter, wird er neu geholt,
     * egal wie frisch der letzte Abgleich war.
     *
     * Ohne sie laesst sich kein neues Feld ausrollen: die Aufgabe uebersprang
     * alles, was juenger als einen Tag war, und meldete «0 aufgefrischt».
     *
     * 1 = Titel, Beschreibung, Bilder, Genres, Bewertungen (bis 0.39)
     * 2 = Besetzung und Mannschaft (0.40)
     * 3 = Darstellerbilder mit absoluter Adresse richtig abgelegt (0.44)
     * 4 = IMDb-Bewertung von OMDb dazugeholt (0.50)
     * 5 = Zugehoerigkeit zu einer Reihe (0.80)
     * 6 = Besetzung mit TMDB-Nummer der Person, fuer die Darstellerseite (0.8.14)
     */
    public const STAND = 6;

    private MetadataFactory $quellen;
    private ReleaseParser $parser;

    /**
     * Fehlt der Schluessel nur fuer eine der beiden Arten, wird trotzdem
     * gearbeitet: dann eben nur an der anderen.
     *
     * @param list<string> $offen
     */
    private function nurEineArt(array $offen): bool
    {
        return count(array_unique($offen)) === 1 && count($offen) === 2;
    }

    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        $this->quellen = new MetadataFactory($this->config, $this->httpClient());

        // Welche Quelle eingestellt ist, entscheidet sich je Medientyp; ohne
        // Zugangsdaten ist keine von beiden zu gebrauchen.
        $offen = [];

        foreach ([MediaType::Movie, MediaType::Series] as $art) {
            $schluessel = $this->quellen->schluesselFuer($art);

            if (!$this->quellen->eingerichtet($schluessel)) {
                $offen[] = strtoupper($schluessel);
            }
        }

        if (count(array_unique($offen)) === 2 || (count($offen) > 0 && $this->nurEineArt($offen))) {
            $meldung = 'Für ' . implode(' und ', array_unique($offen)) . ' fehlt der Schlüssel.';
            $this->logger->warn($meldung . ' Metadaten werden übersprungen.');
            $progress->report(100, $meldung);

            return;
        }

        $this->parser       = new ReleaseParser();
        $this->auswahlFolgt = isset($body['ueberwache']) && is_array($body['ueberwache']);

        $items = $this->itemsToProcess($body);
        $total = count($items);

        if ($total === 0) {
            $progress->report(100, 'Alle Einträge sind aktuell.');

            return;
        }

        $matched = 0;
        $updated = 0;
        $failed  = 0;

        foreach ($items as $index => $item) {
            $progress->report(
                (int) round($index / $total * 100),
                sprintf('%s (%d von %d)', $item['title'], $index + 1, $total)
            );

            try {
                $hadId = $item['metadata_id'] !== null && $item['metadata_id'] !== '';

                if (!$hadId && !$this->matchItem($item)) {
                    $failed++;
                    continue;
                }

                if (!$hadId) {
                    $matched++;
                    $item = $this->database->one('SELECT * FROM media_item WHERE id = ?', [$item['id']]) ?? $item;
                }

                $this->refreshItem($item);
                $updated++;

                // Nur wenn dieser Auftrag eine Auswahl mitbringt — ein
                // planmaessiger Lauf darf die Ueberwachung nicht anfassen.
                if (isset($body['ueberwache']) && is_array($body['ueberwache'])) {
                    $this->ueberwachungSetzen((int) $item['id'], $body['ueberwache']);
                }
            } catch (\Throwable $error) {
                $failed++;
                $this->logger->warn(sprintf('%s: %s', $item['title'], $error->getMessage()));

                if ($this->auswahlFolgt) {
                    $this->auswahlSpaeter($body, (string) $item['title'], $error);
                }
            }

            // TMDB verträgt rund 50 Anfragen je Sekunde. Eine Serie kostet je
            // Staffel eine Anfrage, deshalb hier bewusst eine kurze Pause.
            usleep(120_000);
        }

        // Wie viele haben am Ende eine Besetzung? Ohne diese Zahl sieht ein
        // erfolgreicher Lauf genauso aus wie einer, der nichts geholt hat.
        $mitBesetzung = (int) $this->database->scalar(
            "SELECT COUNT(*) FROM media_item WHERE people IS NOT NULL AND people <> '[]'"
        );

        $summary = sprintf(
            '%d zugeordnet, %d aufgefrischt, %d ohne Treffer, %d mit Besetzung',
            $matched,
            $updated,
            $failed,
            $mitBesetzung
        );

        $progress->report(100, $summary);
        $this->logger->info("Metadatenabgleich beendet: $summary");
    }

    /**
     * @param array<string, mixed> $body
     * @return list<array<string, mixed>>
     */
    private function itemsToProcess(array $body): array
    {
        if (isset($body['item_id'])) {
            $item = $this->database->one('SELECT * FROM media_item WHERE id = ?', [(int) $body['item_id']]);

            return $item === null ? [] : [$item];
        }

        // Nach einer Standerhoehung muss einmalig der ganze Bestand durch.
        // Mit der gewoehnlichen Grenze von zweihundert je Lauf und zwoelf
        // Stunden Takt braeuchte eine Bibliothek mit dreitausend Titeln dafuer
        // ueber eine Woche — und bis dahin fehlt ueberall das neue Feld.
        $rueckstand = (int) $this->database->scalar(
            'SELECT COUNT(*) FROM media_item WHERE metadata_version < ?',
            [self::STAND]
        );

        $grenze = $rueckstand > 0 ? self::NACHZUG_GRENZE : self::GRENZE;

        if ($rueckstand > self::GRENZE) {
            $this->logger->info(sprintf(
                '%d Einträge liegen hinter dem aktuellen Metadatenstand; dieser Lauf nimmt bis zu %d.',
                $rueckstand,
                $grenze
            ));
        }

        // Nie abgeglichene zuerst, danach die ältesten — und alles, dessen
        // Stand hinter dem zurueckliegt, was heute gelesen wird.
        return $this->database->all(
            'SELECT * FROM media_item
              WHERE last_info_sync IS NULL
                 OR last_info_sync < DATE_SUB(NOW(), INTERVAL ? HOUR)
                 OR metadata_version < ?
           ORDER BY metadata_version ASC, last_info_sync IS NULL DESC, last_info_sync ASC
              LIMIT ' . $grenze,
            [self::MAX_AGE_HOURS, self::STAND]
        );
    }

    /**
     * Sucht den passenden Eintrag bei der Quelle zu einem Titel aus dem Ordnernamen.
     *
     * @param array<string, mixed> $item
     */
    private function matchItem(array $item): bool
    {
        $type  = MediaType::from((string) $item['media_type']);
        $title = (string) $item['title'];
        $year  = $item['year'] === null ? null : (int) $item['year'];

        // Erste Quelle, dann Rueckfall. Der Fall, fuer den das gebaut ist:
        // Plex kennt, was in der eigenen Bibliothek steht, und sonst nichts —
        // ein gerade erst entdeckter Titel ist dort naturgemaess nicht zu
        // finden. Gewechselt wird nur, wenn die erste Quelle keinen sicheren
        // Treffer hatte, nicht schon bei der ersten leeren Antwort.
        $hits    = [];
        $weg     = '';

        // Bringt der Eintrag eine Kennung mit, steht der Titel fest. Sie kommt
        // vom Indexer, wenn er unter «Entdecken» aufgenommen wurde.
        [$best, $benutzt] = $this->perKennung($item, $type);

        if ($best !== null) {
            $weg = ' über die Kennung vom Indexer';
        }

        foreach ($best === null ? $this->quellen->ketteFuer($type) : [] as $schluessel) {
            $quelle = $this->quellen->nach($schluessel);
            $runde  = $quelle->search($title, $year, $type);

            if ($runde === [] && $year !== null) {
                // Ohne Jahr noch einmal versuchen: Ordner tragen gern das
                // Erscheinungsjahr der Veröffentlichung, die Quelle das der
                // Premiere.
                $runde = $quelle->search($title, null, $type);
            }

            [$treffer, $weg] = $this->waehle($runde, $item['clean_title'], $title, $year);

            // Titel aus Releasenamen: «Selbst ist der Koch - The Recipe»,
            // «Ploetzlich Professor». Erst wenn die gewoehnliche Suche nichts
            // Sicheres bringt, wird weiter gefragt — mit den Teilen einzeln und
            // ohne die Umschrift der Umlaute, die TMDB nicht kennt.
            if ($treffer === null) {
                $runde = [...$runde, ...$this->weitereRunden($quelle, $title, $year, $type)];
                [$treffer, $weg] = $this->waehle($runde, $item['clean_title'], $title, $year);
            }

            if ($treffer !== null) {
                $best    = $treffer;
                $benutzt = $schluessel;
                $hits    = $runde;
                break;
            }

            // Was die erste Quelle zur Auswahl stellte, bleibt fuer die
            // Meldung erhalten, falls auch der Rueckfall nichts bringt.
            if ($hits === []) {
                $hits = $runde;
            }
        }

        if ($best === null) {
            // Nennen, was zur Auswahl stand. "Kein sicherer Treffer" allein
            // sagt nicht, ob gar nichts kam oder ob der Titel nur anders
            // geschrieben ist — und genau das entscheidet, was zu tun waere.
            $gesehen = array_map(
                static fn (SearchHit $t): string => $t->title . ($t->year !== null ? " ({$t->year})" : ''),
                array_slice($hits, 0, 3)
            );

            $this->logger->warn(sprintf(
                'Kein sicherer Treffer für %s%s, bleibt ohne Metadaten. %s',
                $title,
                $year !== null ? " ($year)" : '',
                $hits === []
                    ? sprintf('%s lieferte überhaupt nichts.',
                        implode(' und ', array_map('strtoupper', $this->quellen->ketteFuer($type))))
                    : sprintf(
                        'Zur Auswahl standen: %s%s. Der Titel muss genau übereinstimmen; '
                        . 'weicht er ab, ordne den Eintrag von Hand zu.',
                        implode(', ', $gesehen),
                        count($hits) > 3 ? ' und weitere' : ''
                    )
            ));

            return false;
        }

        // Liegt der Titel schon unter dieser Nummer im Bestand? Auf
        // (media_type, tmdb_id) liegt ein eindeutiger Schluessel; ohne diese
        // Pruefung endet der Abgleich mit «Duplicate entry 'movie-693134' for
        // key 'uq_item_tmdb'» im Protokoll, und damit kann niemand etwas
        // anfangen. Der Fall ist alltaeglich: ein Titel wird ueber Anfragen
        // aufgenommen, den der Ordner-Scan laengst eingelesen hat.
        if ($best->tmdbId !== null) {
            $schon = $this->database->one(
                'SELECT id, title FROM media_item WHERE media_type = ? AND tmdb_id = ? AND id <> ?',
                [$type->value, $best->tmdbId, (int) $item['id']]
            );

            if ($schon !== null) {
                $this->logger->warn(sprintf(
                    '%s meint denselben Titel wie «%s» (Eintrag %d) und bleibt deshalb ohne '
                    . 'Zuordnung. Einen der beiden löschen — vermutlich diesen hier.',
                    $title,
                    (string) $schon['title'],
                    (int) $schon['id']
                ));

                return false;
            }
        }

        $this->database->update('media_item', [
            'metadata_source' => $best->quelle,
            'metadata_id'     => $best->providerId,
            // Querverweise mitschreiben, soweit die Quelle sie kennt: der
            // Indexer sucht damit gezielter.
            'tmdb_id'         => $best->tmdbId,
            'imdb_id'         => $best->imdbId ?? Kennung::imdb($item['imdb_id'] ?? null),
        ], 'id = ?', [$item['id']]);

        // Die Quelle mitnennen, nicht fest TMDB: sie ist seit langem waehlbar,
        // und "TMDB 0" im Protokoll fuehrt beim Suchen in die Irre.
        $this->logger->info(sprintf(
            '%s zugeordnet%s%s: %s %s, %s%s',
            $title,
            $benutzt !== null && $benutzt !== $this->quellen->schluesselFuer($type)
                ? sprintf(' über den Rückfall auf %s', strtoupper($benutzt))
                : '',
            $weg,
            strtoupper($best->quelle),
            $best->providerId,
            $best->title,
            $best->year !== null ? " ({$best->year})" : ''
        ));

        return true;
    }

    /**
     * Die Stufen der Titelzuordnung, von streng nach weniger streng.
     *
     * @param list<SearchHit> $hits
     * @return array{0: ?SearchHit, 1: string}
     */
    private function waehle(array $hits, string $cleanTitle, string $title, ?int $year): array
    {
        if (($treffer = $this->pickBestHit($hits, $cleanTitle, $year)) !== null) {
            return [$treffer, ''];
        }

        if (($treffer = $this->pickNachTeilen($hits, $title, $year)) !== null) {
            return [$treffer, ' über Titel und Originaltitel'];
        }

        if (($treffer = $this->pickOhneNummer($hits, $cleanTitle, $year)) !== null) {
            return [$treffer, ' über den Titel ohne Folgennummer'];
        }

        return [null, ''];
    }

    /**
     * Zuordnung ueber eine Kennung, die der Eintrag schon mitbringt.
     *
     * Ein Eintrag aus «Entdecken» traegt die TMDB-, IMDb- oder TVDB-Kennung,
     * die der Indexer zum Release nennt. Damit ist der Titel klar, auch wenn
     * der Name aus dem Release nicht der Katalogtitel ist. Geprueft wird
     * trotzdem: weicht das Jahr um mehr als eins ab, gilt der Querverweis als
     * falsch, und es bleibt bei der Suche ueber den Namen.
     *
     * @param array<string, mixed> $item
     * @return array{0: ?SearchHit, 1: ?string}
     */
    private function perKennung(array $item, MediaType $type): array
    {
        $tmdb = Kennung::nummer($item['tmdb_id'] ?? null);
        $imdb = Kennung::imdb($item['imdb_id'] ?? null);
        $tvdb = Kennung::nummer($item['tvdb_id'] ?? null);

        if ($tmdb === null && $imdb === null && $tvdb === null) {
            return [null, null];
        }

        $jahr = $item['year'] === null ? null : (int) $item['year'];

        foreach ($this->quellen->ketteFuer($type) as $schluessel) {
            if (!$this->quellen->eingerichtet($schluessel)) {
                continue;
            }

            $quelle = $this->quellen->nach($schluessel);

            try {
                $nummer = match (true) {
                    $quelle instanceof TmdbClient => $tmdb
                        ?? ($imdb !== null ? $quelle->nummerZu('imdb', $imdb, $type) : null)
                        ?? ($tvdb !== null && $type === MediaType::Series
                            ? $quelle->nummerZu('tvdb', (string) $tvdb, $type) : null),
                    // OMDb fuehrt Titel unter ihrer IMDb-Kennung.
                    $schluessel === 'omdb' => $imdb,
                    default => null,
                };

                if ($nummer === null) {
                    continue;
                }

                $meta = $type === MediaType::Series
                    ? $quelle->series((string) $nummer)
                    : $quelle->movie((string) $nummer);
            } catch (\Throwable $problem) {
                $this->logger->debug(sprintf('%s: Kennung nicht auflösbar: %s', $item['title'], $problem->getMessage()));
                continue;
            }

            if ($jahr !== null && $meta->year !== null && abs($meta->year - $jahr) > 1) {
                $this->logger->warn(sprintf(
                    '%s (%d): Die Kennung vom Indexer führt zu «%s» (%d). Das passt nicht zusammen; '
                    . 'zugeordnet wird über den Titel.',
                    $item['title'],
                    $jahr,
                    $meta->title,
                    $meta->year
                ));

                return [null, null];
            }

            return [new SearchHit(
                mediaType:     $type,
                providerId:    $meta->providerId,
                quelle:        $meta->quelle,
                title:         $meta->title,
                year:          $meta->year,
                overview:      $meta->overview,
                posterPath:    null,
                tmdbId:        $meta->tmdbId ?? $tmdb,
                imdbId:        $meta->imdbId ?? $imdb,
            ), $schluessel];
        }

        return [null, null];
    }

    /**
     * Weitere Suchanfragen fuer einen Titel, der aus einem Releasenamen stammt.
     *
     * Deutsche Releases tragen gern beide Titel, «Der Wolkenfischer - Cloudburst»,
     * und schreiben Umlaute um: «Ploetzlich Professor». TMDB findet zu der
     * Umschrift gar nichts, wohl aber zu «Plotzlich», weil die Suche Akzente
     * ignoriert. Die Treffer werden danach genauso streng geprueft wie sonst.
     *
     * @return list<SearchHit>
     */
    private function weitereRunden(MetadataProvider $quelle, string $title, ?int $year, MediaType $type): array
    {
        $anfragen = [];
        $teile    = preg_split('/\s+[-–—]\s+/u', trim($title)) ?: [];

        if (count($teile) === 2) {
            $anfragen = $teile;
        }

        $gefaltet = strtr($title, ['ae' => 'a', 'oe' => 'o', 'ue' => 'u', 'Ae' => 'A', 'Oe' => 'O', 'Ue' => 'U']);

        if ($gefaltet !== $title) {
            $anfragen[] = $gefaltet;
        }

        $hits = [];

        foreach (array_unique(array_map('trim', $anfragen)) as $anfrage) {
            if ($anfrage === '' || $anfrage === $title) {
                continue;
            }

            $runde = $quelle->search($anfrage, $year, $type);

            if ($runde === [] && $year !== null) {
                $runde = $quelle->search($anfrage, null, $type);
            }

            array_push($hits, ...$runde);
        }

        return $hits;
    }

    /**
     * «Deutscher Titel - Originaltitel», wie ihn deutsche Releases tragen.
     *
     * Angenommen wird ein Treffer nur, wenn BEIDE Teile passen: der eine zum
     * Titel, der andere zum Originaltitel. Ein einzelner Teil genuegt nicht,
     * er allein meint oft zu vieles.
     *
     * @param list<SearchHit> $hits
     */
    private function pickNachTeilen(array $hits, string $title, ?int $year): ?SearchHit
    {
        $teile = preg_split('/\s+[-–—]\s+/u', trim($title)) ?: [];

        if (count($teile) !== 2) {
            return null;
        }

        $a = $this->parser->normaliseForMatching($teile[0]);
        $b = $this->parser->normaliseForMatching($teile[1]);

        if ($a === '' || $b === '' || $a === $b) {
            return null;
        }

        foreach ($hits as $hit) {
            $namen = array_map(
                fn (string $name): string => $this->parser->normaliseForMatching($name),
                array_filter([$hit->title, (string) $hit->originalTitle])
            );

            if (!in_array($a, $namen, true) || !in_array($b, $namen, true)) {
                continue;
            }

            if ($year === null || ($hit->year !== null && abs($hit->year - $year) <= 1)) {
                return $hit;
            }
        }

        return null;
    }

    /**
     * Der Releasename laesst die Nummer weg: «Professorentausch Wieder
     * vertauscht» meint «Professorentausch 2 - Wieder vertauscht».
     *
     * Streng gefasst: nur ohne Ziffern im eigenen Titel, nur bei genau
     * gleichem Jahr, und nur, wenn genau ein Treffer so passt.
     *
     * @param list<SearchHit> $hits
     */
    private function pickOhneNummer(array $hits, string $cleanTitle, ?int $year): ?SearchHit
    {
        if ($year === null || strlen($cleanTitle) < 6 || preg_match('/\d/', $cleanTitle) === 1) {
            return null;
        }

        $passend = [];

        foreach ($hits as $hit) {
            if ($hit->year !== $year) {
                continue;
            }

            foreach (array_filter([$hit->title, (string) $hit->originalTitle]) as $name) {
                $sauber = $this->parser->normaliseForMatching($name);

                if (preg_match('/\d/', $sauber) === 1 && preg_replace('/\d+/', '', $sauber) === $cleanTitle) {
                    $passend[$hit->quelle . ':' . $hit->providerId] = $hit;
                    break;
                }
            }
        }

        return count($passend) === 1 ? array_values($passend)[0] : null;
    }

    /**
     * Wählt aus den Suchtreffern den passenden aus.
     *
     * Der Titelvergleich läuft über dieselbe Normalform wie im Parser, damit
     * "WALL·E" und "Wall E" als derselbe Film gelten. Ein Treffer wird nur
     * angenommen, wenn der Titel übereinstimmt; ein bloß ähnlicher Treffer aus
     * der Popularitätsliste wäre schlimmer als gar keiner, weil er sich später
     * nur schwer wieder korrigieren lässt.
     *
     * @param list<SearchHit> $hits
     */
    private function pickBestHit(array $hits, string $cleanTitle, ?int $year): ?SearchHit
    {
        $exact = [];

        foreach ($hits as $hit) {
            $candidates = array_filter([$hit->title, $hit->originalTitle]);

            foreach ($candidates as $candidate) {
                if ($this->parser->normaliseForMatching($candidate) === $cleanTitle) {
                    $exact[] = $hit;
                    break;
                }
            }
        }

        if ($exact === []) {
            return null;
        }

        if ($year === null) {
            return $exact[0];
        }

        foreach ($exact as $hit) {
            if ($hit->year === $year) {
                return $hit;
            }
        }

        // Ein Jahr Abweichung kommt bei Jahreswechseln und
        // Festivalveröffentlichungen regelmäßig vor.
        foreach ($exact as $hit) {
            if ($hit->year !== null && abs($hit->year - $year) <= 1) {
                return $hit;
            }
        }

        return null;
    }

    /**
     * Serien aus Plex kennen nur die Folgen, die schon da sind. Fehlende Folgen
     * legt Plex nie an, also konnte Foyer sie weder zeigen noch suchen: die
     * Staffelauswahl lieferte die Staffeln von TMDB, aber «Aufnehmen» fand
     * keine Folgen, die es haette ueberwachen koennen, und es geschah nichts.
     *
     * Ist fuer Serien TMDB oder TVDB als erste Quelle eingestellt und die
     * Nummer dort bekannt, wechselt der Eintrag dorthin. Vorhandene Folgen und
     * Dateien bleiben: sie werden ueber Staffel- und Folgennummer zugeordnet.
     *
     * @param array<string, mixed> $item
     * @return array{0: string, 1: string}
     */
    private function serieAusPlexHolen(array $item, MediaType $type, string $eigene, string $kennung): array
    {
        if ($type !== MediaType::Series || $eigene !== 'plex') {
            return [$eigene, $kennung];
        }

        $erste  = $this->quellen->schluesselFuer($type);
        $nummer = (int) ($item[$erste . '_id'] ?? 0);

        if (!in_array($erste, ['tmdb', 'tvdb'], true) || $nummer <= 0 || !$this->quellen->eingerichtet($erste)) {
            return [$eigene, $kennung];
        }

        $this->database->update(
            'media_item',
            ['metadata_source' => $erste, 'metadata_id' => (string) $nummer],
            'id = ?',
            [(int) $item['id']]
        );
        $this->logger->info(sprintf(
            '%s: Metadaten jetzt von %s statt Plex. Plex kennt nur vorhandene Folgen; fehlende ließen sich so weder zeigen noch suchen.',
            (string) $item['title'],
            strtoupper($erste)
        ));

        $this->ausPlexUmgezogen = true;

        return [$erste, (string) $nummer];
    }

    /**
     * Wurde der Eintrag in diesem Durchgang aus Plex geholt? Dann kommen die
     * bisher unbekannten Folgen als nicht gewollt herein: sonst suchte Foyer
     * nach dem Umzug auf einen Schlag alles, was fehlt, samt Extras. Was davon
     * gewuenscht ist, waehlt man ueber «Staffeln».
     */
    private bool $ausPlexUmgezogen = false;

    /**
     * Bringt der Auftrag eine Staffelauswahl mit? Dann kommen neue Folgen
     * zunaechst ungewollt herein, und ueberwachungSetzen schaltet danach die
     * gewaehlten ein.
     *
     * Bis 0.8.12 entstanden sie ueberwacht, und die Auswahl schaltete die
     * uebrigen erst hinterher ab. Scheiterte der Auftrag dazwischen (TMDB
     * drosselt, eine Staffel laesst sich nicht abrufen), blieb alles
     * ueberwacht, und der naechste planmaessige Suchlauf holte die ganze
     * Serie samt Extras.
     */
    private bool $auswahlFolgt = false;

    /**
     * Die Abstaende, in denen ein Auftrag mit Staffelauswahl nach einem
     * Fehlschlag wiederholt wird, in Minuten. Bis 0.8.12 waren es sechsmal
     * zehn Minuten: wer eine Serie aufnahm, waehrend TMDB kurz hakte, wartete
     * zehn Minuten auf die Folgenliste, auch wenn TMDB nach Sekunden wieder
     * antwortete. Jetzt zuerst nach einer Minute, dann in wachsendem Abstand,
     * zusammen gut eine Stunde.
     */
    private const AUSWAHL_ABSTAENDE = [1, 2, 5, 10, 20, 30];

    private function refreshItem(array $item): void
    {
        $type    = MediaType::from((string) $item['media_type']);
        $kennung = (string) $item['metadata_id'];

        // Die Quelle, mit der dieser Eintrag zugeordnet wurde — nicht die, die
        // gerade als erste eingestellt ist. Die Kennung gehoert zu genau einer
        // Quelle: ein Plex-ratingKey an TMDB geschickt ergibt «kennt den
        // Eintrag nicht», und der Eintrag bleibt fuer immer unaufgefrischt.
        //
        // Das faellt erst auf, wenn jemand die Erstquelle wechselt oder einen
        // Rueckfall einrichtet — vorher stimmten beide zufaellig ueberein.
        $eigene = (string) ($item['metadata_source'] ?? '');
        $this->ausPlexUmgezogen = false;
        [$eigene, $kennung] = $this->serieAusPlexHolen($item, $type, $eigene, $kennung);
        $quelle = $eigene !== '' && $this->quellen->eingerichtet($eigene)
            ? $this->quellen->nach($eigene)
            : $this->quellen->fuer($type);

        $meta = $type === MediaType::Movie
            ? $quelle->movie($kennung)
            : $quelle->series($kennung);

        // Auf debug, nicht auf info: das laeuft fuer jeden Eintrag und wuerde
        // sonst das Protokoll fuellen. Drei Tage Aufbewahrung reichen, um nach
        // einem Update nachzusehen, was eine Quelle tatsaechlich hergibt —
        // und genau das war zuletzt die Frage, die niemand beantworten konnte.
        $this->logger->debug(sprintf(
            '%s über %s (%s): %d Darsteller, %d Mannschaft, %d Bewertungen, Bilder %s',
            (string) $item['title'],
            strtoupper($eigene !== '' ? $eigene : $this->quellen->schluesselFuer($type)),
            $kennung,
            count($meta->people['cast'] ?? []),
            count($meta->people['crew'] ?? []),
            count($meta->ratings),
            $meta->images === [] ? 'keine' : implode('/', array_keys($meta->images))
        ));

        $this->writeItem((int) $item['id'], $meta, $this->imdbWertung($meta, $item));
        $this->keepScannedTitle((int) $item['id'], (string) $item['title'], (string) $item['clean_title'], $meta);
        $this->writeAliases((int) $item['id'], $meta);

        if ($type === MediaType::Series) {
            $this->writeSeasons((int) $item['id'], $quelle, $kennung);
        } else {
            $this->filmterminNachtragen((int) $item['id'], $meta->releaseDate);
        }
    }

    /**
     * Versucht einen Auftrag mit Staffelauswahl spaeter noch einmal.
     *
     * Ohne das ging die Auswahl bei jedem Fehlschlag verloren: der Auftrag
     * galt als erledigt («1 ohne Treffer»), und gewaehlt war nichts.
     *
     * @param array<string, mixed> $body
     */
    private function auswahlSpaeter(array $body, string $titel, \Throwable $fehler): void
    {
        // Kennt die Quelle den Eintrag nicht, aendert Warten daran nichts.
        if ($fehler instanceof \App\Metadata\EintragUnbekannt) {
            $this->logger->error(sprintf(
                '«%s»: Die Metadatenquelle kennt diesen Eintrag nicht, die Staffelauswahl lässt sich '
                . 'nicht übernehmen. Unter «Zuordnen» die richtige Kennung wählen, dann «Staffeln ändern».',
                $titel
            ));

            return;
        }

        $versuch = (int) ($body['versuch'] ?? 0) + 1;

        if ($versuch > count(self::AUSWAHL_ABSTAENDE)) {
            $this->logger->error(sprintf(
                '«%s»: Die Staffelauswahl liess sich nach %d Versuchen nicht übernehmen. '
                . 'Gesucht wird nichts davon; «Staffeln ändern» setzt sie neu.',
                $titel,
                count(self::AUSWAHL_ABSTAENDE)
            ));

            return;
        }

        // Aus der Datenbank, denn mit ihrem NOW() wird verglichen.
        $ab = (string) $this->database->scalar(
            'SELECT NOW() + INTERVAL ? MINUTE',
            [self::AUSWAHL_ABSTAENDE[$versuch - 1]]
        );

        (new \App\Task\CommandQueue($this->database))
            ->spaeter('RefreshMetadata', [...$body, 'versuch' => $versuch], $ab, priority: 1);

        $this->logger->warn(sprintf(
            '«%s»: Die Staffelauswahl wird um %s erneut versucht (%d. Versuch).',
            $titel,
            substr($ab, 11, 5),
            $versuch + 1
        ));
    }

    /**
     * Gibt einem Film ohne Termin das Erscheinungsdatum der Quelle.
     *
     * Aus Antrag und Merkliste kommt ein Film ohne Datum, und ohne Datum gilt
     * er als erschienen: die Suche fragte bei jedem Lauf nach einem Film, den
     * es noch gar nicht gibt, und «In Bearbeitung» fuehrte ihn als fehlend
     * statt als kommend. Ein vorhandenes Datum bleibt, wie es ist: beim
     * Vormerken aus dem Kalender steht dort der deutsche Termin, und der ist
     * fuer die Suche der richtige.
     */
    private function filmterminNachtragen(int $itemId, ?string $datum): void
    {
        if ($datum === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $datum) !== 1) {
            return;
        }

        $this->database->execute(
            'UPDATE media_unit SET air_date = ?
              WHERE item_id = ? AND group_id IS NULL AND air_date IS NULL',
            [$datum, $itemId]
        );
    }

    /**
     * Setzt die Ueberwachung auf genau die gewaehlten Folgen.
     *
     * Laeuft erst nach writeSeasons: vorher gibt es die Einheiten nicht, die
     * ueberwacht werden sollen. Deshalb reist die Auswahl mit dem Auftrag mit,
     * statt dass die Anfrage auf den Metadatenabruf wartet — bei einer Serie
     * mit zehn Staffeln waeren das zehn Abrufe in einer Web-Anfrage.
     *
     * Vorhandene Folgen bleiben unangetastet: wer sie schon hat, will sie
     * nicht durch eine Auswahl verlieren, die sie nicht kannte.
     *
     * @param list<string> $auswahl Eintraege der Form «Staffel:Folge»
     */
    private function ueberwachungSetzen(int $itemId, array $auswahl): void
    {
        $gewuenscht = array_fill_keys($auswahl, true);
        $an         = 0;
        $aus        = 0;

        // Ganze Staffeln: «3:*», und «neueste:*» fuer die juengste Staffel mit
        // gesendeten Folgen. So waehlt die Plex-Merkliste, die vor dem Abgleich
        // keine einzelnen Folgen kennen kann.
        $ganzeStaffeln = [];

        foreach ($auswahl as $schluessel) {
            if (preg_match('/^(\d{1,4}):\*$/', (string) $schluessel, $treffer) === 1) {
                $ganzeStaffeln[(int) $treffer[1]] = true;
            }
        }

        if (in_array('neueste:*', $auswahl, true) && ($neueste = $this->neuesteStaffel($itemId)) !== null) {
            $ganzeStaffeln[$neueste] = true;
        }

        foreach ($this->database->all(
            'SELECT u.id, u.number AS folge, g.number AS staffel,
                    (SELECT COUNT(*) FROM unit_file uf WHERE uf.unit_id = u.id) AS hat_datei
               FROM media_unit u
          LEFT JOIN media_group g ON g.id = u.group_id
              WHERE u.item_id = ?',
            [$itemId]
        ) as $einheit) {
            if ((int) $einheit['hat_datei'] > 0) {
                continue;
            }

            $soll = isset($gewuenscht[$einheit['staffel'] . ':' . $einheit['folge']])
                || ($einheit['staffel'] !== null && isset($ganzeStaffeln[(int) $einheit['staffel']]));

            // Ausgewaehlt heisst auch: nicht mehr verworfen. Sonst gaebe es
            // keinen Weg zurueck — was einmal aus der Auskunft geflogen ist,
            // bliebe dort draussen, und die Staffelauswahl waere die einzige
            // Stelle, an der es noch sichtbar ist.
            $this->database->update(
                'media_unit',
                $soll ? ['monitored' => 1, 'verworfen' => 0] : ['monitored' => 0],
                'id = ?',
                [(int) $einheit['id']]
            );

            $soll ? $an++ : $aus++;
        }

        // Wer Folgen einer Staffel waehlt, will auch deren spaetere Folgen:
        // die Staffel wieder beobachten. Sonst kaeme nach einem Umzug aus
        // Plex oder nach «Staffel verwerfen» jede neue Folge als verworfen.
        if ($auswahl !== []) {
            $this->database->execute(
                "UPDATE media_group g SET g.monitored = 1
                  WHERE g.item_id = ? AND EXISTS (SELECT 1 FROM media_unit u
                        WHERE u.group_id = g.id AND u.monitored = 1)",
                [$itemId]
            );
        }

        $this->logger->info(sprintf(
            'Auswahl übernommen: %d Folgen überwacht, %d nicht.', $an, $aus
        ));

        // Jetzt darf gesucht werden — vorher waere die Suche ueber Folgen
        // gelaufen, die niemand wollte.
        if ($an > 0) {
            (new \App\Task\CommandQueue($this->database))
                ->push('SearchWanted', ['item_id' => $itemId], priority: 1);
        }
    }

    /**
     * Die juengste Staffel, von der schon etwas gesendet wurde; ohne
     * Sendetermine die hoechste. Staffel 0 (Extras) zaehlt nicht.
     */
    private function neuesteStaffel(int $itemId): ?int
    {
        $nummer = $this->database->scalar(
            'SELECT MAX(g.number) FROM media_group g
              WHERE g.item_id = ? AND g.number > 0
                AND EXISTS (SELECT 1 FROM media_unit u
                             WHERE u.group_id = g.id AND u.air_date IS NOT NULL AND u.air_date <= CURDATE())',
            [$itemId]
        ) ?? $this->database->scalar(
            'SELECT MAX(number) FROM media_group WHERE item_id = ? AND number > 0',
            [$itemId]
        );

        return $nummer === null ? null : (int) $nummer;
    }

    /**
     * Die IMDb-Bewertung, sofern sie zu holen ist.
     *
     * Weder TMDB noch Plex liefern sie: TMDB hat seine eigene, Plex nennt
     * Kritik und Publikum. OMDb kennt sie, und Foyer hat die Anbindung ohnehin
     * schon — sie wird bisher nur benutzt, wenn OMDb *die* Quelle eines
     * Eintrags ist. Hier kommt sie als Beigabe dazu.
     *
     * Ohne Schluessel oder ohne IMDb-Nummer passiert schlicht nichts. Ein
     * Fehlschlag ist kein Grund, den ganzen Abgleich scheitern zu lassen: die
     * Bewertung ist Beiwerk, der Rest des Datensatzes nicht.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function imdbWertung(ItemMetadata $meta, array $item): array
    {
        $schluessel = trim((string) ($this->config->setting('omdb_api_key') ?? ''));
        $imdbId     = $meta->imdbId ?? ($item['imdb_id'] === null ? null : (string) $item['imdb_id']);

        if ($schluessel === '' || $imdbId === null || $imdbId === '') {
            return [];
        }

        try {
            $omdb = new \App\Metadata\OmdbClient($this->httpClient(), $schluessel);
            $satz = $meta->mediaType === MediaType::Movie
                ? $omdb->movie($imdbId)
                : $omdb->series($imdbId);

            return isset($satz->ratings['imdb']) ? ['imdb' => $satz->ratings['imdb']] : [];
        } catch (\Throwable $problem) {
            $this->logger->debug(sprintf('IMDb-Bewertung für %s nicht geholt: %s',
                $meta->title, $problem->getMessage()));

            return [];
        }
    }

    /** @param array<string, mixed> $zusatz weitere Bewertungen, etwa von IMDb */
    private function writeItem(int $itemId, ItemMetadata $meta, array $zusatz = []): void
    {
        // Die Besetzung zuerst. Nach einem Paketupdate laeuft der neue Code
        // einen Augenblick, bevor das Schema nachgezogen ist; fehlt dann
        // media_person noch, scheitert der Eintrag hier, bevor er den neuen
        // Stand traegt, und kommt beim naechsten Lauf wieder dran. Andersherum
        // galte er als fertig und bliebe bis zum regulaeren Abgleich ohne
        // Besetzung.
        $this->besetzungVerzeichnen($itemId, $meta->people['cast'] ?? []);

        $this->database->update('media_item', [
            'title'             => $meta->title,
            'sort_title'        => $this->sortTitle($meta->title),
            'clean_title'       => $this->parser->normaliseForMatching($meta->title),
            'year'              => $meta->year,
            'overview'          => $meta->overview,
            'status'            => $meta->status,
            'runtime'           => $meta->runtime,
            'certification'     => $meta->certification,
            'network'           => $meta->network,
            'original_language' => $meta->originalLanguage,
            // Nur die Zugehoerigkeit, nicht die Teile: welche es sind, aendert
            // sich mit jeder Ankuendigung, und eine Kopie davon waere schon
            // morgen veraltet.
            'collection_id'     => $meta->reihe['id'] ?? null,
            'collection_name'   => $meta->reihe['name'] ?? null,
            'genres'            => $meta->genres === [] ? null : json_encode($meta->genres, JSON_UNESCAPED_UNICODE),
            'images'            => $meta->images === [] ? null : json_encode($meta->images, JSON_UNESCAPED_UNICODE),
            'ratings'           => ($alle = [...$meta->ratings, ...$zusatz]) === []
                ? null
                : json_encode($alle, JSON_UNESCAPED_UNICODE),
            'people'            => $meta->people === [] ? null : json_encode($meta->people, JSON_UNESCAPED_UNICODE),
            'last_info_sync'    => date('Y-m-d H:i:s'),
            'metadata_version'  => self::STAND,
        ], 'id = ?', [$itemId]);

        $this->kennungenNachfuehren($itemId, $meta);
    }

    /**
     * Wer mitspielt, mit TMDB-Nummer in media_person (siehe Migration 039).
     *
     * Ganz neu je Eintrag: wer aus der Besetzung herausfiel, verschwindet
     * auch hier. Ohne Nummer — Plex nennt keine — kommt niemand hinein; dann
     * fuehrt auf der Detailseite der Name zur Person.
     *
     * @param list<array<string, mixed>> $besetzung
     */
    private function besetzungVerzeichnen(int $itemId, array $besetzung): void
    {
        $this->database->execute('DELETE FROM media_person WHERE item_id = ?', [$itemId]);

        $reihenfolge = 0;
        $gesehen     = [];

        foreach ($besetzung as $person) {
            $nummer = (int) ($person['id'] ?? 0);

            // Dieselbe Person zweimal (zwei Rollen in einem Film) ist eine Zeile.
            if ($nummer <= 0 || isset($gesehen[$nummer])) {
                continue;
            }

            $gesehen[$nummer] = true;

            $this->database->execute(
                'INSERT INTO media_person (item_id, person_id, name, rolle, bild, reihenfolge) VALUES (?, ?, ?, ?, ?, ?)',
                [
                    $itemId,
                    $nummer,
                    mb_substr((string) ($person['name'] ?? ''), 0, 255),
                    ($person['rolle'] ?? null) === null ? null : mb_substr((string) $person['rolle'], 0, 512),
                    ($person['bild'] ?? null) === null ? null : mb_substr((string) $person['bild'], 0, 255),
                    min(255, $reihenfolge++),
                ]
            );
        }
    }

    /**
     * TMDB-, TVDB- und IMDb-Nummer so, wie die Quelle sie nennt.
     *
     * Die TMDB-Nummer wurde hier bis 0.8.10 nie geschrieben, nur beim ersten
     * Zuordnen. Nach «Zuordnen» von Hand blieb sie leer oder zeigte auf den
     * alten, falschen Titel: die Suche fragte den Indexer mit der falschen
     * tmdbid, und die Reihe des Films blieb unbekannt.
     *
     * Was die Quelle nicht kennt, bleibt stehen — eine Nummer, die der Indexer
     * mitgebracht hat, ist nicht falsch, nur weil Plex sie nicht fuehrt. Und
     * TMDB- wie TVDB-Nummer sind je Medientyp eindeutig: fuehrt sie schon ein
     * anderer Eintrag, wird sie nicht doppelt vergeben. Vorher brach der
     * ganze Abgleich des Eintrags dann an «Duplicate entry» ab, bei jedem Lauf.
     */
    private function kennungenNachfuehren(int $itemId, ItemMetadata $meta): void
    {
        $neu = [];

        if ($meta->imdbId !== null && $meta->imdbId !== '') {
            $neu['imdb_id'] = $meta->imdbId;
        }

        foreach (['tmdb_id' => $meta->tmdbId, 'tvdb_id' => $meta->tvdbId] as $spalte => $nummer) {
            if ($nummer === null || $nummer <= 0) {
                continue;
            }

            $belegt = $this->database->one(
                "SELECT id, title, $spalte AS nummer FROM media_item WHERE media_type = ? AND $spalte = ? AND id <> ?",
                [$meta->mediaType->value, $nummer, $itemId]
            );

            if ($belegt !== null) {
                $this->logger->warn(sprintf(
                    '%s: %s %d führt schon «%s» (Eintrag %d). Vermutlich derselbe Titel zweimal; einen davon löschen.',
                    $meta->title,
                    $spalte === 'tmdb_id' ? 'Die TMDB-Nummer' : 'Die TVDB-Nummer',
                    $nummer,
                    (string) $belegt['title'],
                    (int) $belegt['id']
                ));

                continue;
            }

            $neu[$spalte] = $nummer;
        }

        if ($neu !== []) {
            $this->database->update('media_item', $neu, 'id = ?', [$itemId]);
        }
    }

    /**
     * Bewahrt den Titel, unter dem der Ordner eingelesen wurde.
     *
     * TMDB liefert den Titel in der eingestellten Sprache. Aus dem Ordner
     * "The Harborview Promise" wird dadurch der Eintrag "Die Hafenwache",
     * und der nächste Ordner-Scan würde den Eintrag nicht wiederfinden und
     * einen zweiten anlegen. Deshalb bleibt der ursprüngliche Titel als Alias
     * stehen, über den findItem() weiterhin sucht.
     */
    private function keepScannedTitle(int $itemId, string $oldTitle, string $oldClean, ItemMetadata $meta): void
    {
        $newClean = $this->parser->normaliseForMatching($meta->title);

        if ($oldClean === '' || $oldClean === $newClean) {
            return;
        }

        $exists = $this->database->scalar(
            'SELECT id FROM media_alias WHERE item_id = ? AND clean_title = ?',
            [$itemId, $oldClean]
        );

        if ($exists !== null) {
            return;
        }

        $this->database->insert('media_alias', [
            'item_id'     => $itemId,
            'title'       => $oldTitle,
            'clean_title' => $oldClean,
            'source'      => 'scan',
        ]);

        $this->logger->debug("Ordnertitel \"$oldTitle\" als Alias behalten.");
    }

    /**
     * Alternativtitel helfen später beim Zuordnen von Releases, die unter dem
     * Originaltitel laufen, während der Ordner den deutschen trägt.
     */
    private function writeAliases(int $itemId, ItemMetadata $meta): void
    {
        $existing = $this->database->keyValue(
            'SELECT clean_title, id FROM media_alias WHERE item_id = ?',
            [$itemId]
        );

        foreach ($meta->alternativeTitles as $title) {
            $clean = $this->parser->normaliseForMatching($title);

            if ($clean === '' || isset($existing[$clean])) {
                continue;
            }

            $this->database->insert('media_alias', [
                'item_id'     => $itemId,
                'title'       => $title,
                'clean_title' => $clean,
                'source'      => 'metadata',
            ]);

            $existing[$clean] = true;
        }
    }

    /**
     * Legt Staffeln und Folgen an. Vorhandene Einheiten werden aktualisiert,
     * nicht ersetzt: an ihnen hängen bereits Dateien, und eine Neuanlage würde
     * den ganzen Bestand von seinen Dateien trennen.
     */
    private function writeSeasons(int $itemId, MetadataProvider $quelle, string $kennung): void
    {
        $created = 0;

        foreach ($quelle->seasons($kennung) as $season) {
            $groupId = $this->database->scalar(
                'SELECT id FROM media_group WHERE item_id = ? AND number = ?',
                [$itemId, $season->number]
            );

            if ($groupId === null) {
                $groupId = $this->database->insert('media_group', [
                    'item_id'   => $itemId,
                    'number'    => $season->number,
                    'title'     => $season->title,
                    // Beim Umzug aus Plex: nichts von selbst wollen, was vorher
                    // gar nicht da war. Gewaehlt wird ueber «Staffeln».
                    'monitored' => $this->ausPlexUmgezogen ? 0 : 1,
                    'images'    => $season->posterPath === null
                        ? null
                        : json_encode(['poster' => $season->posterPath], JSON_UNESCAPED_UNICODE),
                ]);
            } else {
                $groupId = (int) $groupId;
                $this->database->update('media_group', ['title' => $season->title], 'id = ?', [$groupId]);
            }

            foreach ($season->episodes as $episode) {
                $unitId = $this->database->scalar(
                    'SELECT id FROM media_unit WHERE item_id = ? AND group_id = ? AND number = ?',
                    [$itemId, $groupId, $episode->number]
                );

                $fields = [
                    'title'        => $episode->title,
                    'overview'     => $episode->overview,
                    'air_date'     => $episode->airDate,
                    'runtime'      => $episode->runtime,
                ];

                if ($unitId === null) {
                    // Eine abgeschaltete Staffel bleibt abgeschaltet. Ohne das
                    // kaeme jede spaeter dazukommende Folge als gewollt herein
                    // und stuende am naechsten Tag wieder auf der Liste —
                    // genau das, was der Nutzer abgestellt hat.
                    $staffelAus = $this->ausPlexUmgezogen || (int) $this->database->scalar(
                        'SELECT monitored FROM media_group WHERE id = ?', [$groupId]
                    ) === 0;

                    $this->database->insert('media_unit', [
                        'item_id'   => $itemId,
                        'group_id'  => $groupId,
                        'number'    => $episode->number,
                        // Noch nicht ausgestrahlte Folgen bleiben überwacht,
                        // damit sie später automatisch gesucht werden. Mit
                        // Staffelauswahl entscheidet die (siehe $auswahlFolgt).
                        'monitored' => $staffelAus || $this->auswahlFolgt ? 0 : 1,
                        'verworfen' => $staffelAus ? 1 : 0,
                        ...$fields,
                    ]);
                    $created++;
                } else {
                    $this->database->update('media_unit', $fields, 'id = ?', [(int) $unitId]);
                }
            }
        }

        if ($created > 0) {
            $this->logger->debug("$created neue Folgen angelegt.");
        }
    }

    /**
     * Ausgelagert, damit Tests einen Ersatz einsetzen koennen. Ohne das waere
     * die Aufgabe nur mit echtem Schluessel und Internetzugang pruefbar.
     */
    protected function httpClient(): HttpClientInterface
    {
        return new HttpClient();
    }

    private function sortTitle(string $title): string
    {
        $sort = mb_strtolower($title, 'UTF-8');

        return preg_replace('/^(?:a|an|the|der|die|das|le|la|les|el|il)\s+/u', '', $sort) ?? $sort;
    }
}
