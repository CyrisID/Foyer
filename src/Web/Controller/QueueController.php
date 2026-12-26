<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\HttpClient;
use App\Domain\MediaType;
use App\Metadata\MetadataFactory;
use App\Domain\QualityProfile;
use App\Web\Pager;

/**
 * Zulauf: Warteschlange, Verlauf, Anträge und die Suche beim Indexer.
 *
 * Die Antragsverwaltung ist bewusst schlicht: wer antragen darf, sucht und
 * stellt einen Antrag; wer freigeben darf, nimmt unmittelbar auf. Alles
 * Weitere erledigen die Hintergrundaufgaben.
 */
final class QueueController extends AbstractController
{
    public function queue(): string
    {
        // Warteschlange und Verlauf nur fuer Verwalter, wie «In Bearbeitung»:
        // dort stehen Releasenamen und Entpack-Kennwoerter. Die Navigation
        // zeigte beide Seiten Antragstellern nie, erreichbar waren sie trotzdem.
        $this->requireRole('manager');

        return $this->render('queue.twig', [
            'nav'   => 'queue',
            'items' => $this->mitKennwortfrage($this->database->all(
                "SELECT q.*, i.title AS item_title, i.media_type, qd.title AS quality,
                        c.name AS client,
                        (SELECT GROUP_CONCAT(CONCAT('S', LPAD(g.number, 2, '0'), 'E', LPAD(u.number, 2, '0'))
                                ORDER BY u.number SEPARATOR ' ')
                           FROM queue_unit qu
                           JOIN media_unit u ON u.id = qu.unit_id
                      LEFT JOIN media_group g ON g.id = u.group_id
                          WHERE qu.queue_id = q.id) AS episodes
                   FROM queue_item q
              LEFT JOIN media_item i ON i.id = q.item_id
              LEFT JOIN quality_definition qd ON qd.quality_id = q.quality_id
              LEFT JOIN download_client c ON c.id = q.download_client_id
                  WHERE q.status <> 'imported'
               ORDER BY FIELD(q.status, 'downloading', 'queued', 'paused', 'warning', 'failed'), q.added_at DESC"
            )),
            // Steht der Client still, gehoert das ganz oben hin und nicht ins
            // Protokoll: hier sieht man ja gerade nach, warum nichts vorangeht.
            'stillstand' => $this->stillstand(),
            // Wie viele Quittungen herumliegen. Die Wartung raeumt sie nach
            // zwei Tagen weg; wer eine leere Liste will, bekommt sie sofort.
            'gescheiterte' => (int) $this->database->scalar(
                "SELECT COUNT(*) FROM queue_item WHERE status = 'failed'"
            ),
        ]);
    }

    /**
     * Was der Download-Client gerade macht — oder eben nicht.
     *
     * @return array{grund: string, name: string}|null
     */
    private function stillstand(): ?array
    {
        $zeile = $this->database->one(
            'SELECT id, name FROM download_client WHERE enabled = 1 ORDER BY priority, id LIMIT 1'
        );

        if ($zeile === null) {
            return null;
        }

        // Seit 0.8.30 ohne eigene Nachfrage beim Client: bis dahin wartete die
        // Seite bei jedem Aufruf auf seine Antwort, im schlechtesten Fall fuenf
        // Sekunden. Den Zustand merkt sich der Downloadabgleich, der ohnehin
        // regelmaessig fragt (CheckDownloadsTask::zustandMerken()).
        $zustand = json_decode((string) $this->config->setting('client_zustand_' . (int) $zeile['id'], ''), true);

        return is_array($zustand) && ($zustand['pausiert'] ?? false) === true
            ? ['grund' => (string) ($zustand['grund'] ?? ''), 'name' => (string) $zeile['name']]
            : null;
    }

    /**
     * Gehoert die Kennwortzeile zu diesem Auftrag?
     *
     * Nur wenn das Entpacken die Ursache ist. «Zu viele Artikel fehlten» und
     * «Die Reparatur ist gescheitert» enden vor dem Entpacken; ein Kennwort
     * daneben war dort immer eine falsche Faehrte.
     *
     * @param list<array<string, mixed>> $eintraege
     * @return list<array<string, mixed>>
     */
    private function mitKennwortfrage(array $eintraege): array
    {
        foreach ($eintraege as &$eintrag) {
            // Nicht bei einem Hindernis: «konnte mangels Platz nicht entpacken»
            // ist keine Frage des Kennworts.
            $status = (string) ($eintrag['status'] ?? '');
            $wartet = $status === 'warning' && ($eintrag['hindernis'] ?? null) !== null;
            $eintrag['kennwort_frage'] = in_array($status, ['warning', 'failed'], true) && !$wartet
                && ($eintrag['password_source'] ?? null) !== null
                && preg_match('/entpack|unpack|passwor|kennwort/i', (string) ($eintrag['status_message'] ?? '')) === 1;
        }
        unset($eintrag);

        return $eintraege;
    }

    /**
     * Raeumt erledigte Auftraege weg — ausgewaehlte oder alle abgeschlossenen.
     *
     * Sie sind Quittungen: das Release ist gesperrt, der Ersatz wird gesucht,
     * der Verlauf hat alles festgehalten. Sie einzeln wegzuklicken ist Arbeit
     * ohne Ertrag, und wer eine leere Liste sehen will, soll sie sofort
     * bekommen.
     *
     * Ohne «ids» faellt alles weg, bei dem nichts mehr passiert: «failed» und
     * ein Hinweis ohne Ursache. Ein Hinweis mit Hindernis bleibt: dort liegt
     * ein fertiger Download und wartet auf Platz, einen Zielordner oder eine
     * Einstellung, und er laeuft von selbst an, sobald das behoben ist.
     *
     * Mit «ids» genau diese, und auch nur die erledigten oder wartenden: ein
     * laufender Download soll nicht versehentlich mit weggeklickt werden.
     */
    public function gescheiterteEntfernen(): string
    {
        $this->darfAendern('manager');

        $erledigt = "status IN ('failed', 'warning')";
        $alleErledigten = "(status = 'failed' OR (status = 'warning' AND hindernis IS NULL))";
        // Roh lesen: param() macht aus einer Liste «Array». Dann blieb keine
        // gueltige Kennung uebrig, und der Aufruf raeumte ALLE gescheiterten
        // Auftraege statt der ausgewaehlten.
        $roh = $_GET['ids'] ?? $_POST['ids'] ?? null;
        $ids = array_values(array_filter(
            array_map(
                static fn (mixed $wert): int => is_scalar($wert) ? (int) $wert : 0,
                is_array($roh) ? $roh : explode(',', (string) $roh)
            ),
            static fn (int $id): bool => $id > 0
        ));

        // Wer eine Auswahl schickt, meint genau die.
        if ($ids === [] && $roh !== null && $roh !== '' && $roh !== []) {
            return $this->json(['error' => 'Die Auswahl enthielt keinen gültigen Auftrag.'], 422);
        }

        if ($ids !== []) {
            $platzhalter = implode(',', array_fill(0, count($ids), '?'));
            $anzahl = (int) $this->database->scalar(
                "SELECT COUNT(*) FROM queue_item WHERE id IN ($platzhalter) AND $erledigt", $ids
            );
            $this->database->execute(
                "DELETE FROM queue_item WHERE id IN ($platzhalter) AND $erledigt", $ids
            );

            return $this->json(['status' => 'entfernt', 'anzahl' => $anzahl,
                'uebergangen' => count($ids) - $anzahl]);
        }

        $anzahl = (int) $this->database->scalar("SELECT COUNT(*) FROM queue_item WHERE $alleErledigten");
        $this->database->execute("DELETE FROM queue_item WHERE $alleErledigten");

        return $this->json(['status' => 'entfernt', 'anzahl' => $anzahl, 'uebergangen' => 0]);
    }

    /**
     * Einen pausierten Download-Client wieder anwerfen.
     *
     * Bewusst von Hand und nicht selbsttaetig: wer NZBGet anhaelt, tut das
     * meist mit Absicht — waehrend einer Sicherung, beim Aufraeumen der Platte.
     * Foyer sagt, dass es steht, und ueberlaesst die Entscheidung dem, der es
     * angehalten hat.
     */
    public function clientFortsetzen(): string
    {
        $this->darfAendern('manager');

        $zeile = $this->database->one(
            'SELECT * FROM download_client WHERE enabled = 1 ORDER BY priority, id LIMIT 1'
        );

        if ($zeile === null) {
            return $this->json(['error' => 'Kein Download-Client eingerichtet.'], 422);
        }

        try {
            (new \App\Download\DownloadClientFactory(new \App\Core\HttpClient()))
                ->create($zeile)
                ->fortsetzen();
        } catch (\Throwable $fehler) {
            return $this->json(['error' => $fehler->getMessage()], 502);
        }

        \App\Task\Handler\CheckDownloadsTask::zustandSpeichern($this->config, (int) $zeile['id'], false, null);

        (new \App\Core\Logger($this->database, 'warteschlange', false))
            ->info(sprintf('%s von Hand fortgesetzt.', $zeile['name']));

        return $this->json(['status' => 'läuft wieder']);
    }

    public function history(): string
    {
        $this->requireRole('manager');

        $event = $this->param('typ');
        $where = $event === '' ? '1 = 1' : 'h.event_type = ?';
        $args  = $event === '' ? [] : [$event];

        $pager = new Pager(
            (int) $this->database->scalar("SELECT COUNT(*) FROM history h WHERE $where", $args),
            (int) $this->param('seite', '1'),
            100
        );

        return $this->render('history.twig', [
            'nav'    => 'history',
            'event'  => $event,
            'pager'  => $pager,
            'events' => $this->database->all(
                "SELECT h.*, i.title AS item_title, i.media_type, qd.title AS quality,
                        u.number AS episode, g.number AS season
                   FROM history h
              LEFT JOIN media_item i ON i.id = h.item_id
              LEFT JOIN media_unit u ON u.id = h.unit_id
              LEFT JOIN media_group g ON g.id = u.group_id
              LEFT JOIN quality_definition qd ON qd.quality_id = h.quality_id
                  WHERE $where
               ORDER BY h.occurred_at DESC
                  LIMIT {$pager->proSeite} OFFSET {$pager->versatz}",
                $args
            ),
        ]);
    }

    public function removeFromQueue(array $params): string
    {
        $this->darfAendern('manager');

        $id      = (int) $params['id'];
        $eintrag = $this->database->one('SELECT * FROM queue_item WHERE id = ?', [$id]);

        // Beim Client mitloeschen. Bisher verschwand nur der Eintrag in Foyer;
        // der Download lief weiter, landete in «complete» und wurde nie
        // uebernommen, weil Foyer ihn nicht mehr kannte.
        $beimClient = $eintrag !== null && $eintrag['status'] !== 'imported'
            && (new \App\Download\Abmeldung(
                $this->database,
                $this->httpClient(),
                new \App\Core\Logger($this->database, 'warteschlange', false)
            ))->loeschen($eintrag);

        $this->database->execute('DELETE FROM queue_unit WHERE queue_id = ?', [$id]);
        $this->database->execute('DELETE FROM queue_item WHERE id = ?', [$id]);

        return $this->json(['status' => 'removed', 'beim_client' => $beimClient]);
    }

    // --- Anträge -----------------------------------------------------------

    public function requests(): string
    {
        $user  = $this->auth->user();
        $mine  = !$this->auth->hasRole('manager');
        $where = $mine ? 'r.requested_by = ?' : '1 = 1';
        $args  = $mine ? [(int) $user['id']] : [];

        return $this->render('requests.twig', [
            'nav'      => 'requests',
            'mine'     => $mine,
            'requests' => array_map(
                static fn (array $antrag): array => $antrag + ['auswahl' => self::auswahlText($antrag['seasons'] ?? null)],
                $this->database->all(
                "SELECT r.*, u.display_name AS requester,
                        i.id AS library_id,
                        -- Das Poster des Eintrags, falls der Antrag selbst keins
                        -- mitbringt: Antraege aus der Plex-Merkliste haben nie
                        -- eins, und die Seite blieb dann bilderlos.
                        i.images AS item_images,
                        (SELECT COUNT(DISTINCT mu.id) FROM media_unit mu
                           JOIN unit_file uf ON uf.unit_id = mu.id
                          WHERE mu.item_id = r.item_id) AS have,
                        (SELECT COUNT(*) FROM media_unit mu WHERE mu.item_id = r.item_id) AS total
                   FROM request r
                   JOIN app_user u ON u.id = r.requested_by
              LEFT JOIN media_item i ON i.id = r.item_id
                  WHERE $where
               ORDER BY FIELD(r.status, 'pending', 'approved', 'declined'), r.requested_at DESC
                  LIMIT 200",
                $args
            )),
        ]);
    }

    /**
     * Was ein Serienantrag meint, in Worten: «Staffel 1», «die neueste
     * Staffel», «3 Folgen». Null ohne Auswahl, dann ist die ganze Serie
     * gemeint. Wer freigibt, soll das vorher sehen — bei einem Antrag aus der
     * Plex-Merkliste stand die Auswahl bisher nirgends.
     */
    private static function auswahlText(mixed $roh): ?string
    {
        $auswahl = json_decode((string) $roh, true);

        if (!is_array($auswahl) || $auswahl === []) {
            return null;
        }

        $staffeln = [];
        $folgen   = 0;

        foreach ($auswahl as $schluessel) {
            $schluessel = (string) $schluessel;

            if ($schluessel === 'neueste:*') {
                $staffeln[] = 'die neueste Staffel';
            } elseif (preg_match('/^(\d{1,4}):\*$/', $schluessel, $treffer) === 1) {
                $staffeln[] = 'Staffel ' . (int) $treffer[1];
            } else {
                $folgen++;
            }
        }

        if ($folgen > 0) {
            $staffeln[] = $folgen === 1 ? '1 Folge' : "$folgen Folgen";
        }

        return implode(', ', $staffeln);
    }

    /** Legt einen Antrag an. Wer darf, bekommt ihn sofort freigegeben. */
    public function createRequest(): string
    {
        $this->requireCsrf();

        // Den Antrag stellt jeder Angemeldete, also auch jeder Plex-Freund.
        // Was er schickt, wird deshalb geprueft, bevor es in die Tabelle geht:
        // eine unbekannte Art warf bisher einen ValueError, ein Titel ueber
        // 512 oder ein Poster ueber 255 Zeichen scheiterte im strengen Modus
        // am INSERT, beides als Fehlerseite statt als Hinweis.
        $mediaType = MediaType::tryFrom($this->param('media_type', 'movie'));

        if ($mediaType === null) {
            return $this->json(['error' => 'Unbekannte Art: nur Film oder Serie.'], 422);
        }

        [$code, $antwort] = $this->antragStellen(
            $mediaType,
            $this->param('quelle', 'omdb'),
            $this->param('id'),
            \App\Domain\Kennung::nummer($this->param('tmdb_id')),
            \App\Domain\Kennung::imdb($this->param('imdb_id')),
            \App\Domain\Kennung::nummer($this->param('tvdb_id')),
            $this->param('title', 'Ohne Titel'),
            $this->param('year'),
            $this->param('poster'),
            (string) $this->param('folgen'),
        );

        return $this->json($antwort, $code);
    }

    /**
     * Der Antrag selbst, fuer das Formular und fuer die Darstellerseite.
     *
     * @return array{0: int, 1: array<string, mixed>} HTTP-Status und Antwort
     */
    private function antragStellen(
        MediaType $mediaType,
        string $quelle,
        string $kennung,
        ?int $tmdbId,
        ?string $imdbId,
        ?int $tvdbId,
        string $titelRoh,
        string $jahrRoh,
        string $posterRoh,
        string $folgenRoh,
    ): array {
        $user  = $this->auth->user();
        $titel = mb_substr(trim($titelRoh), 0, 512);

        if ($titel === '' || $titel === 'Ohne Titel') {
            return [422, ['error' => 'Es fehlt der Titel.']];
        }

        if ($kennung !== ''
            && (!isset(\App\Metadata\MetadataFactory::uebersicht()[$quelle])
                || preg_match('/^[A-Za-z0-9:._-]{1,32}$/', $kennung) !== 1)
        ) {
            return [422, ['error' => 'Quelle oder Kennung sind ungültig.']];
        }

        // Seit Entdecken nur noch beim Indexer sucht, kommt ein Antrag ohne
        // Kennung einer Metadatenquelle: der Indexer kennt Releases, keine
        // Katalognummern. Dann bleiben Quelle und Kennung leer, und der
        // Metadatenabgleich ordnet den Titel spaeter selbst zu. Doppelte
        // Antraege erkennt in diesem Fall der Titel samt Jahr.
        $ohneKennung = $kennung === '';
        $jahr        = $jahrRoh === '' ? null : (int) $jahrRoh;
        $jahr        = $jahr !== null && $jahr >= 1870 && $jahr <= 2200 ? $jahr : null;

        $existing = $ohneKennung
            ? $this->database->one(
                'SELECT id, status FROM request
                  WHERE media_type = ? AND title = ? AND (year <=> ?)
                    AND metadata_id IS NULL AND status <> ?',
                [$mediaType->value, $titel, $jahr, 'declined']
            )
            : $this->database->one(
                'SELECT id, status FROM request
                  WHERE metadata_source = ? AND metadata_id = ? AND media_type = ? AND status <> ?',
                [$quelle, $kennung, $mediaType->value, 'declined']
            );

        // Derselbe Film unter anderem Releasenamen ist kein neuer Antrag.
        foreach (['tmdb_id' => $tmdbId, 'imdb_id' => $imdbId] as $feld => $wert) {
            if ($existing !== null || $wert === null) {
                continue;
            }

            $existing = $this->database->one(
                "SELECT id, status FROM request WHERE media_type = ? AND $feld = ? AND status <> ?",
                [$mediaType->value, $wert, 'declined']
            );
        }

        if ($existing !== null) {
            return [200, ['status' => 'exists', 'request_id' => (int) $existing['id']]];
        }

        $limit = $user['request_limit'];

        if ($limit !== null) {
            $used = (int) $this->database->scalar(
                'SELECT COUNT(*) FROM request WHERE requested_by = ? AND requested_at > DATE_SUB(NOW(), INTERVAL 30 DAY)',
                [(int) $user['id']]
            );

            if ($used >= (int) $limit) {
                return [429, ['error' => "Du hast dein Kontingent von $limit Anträgen im Monat erreicht."]];
            }
        }

        $autoApprove = (bool) $user['auto_approve'] || $this->auth->hasRole('manager');

        // Was wie «Staffel:Folge» aussieht, dazu ganze Staffeln («1:*») und
        // «neueste:*» — so waehlt die Darstellerseite, wie die Merkliste.
        $gewaehlteFolgen = array_values(array_filter(
            array_map('trim', explode(',', $folgenRoh)),
            static fn (string $k): bool => preg_match('/^(\d{1,4}:(\d{1,5}|\*)|neueste:\*)$/', $k) === 1
        ));

        // Ein Poster nur als TMDB-Pfad, so wie die Darstellerseite ihn
        // mitschickt. Eine fremde Adresse an dieser Stelle lud die
        // Antragsliste beim Verwalter als Bild nach, ein Zaehlpixel fuer
        // jeden Antragsteller.
        $poster = preg_match('#^/[A-Za-z0-9._-]{1,200}$#', $posterRoh) === 1 ? $posterRoh : null;

        $id = $this->database->insert('request', [
            'media_type'   => $mediaType->value,
            // Ohne Kennung bleibt beides leer, statt eine leere Zeichenkette
            // zu speichern: sonst gaelten zwei verschiedene Titel ohne Quelle
            // als derselbe Antrag, und der Metadatenabgleich hielte den
            // Eintrag faelschlich fuer bereits zugeordnet.
            'metadata_source' => $ohneKennung ? null : $quelle,
            'metadata_id'     => $ohneKennung ? null : $kennung,
            'tmdb_id'         => $tmdbId,
            // Querverweise vom Indexer. Mit ihnen findet der Metadatenabgleich
            // den Titel, auch wenn der Name aus dem Release kein Katalogtitel
            // ist — sonst blieb der Eintrag ohne Poster und Beschreibung.
            'imdb_id'         => $imdbId,
            'tvdb_id'         => $tvdbId,
            'title'        => $titel,
            'year'         => $jahr,
            'poster_path'  => $poster,
            // Welche Folgen gemeint sind, als JSON-Liste im Format der
            // Staffelauswahl: ["3:12","3:13"]. Die Spalte gab es seit dem
            // Grundschema und wurde nie beschrieben — ein Antrag auf eine
            // Serie meinte deshalb immer die ganze Serie. Sie traegt eine
            // Pruefung auf gueltiges JSON, eine Kommaliste weist sie ab.
            'seasons'      => $gewaehlteFolgen === [] ? null
                : json_encode($gewaehlteFolgen, JSON_UNESCAPED_UNICODE),
            'status'       => $autoApprove ? 'approved' : 'pending',
            'requested_by' => (int) $user['id'],
            'decided_by'   => $autoApprove ? (int) $user['id'] : null,
            'decided_at'   => $autoApprove ? date('Y-m-d H:i:s') : null,
        ]);

        if ($autoApprove) {
            $this->addToLibrary($id);
        }

        return [201, ['status' => $autoApprove ? 'approved' : 'pending', 'request_id' => $id]];
    }

    /**
     * Was auf der Darstellerseite ausgewaehlt wurde: aufnehmen oder anfragen.
     *
     * Verwalter nehmen auf, Filme wie aus einer Reihe — ein Suchlauf fuer
     * alle, nicht einer je Film, sonst nehmen sie sich den Indexer weg
     * (reiheAufnehmen). Serien mit der gewaehlten Staffelauswahl: die erste,
     * die neueste oder alle; ein Darsteller mit einer Gastrolle in Staffel
     * sieben ist kein Grund, zwanzig Staffeln zu laden.
     *
     * Antragsteller stellen je Titel einen Antrag, im Rahmen ihres
     * Kontingents. Ist es erschoepft, endet die Reihe dort, und die Antwort
     * sagt, was durchging.
     */
    public function darstellerAufnehmen(): string
    {
        $this->requireCsrf();

        $liste = $_POST['titel'] ?? null;

        if (!is_array($liste) || $liste === []) {
            return $this->json(['error' => 'Es ist nichts ausgewählt.'], 422);
        }

        $staffeln = match ((string) ($_POST['staffeln'] ?? 'erste')) {
            'alle'    => null,
            'neueste' => ['neueste:*'],
            default   => ['1:*'],
        };

        $titel = [];

        foreach (array_slice($liste, 0, 100) as $roh) {
            if (!is_array($roh)) {
                continue;
            }

            $art    = MediaType::tryFrom((string) ($roh['art'] ?? ''));
            $nummer = (int) ($roh['tmdb_id'] ?? 0);
            $name   = mb_substr(trim((string) ($roh['titel'] ?? '')), 0, 512);
            $jahr   = (int) ($roh['jahr'] ?? 0);

            if ($art === null || $nummer <= 0 || $name === '') {
                continue;
            }

            $titel[] = [
                'art'     => $art,
                'tmdb_id' => $nummer,
                'titel'   => $name,
                'jahr'    => $jahr >= 1870 && $jahr <= 2200 ? $jahr : null,
                'poster'  => (string) ($roh['poster'] ?? ''),
            ];
        }

        if ($titel === []) {
            return $this->json(['error' => 'Es ist nichts ausgewählt.'], 422);
        }

        if (!$this->auth->hasRole('manager')) {
            $angefragt   = [];
            $freigegeben = [];
            $schonDa     = [];
            $fehler      = null;

            foreach ($titel as $t) {
                [$code, $antwort] = $this->antragStellen(
                    $t['art'], 'tmdb', (string) $t['tmdb_id'], $t['tmdb_id'], null, null,
                    $t['titel'], (string) ($t['jahr'] ?? ''), $t['poster'],
                    $t['art'] === MediaType::Series && $staffeln !== null ? implode(',', $staffeln) : '',
                );

                if ($code >= 400) {
                    $fehler = (string) ($antwort['error'] ?? 'Das hat nicht geklappt.');
                    break;
                }

                // Wer ohne Freigabe anfragen darf, dessen Titel wird gleich
                // gesucht; die Seite sagt dann «wird gesucht» statt «angefragt».
                $schluessel = $t['art']->value . ':' . $t['tmdb_id'];
                $status     = (string) ($antwort['status'] ?? '');

                if ($status === 'exists') {
                    $schonDa[] = $schluessel;
                } elseif ($status === 'approved') {
                    $freigegeben[] = $schluessel;
                } else {
                    $angefragt[] = $schluessel;
                }
            }

            if ($angefragt === [] && $freigegeben === [] && $schonDa === [] && $fehler !== null) {
                return $this->json(['error' => $fehler], 429);
            }

            return $this->json([
                'status'      => 'angefragt',
                'angefragt'   => $angefragt,
                'freigegeben' => $freigegeben,
                'schon_da'    => $schonDa,
                'fehler'      => $fehler,
            ], $angefragt === [] && $freigegeben === [] ? 200 : 201);
        }

        $aufgenommen = [];
        $schonDa     = [];
        $suchen      = [];
        $logger      = new \App\Core\Logger($this->database, 'bestand', false);

        foreach ($titel as $t) {
            $schluessel = $t['art']->value . ':' . $t['tmdb_id'];
            $vorhanden  = $this->database->scalar(
                'SELECT id FROM media_item WHERE media_type = ? AND tmdb_id = ?',
                [$t['art']->value, $t['tmdb_id']]
            );

            // Kein Fehler: zwei Fenster, zweimal geklickt.
            if ($vorhanden !== null) {
                $schonDa[$schluessel] = (int) $vorhanden;

                continue;
            }

            if ($t['art'] === MediaType::Movie) {
                $itemId   = $this->eintragAnlegen('movie', $t['titel'], $t['jahr'], 'tmdb', (string) $t['tmdb_id'], $t['tmdb_id']);
                $suchen[] = $itemId;
            } else {
                $itemId = $this->eintragAnlegen(
                    'series', $t['titel'], $t['jahr'], 'tmdb', (string) $t['tmdb_id'], $t['tmdb_id'],
                    imZulauf: false,
                    auswahlFolgt: true,
                );

                // Mit Staffelwahl setzt der Abgleich die Ueberwachung und
                // stoesst die Suche selbst an; ohne wird alles gesucht.
                if ($staffeln !== null) {
                    $this->queue->push('RefreshMetadata', ['item_id' => $itemId, 'ueberwache' => $staffeln], priority: 1);
                } else {
                    $this->queue->push('RefreshMetadata', ['item_id' => $itemId], priority: 1);
                    $suchen[] = $itemId;
                }
            }

            $logger->info(sprintf('«%s» von der Darstellerseite aufgenommen.', $t['titel']));
            $aufgenommen[$schluessel] = $itemId;
        }

        if ($suchen !== []) {
            $this->queue->push('SearchWanted', ['item_ids' => $suchen], priority: 2);
        }

        return $this->json([
            'status'      => $aufgenommen === [] ? 'schon da' : 'aufgenommen',
            'aufgenommen' => $aufgenommen,
            'schon_da'    => $schonDa,
        ], $aufgenommen === [] ? 200 : 201);
    }

    public function decideRequest(array $params): string
    {
        $this->darfAendern('manager');

        $id = (int) $params['id'];

        // Nur zwei Entscheidungen, und alles andere ist keine. Bisher galt
        // alles ausser «freigeben» als Ablehnung — ein Knopf mit falscher
        // Adresse, etwa «genehmigen», haette einen Antrag stillschweigend
        // abgelehnt, statt einen Fehler zu melden.
        $approve = match ($params['decision']) {
            'freigeben', 'genehmigen' => true,
            'ablehnen'                => false,
            default                   => null,
        };

        if ($approve === null) {
            return $this->json(['error' => 'Unbekannte Entscheidung.'], 404);
        }

        $request = $this->database->one('SELECT * FROM request WHERE id = ?', [$id]);

        if ($request === null) {
            return $this->json(['error' => 'Diesen Antrag gibt es nicht.'], 404);
        }

        // Entschieden wird einmal. Ein zweites «Freigeben», etwa aus einer
        // veralteten Seite, legte den Eintrag sonst erneut an und stiess eine
        // weitere Suche an.
        if ((string) $request['status'] !== 'pending') {
            return $this->json(['error' => 'Über diesen Antrag ist schon entschieden.'], 409);
        }

        $this->database->update('request', [
            'status'         => $approve ? 'approved' : 'declined',
            'decided_by'     => (int) $this->auth->user()['id'],
            'decided_at'     => date('Y-m-d H:i:s'),
            'decline_reason' => $approve ? null : (mb_substr($this->param('grund'), 0, 512) ?: null),
        ], 'id = ?', [$id]);

        if ($approve) {
            $this->addToLibrary($id);
        }

        return $this->json(['status' => $approve ? 'approved' : 'declined']);
    }

    /**
     * Macht aus einem freigegebenen Antrag einen Bibliothekseintrag und stösst
     * Metadaten und Suche an. Existiert der Eintrag schon, wird er nur
     * verknüpft.
     */
    private function addToLibrary(int $requestId): void
    {
        $request = $this->database->one('SELECT * FROM request WHERE id = ?', [$requestId]);

        if ($request === null) {
            return;
        }

        // Ein Antrag ohne Kennung kommt aus der Indexersuche. Dann laesst sich
        // nicht ueber die Quelle nachsehen, ob es den Eintrag schon gibt —
        // `metadata_id = NULL` trifft nie. Dafuer gibt es den bereinigten
        // Titel, denselben Schluessel, den auch der Ordner-Scan benutzt.
        $existing = $request['metadata_id'] === null
            ? $this->database->one(
                'SELECT id FROM media_item WHERE media_type = ? AND clean_title = ?',
                [
                    (string) $request['media_type'],
                    (new \App\Parser\ReleaseParser())->normaliseForMatching((string) $request['title']),
                ]
            )
            : $this->database->one(
                'SELECT id FROM media_item WHERE media_type = ? AND metadata_source = ? AND metadata_id = ?',
                [(string) $request['media_type'], (string) $request['metadata_source'], (string) $request['metadata_id']]
            );

        // Der Name aus dem Release ist oft nicht der Titel im Bestand
        // («Selbst ist der Koch - The Recipe»). Dann helfen die Kennungen
        // des Indexers, statt den Film ein zweites Mal anzulegen.
        foreach (['tmdb_id', 'imdb_id', 'tvdb_id'] as $feld) {
            if ($existing !== null || ($request[$feld] ?? null) === null) {
                continue;
            }

            $existing = $this->database->one(
                "SELECT id FROM media_item WHERE media_type = ? AND $feld = ?",
                [(string) $request['media_type'], $request[$feld]]
            );
        }

        if ($existing !== null) {
            $this->database->update('request', ['item_id' => (int) $existing['id']], 'id = ?', [$requestId]);
            $this->queue->push('SearchWanted', ['item_id' => (int) $existing['id']], priority: 1);

            return;
        }

        $root = $this->database->one(
            'SELECT * FROM root_folder WHERE media_type IN (?, ?) ORDER BY id LIMIT 1',
            [(string) $request['media_type'], 'both']
        );

        $gewaehlt   = json_decode((string) ($request['seasons'] ?? ''), true);
        $mitAuswahl = is_array($gewaehlt) && $gewaehlt !== [] && (string) $request['media_type'] === 'series';

        $itemId = $this->eintragAnlegen(
            (string) $request['media_type'],
            (string) $request['title'],
            $request['year'] === null ? null : (int) $request['year'],
            $request['metadata_source'] === null ? null : (string) $request['metadata_source'],
            $request['metadata_id'] === null ? null : (string) $request['metadata_id'],
            $request['tmdb_id'] === null ? null : (int) $request['tmdb_id'],
            imdbId: \App\Domain\Kennung::imdb($request['imdb_id'] ?? null),
            tvdbId: \App\Domain\Kennung::nummer($request['tvdb_id'] ?? null),
            auswahlFolgt: $mitAuswahl,
        );

        $this->database->update('request', ['item_id' => $itemId], 'id = ?', [$requestId]);

        /*
         * Die gewuenschten Folgen uebernehmen, bevor gesucht wird.
         *
         * Ohne das war jeder Serienantrag ein Antrag auf alles: der Eintrag
         * entstand mit allen Staffeln ueberwacht, und die Auswahl des
         * Antragstellers verfiel stillschweigend. Wer eine Folge wollte,
         * bekam acht Staffeln.
         *
         * `RefreshMetadata` legt die Folgenliste an und setzt im selben Lauf
         * die Ueberwachung — erst danach ist die Auswahl ueberhaupt
         * anwendbar, deshalb geht sie dort mit statt hier von Hand.
         */
        if ($mitAuswahl) {
            $this->queue->push('RefreshMetadata', [
                'item_id'    => $itemId,
                'ueberwache' => array_values(array_map('strval', $gewaehlt)),
            ], priority: 1);

            return;
        }

        $this->queue->push('SearchWanted', ['item_id' => $itemId], priority: 2);
    }

    // --- Entdecken ---------------------------------------------------------

    /**
     * Entdecken beim Indexer statt im Katalog.
     *
     * Zeigt, was die Indexer zu einem Begriff hergeben, ohne dass der Titel im
     * Bestand sein muss. Beurteilt wird nichts — ohne Eintrag gibt es kein
     * Qualitätsprofil, und ohne Profil wäre jedes Urteil erfunden.
     */
    private function entdeckeBeimIndexer(): string
    {
        $begriff = $this->param('q');
        $art     = match ($this->param('art')) {
            'movie'  => MediaType::Movie,
            'series' => MediaType::Series,
            default  => null,
        };

        $profile = $this->database->all(
            'SELECT id, name, languages, language_required FROM quality_profile ORDER BY id'
        );

        $profilId = $this->gewaehltesProfil($profile);
        $profil   = null;

        foreach ($profile as $zeile) {
            if ((int) $zeile['id'] === $profilId) {
                $vollstaendig = $this->database->one('SELECT * FROM quality_profile WHERE id = ?', [$profilId]);
                $profil       = new QualityProfile((array) $vollstaendig, $this->database);
                break;
            }
        }

        $befund = ['treffer' => [], 'fehler' => [], 'auskunft' => []];

        if ($begriff !== '') {
            $befund = (new \App\Indexer\ReleaseSuche($this->database, $this->config, new HttpClient()))
                ->frei($begriff, $art, $profil);
        }

        $beurteilt = $this->beurteile($befund['treffer'], $profil);

        // Die Adresse zum Abholen traegt den Schluessel des Indexers und
        // bleibt auf dem Server (siehe App\Indexer\Angebote). Wer holen darf,
        // bekommt eine Kennung dafuer; wer nur beantragen darf, braucht auch
        // die nicht.
        $beurteilt = $this->auth->hasRole('manager')
            ? (new \App\Indexer\Angebote($this->database))->ablegen($beurteilt)
            : \App\Indexer\Angebote::ohneAdresse($beurteilt);

        [$beurteilt, $posterOffen] = $this->mitPostern($beurteilt);

        return $this->render('discover_indexer.twig', [
            'nav'      => 'discover',
            'query'    => $begriff,
            'art'      => $this->param('art'),
            'profile'  => $profile,
            'profil_id' => $profilId,
            'profil_sprachen' => $profil === null ? [] : $profil->sprachen(),
            'profil_zwingend' => $profil !== null && $profil->spracheZwingend(),
            'treffer'  => $beurteilt,
            'werke_zahl' => count(array_unique(array_column($beurteilt, 'werk'))),
            'treffer_json' => $this->alsJson($beurteilt),
            'poster_offen_json' => $this->alsJson($posterOffen),
            'fehler'   => $befund['fehler'],
            'auskunft' => $befund['auskunft'],
            'darfHinzufuegen' => $this->auth->hasRole('manager'),
            'werke'    => \App\Web\Anfrage::istTv() ? self::werke($beurteilt) : [],
        ]);
    }

    /**
     * Die Treffer je Werk, fuer den Fernseher.
     *
     * Dort zaehlt, WAS man will, nicht welches Release: ein Werk je Kachel,
     * mit den Qualitaeten, die es gibt. Gewuenscht wird das Werk; welches
     * Release Foyer holt, entscheidet das Profil wie bei jedem Antrag.
     *
     * @param list<array<string, mixed>> $treffer
     * @return list<array<string, mixed>>
     */
    private static function werke(array $treffer): array
    {
        $werke = [];

        foreach ($treffer as $t) {
            $schluessel = (string) ($t['werk'] ?? '');

            if ($schluessel === '') {
                continue;
            }

            $werk = $werke[$schluessel] ?? self::neuesWerk($schluessel, $t);
            $werk['releases']++;
            $werk['zustand'] ??= $t['zustand'] ?? null;

            foreach (['tmdb_id', 'imdb_id', 'tvdb_id'] as $kennung) {
                if ($werk[$kennung] === null && !empty($t[$kennung])) {
                    $werk[$kennung] = $t[$kennung];
                }
            }

            $qualitaet = (string) ($t['qualitaet'] ?? '');

            if ($qualitaet !== '' && !in_array($qualitaet, $werk['qualitaeten'], true)) {
                $werk['qualitaeten'][] = $qualitaet;
            }

            $werke[$schluessel] = $werk;
        }

        return array_values($werke);
    }

    /**
     * Ein Werk, wie der erste Treffer es beschreibt; die uebrigen ergaenzen es.
     *
     * @param array<string, mixed> $t
     * @return array{werk: string, titel: string, jahr: mixed, media_type: string, poster: mixed,
     *               poster_stand: mixed, tmdb_id: mixed, imdb_id: mixed, tvdb_id: mixed,
     *               qualitaeten: list<string>, releases: int, zustand: ?string}
     */
    private static function neuesWerk(string $schluessel, array $t): array
    {
        return [
            'werk'         => $schluessel,
            'titel'        => (string) ($t['werk_titel'] ?? $t['erkannt'] ?? $t['titel'] ?? ''),
            'jahr'         => $t['werk_jahr'] ?? $t['jahr'] ?? null,
            'media_type'   => (string) ($t['media_type'] ?? 'movie'),
            'poster'       => $t['poster'] ?? null,
            'poster_stand' => $t['poster_stand'] ?? 'offen',
            'tmdb_id'      => null,
            'imdb_id'      => null,
            'tvdb_id'      => null,
            'qualitaeten'  => [],
            'releases'     => 0,
            'zustand'      => null,
        ];
    }

    /**
     * Die Trefferliste fuer den Datenblock der Seite.
     *
     * Zwei Fallen stecken darin, und beide zeigen sich nur bei echten Daten:
     *
     * Ein Releasename mit ungueltigem UTF-8 laesst json_encode false
     * zurueckgeben. Der Block ist dann leer, JSON.parse bricht ab, und die
     * Seite meldet zwar «60 Treffer», zeigt aber nichts. Deshalb werden
     * kaputte Bytes ersetzt statt die ganze Liste aufzugeben.
     *
     * Und ein Name, in dem &lt;/script&gt; vorkommt, beendet den Block mitten im
     * JSON. Die HEX-Schalter verhindern das.
     *
     * @param array<mixed> $treffer
     */
    private function alsJson(array $treffer): string
    {
        $json = json_encode(
            $treffer,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE
        );

        return $json === false ? '[]' : $json;
    }

    /**
     * Haengt jedem Treffer sein Werk an und, wo es schon feststeht, das Poster.
     *
     * Fest steht, was im Bestand ist oder im Zwischenspeicher liegt. Den Rest
     * holt der Browser nach (/entdecken/poster): die Liste soll nicht auf TMDB
     * warten, und jedes Werk wird nur einmal gefragt, wie viele Releases es
     * auch hat.
     *
     * Die Bildgroesse richtet sich nach der Ansicht (Bildadresse::entdecken()). Dazu
     * Titel und Jahr des Werks, wo Bestand oder Zwischenspeicher sie kennen:
     * am Schreibtisch steht jedes Werk als Block mit Kopf.
     *
     * @param list<array<string, mixed>> $treffer
     * @return array{0: list<array<string, mixed>>, 1: array<string, array<string, mixed>>}
     */
    private function mitPostern(array $treffer): array
    {
        $werke   = \App\Indexer\Werke::aus($treffer);
        $suche   = new \App\Metadata\PosterSuche($this->database, null, dirname(__DIR__, 3) . '/var/cache');
        $bekannt = $suche->bekannt($werke['werke']);
        $angaben = $suche->angaben();
        $groesse = \App\Web\Bildadresse::entdecken();

        foreach ($treffer as $i => $t) {
            $werk   = $werke['je_treffer'][$i];
            $poster = $bekannt[$werk] ?? null;

            $treffer[$i]['werk']         = $werk;
            $treffer[$i]['werk_titel']   = $angaben[$werk]['titel'] ?? null;
            $treffer[$i]['werk_jahr']    = $angaben[$werk]['jahr'] ?? null;
            $treffer[$i]['poster']       = is_string($poster) ? \App\Web\Bildadresse::fuer($poster, $groesse, $this->urlBase) : null;
            $treffer[$i]['poster_stand'] = match (true) {
                is_string($poster) => 'da',
                $poster === false  => 'keins',
                default            => 'offen',
            };
        }

        // Fuer das Nachladen nur, was eine Suche braucht; die Nummer im
        // Bestand nicht, die hat bekannt() schon ausgewertet.
        $offen = [];

        foreach (array_diff_key($werke['werke'], $bekannt) as $werk => $daten) {
            unset($daten['item_id']);
            $offen[$werk] = $daten;
        }

        return [$treffer, $offen];
    }

    /**
     * Faellt zu jedem Treffer ein Urteil und gruppiert ihn.
     *
     * Die Trefferliste zeigte bisher, WAS es gibt, aber nicht, was davon
     * taugt — dabei weiss Foyer das genau: es entscheidet ja selbst, wenn es
     * automatisch sucht. Wer sehen will, warum ein Titel nicht geholt wurde,
     * musste es erraten.
     *
     * @param list<array<string, mixed>> $treffer
     * @return list<array<string, mixed>>
     */
    private function beurteile(array $treffer, ?QualityProfile $profil): array
    {
        $sprachen  = $profil === null ? [] : $profil->sprachen();
        $zwingend  = $profil !== null && $profil->spracheZwingend();
        $schwelle  = $profil === null ? 0 : $profil->cutoffRank();
        $bester    = null;
        $besterRang = -1;

        foreach ($treffer as $i => $t) {
            $rang = (int) ($t['qualitaet_rang'] ?? 0);

            // Ob die Sprache passt, entscheidet die Suche selbst — sie kennt
            // beide Quellen, den Indexer und den Namen. Frueher wurde hier neu
            // geraten, und zwar schlechter.
            $sprachePasst = (bool) ($t['sprache_passt'] ?? true);

            [$urteil, $text] = match (true) {
                ($t['zustand'] ?? null) === \App\Library\Bestandsabgleich::VORHANDEN
                    => ['vorhanden', 'schon im Bestand'],
                // Das Profil fragen, wie die selbsttaetige Suche. Bis 0.8.47
                // zaehlte hier nur, ob die Qualitaet ueberhaupt erkannt war:
                // ein Kinomitschnitt hiess dann «erlaubt».
                $profil !== null && !$profil->isAllowed((int) ($t['qualitaet_id'] ?? 0))
                    => ['aus', 'diese Qualität ist in deinem Profil nicht erlaubt'],
                $zwingend && !$sprachePasst
                    => ['sprache', sprintf('%s verlangt, %s',
                        \App\Parser\Sprache::anzeige($sprachen),
                        ($t['sprachen'] ?? []) === []
                            ? 'die Sprache ist unbekannt'
                            : \App\Parser\Sprache::anzeige($t['sprachen']) . ' gefunden')],
                $schwelle > 0 && $rang < $schwelle
                    => ['unter', 'unter deiner Wunschqualität, aber erlaubt'],
                default
                    => ['gut', 'erfüllt dein Profil'],
            };

            $treffer[$i]['urteil']     = $urteil;
            $treffer[$i]['urteiltext'] = $text;
            // Nicht 'gruppe': darin steht die Releasegruppe, und die war
            // seit 0.64.0 ueberschrieben.
            $treffer[$i]['abschnitt']  = $this->abschnitt($t);
            $treffer[$i]['folge']      = $this->folgenkennung($t);

            // Wie viel eine einzelne Folge wiegt: bei einem Staffelpaket sagt
            // die Gesamtgroesse wenig, die Groesse je Folge alles. Wie viele
            // Folgen ein Paket enthaelt, weiss der Indexer nicht — die Zahl
            // kommt aus dem Bestand, sonst bleibt es bei der Gesamtgroesse.
            $treffer[$i]['je_folge'] = (int) round(
                ((int) $t['groesse']) / max(1, $this->folgenImPaket($t))
            );

            // Was Foyer selbst nehmen wuerde: dieselbe Reihenfolge wie in der
            // automatischen Auswahl — bester Rang, dann Revision, dann Groesse.
            if ($urteil === 'gut') {
                $wert = $rang * 1000 + (int) ($t['revision'] ?? 0);

                if ($wert > $besterRang) {
                    $besterRang = $wert;
                    $bester     = $i;
                }
            }
        }

        if ($bester !== null) {
            $treffer[$bester]['empfohlen'] = true;
        }

        return $treffer;
    }

    /**
     * Wie viele Folgen ein Staffelpaket enthaelt.
     *
     * Der Indexer sagt es nicht. Foyer kann es aber nachschlagen, wenn die
     * Serie im Bestand ist — und ohne diese Zahl ist die Groesse eines Pakets
     * nicht zu beurteilen: sechzig Gigabyte fuer eine Staffel sagen wenig,
     * sechs je Folge sagen alles.
     *
     * @param array<string, mixed> $t
     */
    private function folgenImPaket(array $t): int
    {
        // Einzelfolge oder Film: eine Einheit.
        if (($t['folgen_nr'] ?? []) !== [] || ($t['media_type'] ?? '') !== 'series') {
            return 1;
        }

        if (($t['staffel'] ?? null) === null) {
            return 1;
        }

        // Nachgeschlagen wird mit dem erkannten Titel, nicht mit dem
        // Releasenamen: «Rancher.S03.COMPLETE.German.DL.2160p...» normalisiert
        // sich zu sich selbst und trifft nie einen Eintrag im Bestand.
        $erkannt = (string) ($t['erkannt'] ?? '');

        if ($erkannt === '') {
            return 1;
        }

        $anzahl = (int) $this->database->scalar(
            'SELECT COUNT(*) FROM media_unit u
               JOIN media_group g ON g.id = u.group_id
               JOIN media_item i ON i.id = u.item_id
              WHERE i.clean_title = ? AND g.number = ?',
            [(new \App\Parser\ReleaseParser())->normaliseForMatching($erkannt),
             (int) $t['staffel']]
        );

        return max(1, $anzahl);
    }

    /**
     * Wonach die Treffer gruppiert werden: nach dem, was sie inhaltlich SIND.
     *
     * Ohne das stehen Komplettpakete, Staffeln und Einzelfolgen durcheinander,
     * und man scrollt an allem vorbei, was man sucht.
     *
     * Die Staffel- und Folgennummern kommen aus dem Parser. Frueher stand hier
     * ein regulaerer Ausdruck auf das Feld 'erkannt' — darin steht aber der
     * bereinigte Titel, also «Rancher» und nicht «Rancher S03E01». Damit traf
     * er nie, und jedes Serienrelease landete unter «Komplettpakete».
     *
     * @param array<string, mixed> $t
     */
    private function abschnitt(array $t): string
    {
        $staffel = $t['staffel'] ?? null;

        if ($staffel !== null && ($t['folgen_nr'] ?? []) !== []) {
            return sprintf('Staffel %d · Einzelfolgen', (int) $staffel);
        }

        if ($staffel !== null) {
            return sprintf('Staffel %d · Staffelpakete', (int) $staffel);
        }

        return ($t['media_type'] ?? '') === 'series' ? 'Komplettpakete' : 'Treffer';
    }

    /** @param array<string, mixed> $t */
    private function folgenkennung(array $t): ?string
    {
        $folgen = $t['folgen_nr'] ?? [];

        if ($t['staffel'] === null || $folgen === []) {
            return null;
        }

        // Ein Release kann mehrere Folgen tragen (S03E01-E03). Es gehoert zur
        // ersten, sonst faellt es aus jeder Faltung heraus.
        return sprintf('S%02dE%02d', (int) $t['staffel'], (int) $folgen[0])
            . (count($folgen) > 1 ? sprintf('-E%02d', (int) end($folgen)) : '');
    }

    /**
     * Welches Profil filtert die Suche?
     *
     * Die Wahl kommt aus dem Auswahlfeld und wird im Konto gemerkt, damit
     * niemand sie bei jeder Suche neu treffen muss. Ohne Wahl gilt das erste
     * Profil — dasselbe, das auch ein neuer Eintrag bekommt.
     *
     * @param list<array<string, mixed>> $profile
     */
    private function gewaehltesProfil(array $profile): int
    {
        if ($profile === []) {
            return 0;
        }

        $gueltig = array_map(static fn (array $p): int => (int) $p['id'], $profile);
        $gewaehlt = (int) $this->param('profil');

        if (in_array($gewaehlt, $gueltig, true)) {
            $benutzer = $this->auth->user();

            if ($benutzer !== null) {
                (new \App\Web\Preferences($this->database))
                    ->merke((int) $benutzer['id'], 'entdecken_profil', $gewaehlt);
            }

            return $gewaehlt;
        }

        $gemerkt = (int) ((new \App\Web\Preferences($this->database))
            ->forUser($this->auth->user())['entdecken_profil'] ?? 0);

        return in_array($gemerkt, $gueltig, true) ? $gemerkt : $gueltig[0];
    }

    /**
     * Sieht der Titel aus wie ein Releasename — oder wie ein Katalogtitel?
     *
     * Der Parser findet in jedem Titel, der auf eine Jahreszahl endet, ein
     * Jahr: aus «Space Walker 2049» aus einer Reihe wurde der Eintrag «Space
     * Walker» von 2049. Der Abgleich korrigierte das zwar, behielt «Space
     * Walker» aber als Nebentitel — und damit passten Releases des Films von
     * 1982 zum Eintrag von 2017.
     *
     * Ein Releasename hat keine Leerzeichen oder traegt erkennbare Angaben zu
     * Qualitaet oder Gruppe. Ein Katalogtitel hat beides nicht.
     */
    private static function istReleasename(string $titel, \App\Parser\ParsedRelease $zerlegt): bool
    {
        return preg_match('/\s/u', trim($titel)) !== 1
            || ($zerlegt->quality !== null && $zerlegt->quality->qualityId > 0)
            || $zerlegt->releaseGroup !== null;
    }

    /**
     * Legt einen Eintrag im Bestand an und stösst den Metadatenabgleich an.
     *
     * Eine Stelle fuer beide Wege: ueber einen freigegebenen Antrag und
     * unmittelbar ueber "Hinzufuegen". Zwei Stellen wuerden auseinanderlaufen,
     * und der Unterschied faellt erst auf, wenn ein Eintrag halb angelegt ist.
     */
    private function eintragAnlegen(
        string $art,
        string $titel,
        ?int $jahr,
        ?string $quelle,
        ?string $kennung,
        ?int $tmdbId,
        bool $imZulauf = false,
        ?string $imdbId = null,
        ?int $tvdbId = null,
        bool $auswahlFolgt = false,
    ): int {
        // Wer einen Releasenamen als Titel schickt, meint den Film darin.
        //
        // Sonst hiesse der Eintrag danach «Ein.Film.2014.German.DL.2160p.UHD.
        // BluRay.DV.HDR.HEVC.Remux-GRP». TMDB findet dazu nichts, der Eintrag
        // bleibt ohne Poster und Beschreibung — und der naechste Suchlauf
        // sucht beim Indexer genau diese Zeichenkette. Er koennte also nie
        // fertig werden.
        //
        // Der Riegel steht hier und nicht beim Knopf, weil hier JEDER Eintrag
        // entsteht: der aus «Entdecken», der aus einer Reihe, der aus dem
        // Kalender. Erkennt der Parser nichts, bleibt der Titel wie er kam.
        $zerlegt = (new \App\Parser\ReleaseParser())->parse($titel);

        if ($zerlegt !== null && $zerlegt->title !== '' && $zerlegt->title !== $titel
            && self::istReleasename($titel, $zerlegt)
        ) {
            $titel = $zerlegt->title;
            $jahr ??= $zerlegt->year;
        }

        // Gibt es den Titel schon? Ueber die Kennung der Quelle, sonst ueber
        // die TMDB-Nummer: auf ihr liegt ein eindeutiger Schluessel, und ein
        // zweiter Versuch endet sonst mit einem Datenbankfehler statt mit
        // einer Antwort, mit der jemand etwas anfangen kann.
        $vorhanden = $kennung === null ? null : $this->database->scalar(
            'SELECT id FROM media_item WHERE media_type = ? AND metadata_source = ? AND metadata_id = ?',
            [$art, $quelle, $kennung]
        );

        if ($vorhanden === null && $tmdbId !== null) {
            $vorhanden = $this->database->scalar(
                'SELECT id FROM media_item WHERE media_type = ? AND tmdb_id = ?',
                [$art, $tmdbId]
            );
        }

        // Ebenso ueber die Kennungen vom Indexer. Auf der TVDB-Nummer liegt
        // ebenfalls ein eindeutiger Schluessel.
        if ($vorhanden === null && $imdbId !== null) {
            $vorhanden = $this->database->scalar(
                'SELECT id FROM media_item WHERE media_type = ? AND imdb_id = ?',
                [$art, $imdbId]
            );
        }

        if ($vorhanden === null && $tvdbId !== null) {
            $vorhanden = $this->database->scalar(
                'SELECT id FROM media_item WHERE media_type = ? AND tvdb_id = ?',
                [$art, $tvdbId]
            );
        }

        if ($vorhanden !== null) {
            return (int) $vorhanden;
        }

        $wurzel = $this->database->one(
            'SELECT * FROM root_folder WHERE media_type IN (?, ?) ORDER BY id LIMIT 1',
            [$art, 'both']
        );

        $profil = (int) $this->database->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');

        $itemId = $this->database->insert('media_item', [
            'media_type'         => $art,
            'title'              => $titel,
            'sort_title'         => mb_strtolower($titel, 'UTF-8'),
            // Ueber den Parser, nicht von Hand. Hier stand eine zweite,
            // aehnliche Regel — sie liess den fuehrenden Artikel stehen,
            // waehrend der Abgleich ihn entfernt. «The A-Crew» wurde als
            // "theacrew" abgelegt und als "acrew" gesucht: der Griff schlug
            // fehl mit «Der Name weicht zu stark ab», und zwar bei jedem
            // Titel, der mit a, an, the, der, die oder das beginnt.
            'clean_title'        => (new \App\Parser\ReleaseParser())->normaliseForMatching($titel),
            'year'               => $jahr,
            'metadata_source'    => $quelle,
            'metadata_id'        => $kennung,
            'tmdb_id'            => $tmdbId,
            // Querverweise vom Indexer: der Metadatenabgleich ordnet damit zu,
            // ohne den Titel aus dem Releasenamen erraten zu muessen.
            'imdb_id'            => $imdbId,
            'tvdb_id'            => $tvdbId,
            'root_folder_id'     => $wurzel === null ? null : (int) $wurzel['id'],
            'quality_profile_id' => $profil,
            'monitored'          => 1,
            'im_zulauf'          => $imZulauf ? 1 : 0,
        ]);

        // Bei einem Film sofort die eine Einheit anlegen; bei einer Serie legt
        // sie der Metadatenabgleich mitsamt Folgenliste an.
        if ($art === MediaType::Movie->value) {
            $this->database->insert('media_unit', ['item_id' => $itemId, 'monitored' => 1]);
        }

        // Bringt der Aufrufer eine Staffelauswahl mit, reiht er den Abgleich
        // selbst ein, mit der Auswahl. Ein zweiter Auftrag ohne sie lief
        // vorher zuerst und legte alle Folgen ueberwacht an; scheiterte dann
        // der mit der Auswahl, blieb es dabei.
        if (!$auswahlFolgt) {
            $this->queue->push('RefreshMetadata', ['item_id' => $itemId], priority: 1);
        }

        return $itemId;
    }

    /**
     * Die Staffeln und Folgen einer Serie, zur Auswahl vor dem Aufnehmen.
     *
     * Die Liste kommt aus den Metadaten, nicht aus den Suchtreffern. Der
     * Indexer zeigt, welche *Releases* es gibt — bei einer Serie ein
     * Durcheinander aus Einzelfolgen, Staffelpaketen und Komplettpaketen.
     * Eine Auswahl daraus waere lueckenhaft.
     *
     * Angelegt wird hier nichts: wer die Auswahl abbricht, soll keine Leiche
     * im Bestand hinterlassen.
     */
    public function staffeln(): string
    {
        // Nachschlagen darf jeder, der angemeldet ist. Die Methode liest
        // Metadaten und schreibt nichts — sie verlangte «manager» und sperrte
        // damit Antragsteller von der Staffelauswahl aus, obwohl ein Antrag
        // auf eine einzelne Staffel genau das ist, wofuer die Rolle da ist.
        $this->requireRole('requester');
        $this->requireCsrf();

        $itemId = (int) $this->param('item_id');
        $item   = $itemId > 0
            ? $this->database->one('SELECT * FROM media_item WHERE id = ? AND media_type = ?',
                [$itemId, 'series'])
            : null;

        if ($itemId > 0 && $item === null) {
            return $this->json(['error' => 'Diese Serie gibt es nicht.'], 404);
        }

        // Ein aufgenommener Eintrag bringt Quelle und Kennung mit; dann muss
        // nicht gesucht werden, und die Auswahl trifft garantiert dieselbe
        // Serie, die im Bestand steht.
        $titel = $item !== null ? (string) $item['title'] : trim($this->param('title'));

        if ($titel === '') {
            return $this->json(['error' => 'Es fehlt der Titel.'], 422);
        }

        $jahr    = $item !== null ? ($item['year'] === null ? null : (int) $item['year'])
                                  : ((int) $this->param('year') ?: null);
        $quelle  = $item !== null ? (string) ($item['metadata_source'] ?? '') : $this->param('quelle');
        $kennung = $item !== null ? (string) ($item['metadata_id'] ?? '') : $this->param('id');

        $fabrik = new MetadataFactory($this->config, $this->httpClient());
        $letzte = null;

        // Erst die eingestellte Quelle, dann der Rueckfall — dieselbe Kette
        // wie beim Metadatenabgleich.
        // ketteFuer() liefert Schluessel, keine fertigen Anbieter.
        foreach ($fabrik->ketteFuer(MediaType::Series) as $schluessel) {
            if (!$fabrik->eingerichtet($schluessel)) {
                continue;
            }

            try {
                $anbieter = $fabrik->nach($schluessel);
                $eigene   = $quelle === $schluessel ? $kennung : '';

                if ($eigene === '') {
                    $treffer = $anbieter->search($titel, $jahr, MediaType::Series);

                    if ($treffer === []) {
                        continue;
                    }

                    $eigene = $treffer[0]->providerId;
                }

                $serie    = $anbieter->series($eigene);
                $staffeln = $anbieter->seasons($eigene);
            } catch (\Throwable $problem) {
                $letzte = $problem;
                continue;
            }

            return $this->json([
                'quelle'   => $schluessel,
                'kennung'  => $eigene,
                'titel'    => $serie->title,
                'jahr'     => $serie->year,
                'poster'   => $this->bildAdresse($anbieter, $serie->images['poster'] ?? null),
                'heute'    => date('Y-m-d'),
                'staffeln' => $this->staffelListe($titel, $staffeln),
                // Beim Ändern soll dastehen, was gerade gilt — sonst wäre die
                // Voreinstellung eine stille Umstellung auf etwas anderes.
                'vorauswahl' => $item === null ? null : $this->ueberwachtNach($itemId),
                'item_id'    => $item === null ? null : $itemId,
            ]);
        }

        return $this->json([
            'error' => $letzte === null
                ? sprintf('Keine Quelle kennt eine Serie namens «%s».', $titel)
                : 'Die Metadatenquelle antwortet nicht: ' . $letzte->getMessage(),
        ], 502);
    }

    /**
     * Bringt die Staffeln in die Form, die die Auswahl braucht — und merkt an,
     * was bereits vorliegt.
     *
     * Vorhandene Folgen lassen sich nicht ankreuzen: sie noch einmal zu holen
     * ist genau das, was niemand will, und ein Haken, der nichts bewirkt,
     * verwirrt mehr als er nuetzt.
     *
     * @param list<\App\Metadata\SeasonMetadata> $staffeln
     * @return list<array<string, mixed>>
     */
    private function staffelListe(string $titel, array $staffeln): array
    {
        $parser  = new \App\Parser\ReleaseParser();
        $itemId  = $this->database->scalar(
            'SELECT id FROM media_item WHERE media_type = ? AND clean_title = ?',
            ['series', $parser->normaliseForMatching($titel)]
        );

        $vorhanden = [];

        if ($itemId !== null) {
            foreach ($this->database->all(
                'SELECT g.number AS staffel, u.number AS folge
                   FROM media_unit u
                   JOIN media_group g ON g.id = u.group_id
                  WHERE u.item_id = ?
                    AND EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)',
                [(int) $itemId]
            ) as $z) {
                $vorhanden[$z['staffel'] . ':' . $z['folge']] = true;
            }
        }

        $liste = [];

        foreach ($staffeln as $staffel) {
            $folgen = [];

            foreach ($staffel->episodes as $folge) {
                $folgen[] = [
                    'nr'     => $folge->number,
                    'titel'  => $folge->title ?? sprintf('Folge %d', $folge->number),
                    'datum'  => $folge->airDate,
                    'da'     => isset($vorhanden[$staffel->number . ':' . $folge->number]),
                ];
            }

            if ($folgen === []) {
                continue;
            }

            $liste[] = [
                'nr'     => $staffel->number,
                'titel'  => $staffel->title,
                'folgen' => $folgen,
            ];
        }

        return $liste;
    }

    /**
     * Welche Folgen eines Eintrags gerade ueberwacht werden.
     *
     * @return list<string> Eintraege der Form «Staffel:Folge»
     */
    private function ueberwachtNach(int $itemId): array
    {
        $liste = [];

        foreach ($this->database->all(
            'SELECT g.number AS staffel, u.number AS folge
               FROM media_unit u
               JOIN media_group g ON g.id = u.group_id
              WHERE u.item_id = ? AND u.monitored = 1',
            [$itemId]
        ) as $z) {
            $liste[] = $z['staffel'] . ':' . $z['folge'];
        }

        return $liste;
    }

    private function bildAdresse(\App\Metadata\MetadataProvider $anbieter, ?string $pfad): ?string
    {
        if ($pfad === null || $pfad === '') {
            return null;
        }

        return preg_match('#^[sd]:#', $pfad) === 1
            ? \App\Web\Bildadresse::fuer($pfad, 'w185', $this->urlBase)
            : $anbieter->bildUrl($pfad, 'w185');
    }

    /**
     * Nimmt eine Serie mit genau den gewaehlten Folgen auf.
     *
     * Geholt wird *nicht* das angeklickte Release. Stattdessen entsteht der
     * Eintrag, die gewaehlten Folgen werden ueberwacht, der Rest nicht — und
     * dann sucht Foyer selbst. Das ist besser, weil es dabei Staffelpakete,
     * Qualitaetsprofil, Sprachfilter und Aufwertungen beruecksichtigt; das
     * angeklickte S02E03 waere bei einer Auswahl von Staffel 1 bis 3 ohnehin
     * nicht das Richtige.
     */
    public function serieAufnehmen(): string
    {
        $this->darfAendern('manager');

        $titel  = trim($this->param('title'));
        $liste  = array_filter(explode(',', $this->param('folgen')));

        // Leer ist beim Aendern einer aufgenommenen Serie erlaubt: dann wird
        // keine fehlende Folge mehr gesucht.
        if ($titel === '' || ($liste === [] && (int) $this->param('item_id') === 0)) {
            return $this->json(['error' => 'Es fehlt der Titel oder die Auswahl.'], 422);
        }

        $quelle  = $this->param('quelle');
        $kennung = $this->param('id');
        $mit     = (int) $this->param('item_id');

        $vorhanden = $mit > 0 ? $mit : ($kennung === '' ? null : $this->database->scalar(
            'SELECT id FROM media_item WHERE media_type = ? AND metadata_source = ? AND metadata_id = ?',
            ['series', $quelle, $kennung]
        ));

        $itemId = $vorhanden !== null
            ? (int) $vorhanden
            : $this->eintragAnlegen(
                'series',
                $titel,
                (int) $this->param('year') ?: null,
                $quelle === '' ? null : $quelle,
                $kennung === '' ? null : $kennung,
                // Die TMDB-Nummer nur, wenn die Kennung auch von dort stammt:
                // eine Plex-Kennung wie «s:566» ist keine Zahl, und ein
                // beherzter Zwang darauf legte einen Eintrag mit tmdb_id 0 an.
                $quelle === 'tmdb' && ctype_digit($kennung) ? (int) $kennung : null,
                imZulauf: false,
                auswahlFolgt: true,
            );

        // Die Ueberwachung kann erst gesetzt werden, wenn die Folgen in der
        // Datenbank stehen — und die legt der Metadatenabgleich an. Deshalb
        // reist die Auswahl mit dem Auftrag mit, statt hier zu warten.
        $auftrag = $this->queue->push('RefreshMetadata', [
            'item_id'    => $itemId,
            'ueberwache' => array_values($liste),
        ], priority: 1);

        (new \App\Core\Logger($this->database, 'bestand', false))->info(sprintf(
            '%s mit %d ausgewählten Folgen aufgenommen.',
            $titel,
            count($liste)
        ));

        return $this->json([
            'status'  => 'angelegt',
            'item_id' => $itemId,
            'auftrag' => $auftrag,
        ], 201);
    }

    /**
     * Einen Teil einer Reihe aufnehmen, den es im Bestand noch nicht gibt.
     *
     * Derselbe Weg wie beim Vormerken aus dem Kalender, nur ohne den Umweg
     * ueber einen Termin: hier kommt die Kennung aus der Reihe, und ob der
     * Film schon erschienen ist, sagen die Metadaten hinterher selbst.
     */
    public function reiheAufnehmen(): string
    {
        $this->darfAendern('manager');

        // Ein Teil oder mehrere. Wer «Dorn» entdeckt, will selten genau einen
        // der drei Teile — deshalb nimmt derselbe Weg auch eine Liste
        // entgegen, statt dass die Oberflaeche fuenf Anfragen hintereinander
        // schickt und bei der dritten haengen bleibt.
        $kennungen = $_POST['tmdb_ids'] ?? null;

        if (!is_array($kennungen)) {
            $kennungen = [$this->param('tmdb_id')];
        }

        $titel = $_POST['titel'] ?? [];

        if (!is_array($titel)) {
            $titel = [$this->param('tmdb_id') => $this->param('titel')];
        }

        // Nur, was eine TMDB-Nummer sein kann. Mit intval() allein gingen auch
        // negative und zu grosse Werte durch und endeten als Fehlerseite der
        // Datenbank statt als Hinweis.
        $kennungen = array_values(array_unique(array_filter(
            array_map([\App\Domain\Kennung::class, 'nummer'], $kennungen),
            static fn (?int $nummer): bool => $nummer !== null
        )));

        if ($kennungen === []) {
            return $this->json(['error' => 'Es fehlt die Kennung.'], 422);
        }

        $aufgenommen = [];
        $schonDa     = [];
        $logger      = new \App\Core\Logger($this->database, 'bestand', false);

        foreach ($kennungen as $tmdbId) {
            $vorhanden = $this->database->one(
                "SELECT id FROM media_item WHERE tmdb_id = ? AND media_type = 'movie'",
                [$tmdbId]
            );

            if ($vorhanden !== null) {
                // Kein Fehler: zwei Fenster, zweimal geklickt. Der Eintrag ist
                // da, und genau das war ja das Ziel.
                $schonDa[$tmdbId] = (int) $vorhanden['id'];

                continue;
            }

            $name = trim((string) ($titel[$tmdbId] ?? $titel[(string) $tmdbId] ?? ''));
            $name = $name === '' ? 'TMDB ' . $tmdbId : $name;

            $itemId = $this->eintragAnlegen('movie', $name, null, 'tmdb', (string) $tmdbId, $tmdbId);

            $this->queue->push('RefreshMetadata', ['item_id' => $itemId], priority: 1);

            $logger->info(sprintf('«%s» aus einer Reihe aufgenommen.', $name));

            $aufgenommen[$tmdbId] = $itemId;
        }

        // EINE Suche fuer alle neuen Teile, nicht eine je Teil.
        //
        // Vier Suchauftraege hintereinander nahmen sich gegenseitig den
        // Indexer weg: lehnte er nach dem ersten Teil den naechsten Zugriff
        // ab, war er fuer ein paar Minuten ausgesetzt, und die uebrigen
        // Auftraege meldeten «Kein Indexer eingerichtet» und taten nichts.
        // Ein Lauf ueber alle Teile sieht das, vermerkt es an jedem Teil und
        // holt nach, was liegen blieb. Er steht hinter den Metadaten
        // (Vorrang 2 nach 1): gesucht wird erst, wenn Jahr und Kennungen da
        // sind.
        if ($aufgenommen !== []) {
            $this->queue->push('SearchWanted', ['item_ids' => array_values($aufgenommen)], priority: 2);
        }

        return $this->json([
            'status'      => $aufgenommen === [] ? 'schon da' : 'aufgenommen',
            'aufgenommen' => $aufgenommen,
            'schon_da'    => $schonDa,
            // Fuer den einzelnen Fall bleibt die alte Auskunft erhalten: die
            // Detailseite fuehrt damit auf den frisch angelegten Eintrag.
            'item_id'     => $aufgenommen === []
                ? (reset($schonDa) ?: null)
                : reset($aufgenommen),
        ], $aufgenommen === [] ? 200 : 201);
    }

    /**
     * Merkt einen noch nicht erschienenen Film fuer spaeter vor.
     *
     * Er stammt aus upcoming_release und hat deshalb keinen Eintrag im
     * Bestand. Vormerken heisst: Eintrag anlegen und ueberwachen — gesucht
     * wird er dadurch nicht sofort, sondern erst ab seinem Termin.
     *
     * Dafuer bekommt die Einheit ein Erscheinungsdatum. Ohne das gilt sie als
     * «sofort faellig» und liefe bei jeder Suche mit, um nichts zu finden;
     * mit ihm wartet Foyer, bis es den Film ueberhaupt geben kann.
     */
    public function vormerken(): string
    {
        $this->darfAendern('manager');

        $tmdbId = (int) $this->param('tmdb_id');

        if ($tmdbId <= 0) {
            return $this->json(['error' => 'Es fehlt die Kennung.'], 422);
        }

        // Der digitale Termin ist der brauchbare: ab ihm fuehrt den Film auch
        // ein Indexer. Gibt es nur einen Kinostart, gilt der — vor ihm gibt es
        // ohnehin nichts zu holen.
        $termin = $this->database->one(
            'SELECT title, release_date, release_type FROM upcoming_release
              WHERE tmdb_id = ? ORDER BY release_type = ' . \App\Metadata\Neuerscheinung::HEIMKINO . ' DESC, release_date ASC LIMIT 1',
            [$tmdbId]
        );

        if ($termin === null) {
            return $this->json(['error' => 'Diesen Termin gibt es nicht mehr.'], 404);
        }

        $itemId = $this->eintragAnlegen(
            'movie',
            (string) $termin['title'],
            (int) substr((string) $termin['release_date'], 0, 4) ?: null,
            'tmdb',
            (string) $tmdbId,
            $tmdbId,
        );

        $this->database->execute(
            'UPDATE media_unit SET air_date = ? WHERE item_id = ? AND air_date IS NULL',
            [(string) $termin['release_date'], $itemId]
        );

        $this->queue->push('RefreshMetadata', ['item_id' => $itemId], priority: 1);

        (new \App\Core\Logger($this->database, 'bestand', false))->info(sprintf(
            '«%s» vorgemerkt, Suche ab %s.',
            (string) $termin['title'],
            date('d.m.Y', strtotime((string) $termin['release_date']))
        ));

        return $this->json([
            'status'  => 'vorgemerkt',
            'item_id' => $itemId,
            'ab'      => (string) $termin['release_date'],
        ], 201);
    }

    /** Ueberschreibbar, damit Tests ein Doppel unterschieben koennen. */
    protected function httpClient(): \App\Core\HttpClientInterface
    {
        return new HttpClient();
    }

    /**
     * Nimmt einen Titel unmittelbar in den Bestand auf.
     *
     * Wer freigeben darf, soll sich nichts selbst genehmigen muessen. Der
     * Antragsweg ist fuer die Familie gedacht; ein Verwalter, der einen Titel
     * haben will, will ihn haben.
     *
     * Der Eintrag muss vor der Releasesuche bestehen: ein geholtes Release
     * braucht etwas, wohin es importiert werden kann. Das ist keine Umstaendlichkeit,
     * sondern der Grund, warum es ueberhaupt zugeordnet werden kann.
     */
    public function hinzufuegen(): string
    {
        $this->darfAendern('manager');

        $art     = MediaType::tryFrom($this->param('media_type', 'movie'));
        $titel   = mb_substr(trim($this->param('title')), 0, 512);
        $kennung = $this->param('id');
        $quelle  = $this->param('quelle');

        if ($art === null) {
            return $this->json(['error' => 'Unbekannte Art: nur Film oder Serie.'], 422);
        }

        if ($titel === '') {
            return $this->json(['error' => 'Es fehlt der Titel.'], 422);
        }

        // Welches Release geholt wird, sagt die Kennung aus der Trefferliste.
        // Name und Adresse kommen von dort, wo die Suche sie abgelegt hat,
        // nicht aus der Anfrage (siehe App\Indexer\Angebote).
        $angebot = null;

        if ($this->param('angebot') !== '') {
            $angebot = (new \App\Indexer\Angebote($this->database))->holen($this->param('angebot'));

            if ($angebot === null) {
                return $this->json([
                    'error' => 'Die Trefferliste ist nicht mehr aktuell. Suche noch einmal und wähle dann.',
                ], 410);
            }
        }

        $release = $angebot['titel'] ?? '';
        $adresse = $angebot['download'] ?? '';

        // Schon vorhanden? Dann dorthin, statt ein zweites Mal anzulegen.
        $vorhanden = $kennung === '' ? null : $this->database->scalar(
            'SELECT id FROM media_item WHERE media_type = ? AND metadata_source = ? AND metadata_id = ?',
            [$art->value, $quelle, $kennung]
        );

        if ($vorhanden !== null && $release === '') {
            return $this->json(['status' => 'vorhanden', 'item_id' => (int) $vorhanden]);
        }

        $jahr = (int) $this->param('year') ?: null;

        // Mit Release: der Eintrag ist das Ziel des Imports, nicht das Ergebnis
        // der Aufnahme. Er entsteht im Zulauf und bleibt aus dem Bestand
        // heraus, bis die erste Datei angekommen ist.
        $imZulauf = $release !== '' && $adresse !== '';

        $itemId = $this->eintragAnlegen(
            $art->value,
            $titel,
            $jahr,
            $quelle === '' ? null : $quelle,
            $kennung === '' ? null : $kennung,
            \App\Domain\Kennung::nummer($this->param('tmdb_id')),
            imZulauf: $imZulauf,
            imdbId: \App\Domain\Kennung::imdb($this->param('imdb_id')),
            tvdbId: \App\Domain\Kennung::nummer($this->param('tvdb_id')),
        );

        $protokoll = new \App\Core\Logger($this->database, 'bestand', false);

        if (!$imZulauf) {
            $protokoll->info(sprintf(
                '%s%s unmittelbar in die Bibliothek aufgenommen.',
                $titel,
                $jahr === null ? '' : " ($jahr)"
            ));

            return $this->json(['status' => 'angelegt', 'item_id' => $itemId], 201);
        }

        // Erst die Metadaten, dann der Griff: eine Serie braucht ihre
        // Folgenliste, bevor ein Staffelpaket zugeordnet werden kann, und ohne
        // Einheit gibt es nichts, woran der Import haengt. Die Reihenfolge
        // stellt die Warteschlange über die Priorität her.
        $auftrag = $this->queue->push('GrabRelease', [
            'item_id'  => $itemId,
            'unit_id'  => null,
            'titel'    => $release,
            'download' => $adresse,
            'guid'     => $angebot['guid'] ?? '',
            'indexer'  => $angebot['indexer_id'] ?? 0,
            'tmdb_id'  => \App\Domain\Kennung::nummer($this->param('tmdb_id')),
            'imdb_id'  => \App\Domain\Kennung::imdb($this->param('imdb_id')),
        ], priority: 2);

        $protokoll->info(sprintf('«%s» aufgenommen und zum Holen eingereiht.', $release));

        return $this->json([
            'status'  => 'eingereiht',
            'item_id' => $itemId,
            'auftrag' => $auftrag,
        ], 202);
    }

    /**
     * Entdecken ist die Suche beim Indexer, und sonst nichts.
     *
     * Bis 0.26 stand hier ein Umschalter zwischen Katalog und Indexer, mit dem
     * Katalog als Vorgabe. Das ging an der Frage vorbei: wer etwas sucht, will
     * wissen, ob er es bekommen kann. Ob ein Film existiert, beantwortet auch
     * eine Suchmaschine. Der Katalog liefert weiterhin Beschreibungen und
     * Poster, aber erst zu einem Titel, den es schon gibt — beim Metadaten-
     * abgleich und unter Zuordnen.
     */
    public function discover(): string
    {
        return $this->entdeckeBeimIndexer();
    }

    // --- Schnittstelle -----------------------------------------------------

    /**
     * Der Stand eines einzelnen Auftrags.
     *
     * Gedacht fuer die Oberflaeche: wer eine Aufgabe anstoesst, soll nicht
     * raten muessen, wann sie fertig ist. Ohne das laedt die Seite neu, bevor
     * der Dienst gearbeitet hat, und man drueckt F5, bis sich etwas tut.
     *
     * @param array<string, string> $params
     */
    public function auftrag(array $params): string
    {
        // Wie activity(): Auftraege tragen Releasenamen und Fehlermeldungen
        // mit Pfaden. Bis 0.8.18 konnte jeder Angemeldete sie ueber die
        // laufende Nummer der Reihe nach abfragen. Auf einen Auftrag wartet
        // die Oberflaeche nur dort, wo ein Verwalter ihn angestossen hat.
        $this->requireRole('manager');

        $auftrag = $this->database->one(
            'SELECT id, name, status, progress, message FROM command WHERE id = ?',
            [(int) $params['id']]
        );

        if ($auftrag === null) {
            return $this->json(['error' => 'Diesen Auftrag gibt es nicht.'], 404);
        }

        return $this->json([
            'id'          => (int) $auftrag['id'],
            'name'        => $auftrag['name'],
            'status'      => $auftrag['status'],
            'fortschritt' => (int) $auftrag['progress'],
            'meldung'     => $auftrag['message'],
            'fertig'      => in_array($auftrag['status'], ['completed', 'failed', 'aborted'], true),
        ]);
    }

    public function activity(): string
    {
        // Antragsteller bekommen nichts: Auftraege und Downloads tragen
        // Releasenamen, und die gehoeren zu «In Bearbeitung». Die Anzeige in
        // der Kopfleiste bleibt fuer sie dann einfach aus.
        if (!$this->auth->hasRole('manager')) {
            return $this->json(['commands' => [], 'queue' => []]);
        }

        return $this->json([
            // Was fuer spaeter eingereiht ist, ist keine Aktivitaet: die Anzeige
            // drehte sonst zwanzig Minuten lang fuer eine Suche, die wartet.
            // Mit dem Namen, unter dem die Aufgabe auf der Systemseite steht.
            // Die Uebersicht zeigte bisher den internen: «RefreshMetadata»,
            // «GrabRelease», daneben «queued».
            'commands' => array_map(
                static fn (array $auftrag): array
                    => $auftrag + ['titel' => \App\Task\Registry::klarname((string) $auftrag['name'])],
                $this->database->all(
                    "SELECT id, name, status, progress, message FROM command
                      WHERE status IN ('queued', 'started') AND " . \App\Task\CommandQueue::AN_DER_REIHE . "
                   ORDER BY queued_at ASC"
                )
            ),
            'queue' => $this->database->all(
                // Die Zustaende aufgezaehlt statt «nicht importiert»: so greift
                // der Index (status, added_at), und die Sortierung entfaellt.
                "SELECT q.id, q.title, q.status, q.hindernis, q.size, q.size_left, i.title AS item_title
                   FROM queue_item q LEFT JOIN media_item i ON i.id = q.item_id
                  WHERE q.status IN ('queued', 'paused', 'downloading', 'completed', 'warning', 'failed')
               ORDER BY q.added_at DESC"
            ),
        ]);
    }

    public function runCommand(array $params): string
    {
        $this->darfAendern('manager');

        $name = (string) $params['name'];

        if (!\App\Task\Registry::kennt($name)) {
            return $this->json(['error' => 'Diese Aufgabe lässt sich nicht von Hand starten.'], 422);
        }

        // Die Suchen von Hand: «Alles suchen» meint alles, ohne Obergrenze und
        // ohne Wartezeit. Der Zeitplan schickt nichts mit und behaelt beides.
        // Ebenso der Import: von Hand angestossen heisst «jetzt», auch fuer
        // Auftraege, die an einem Hindernis auf ihren naechsten Versuch warten.
        $body = match ($name) {
            'SearchWanted', 'SearchUpgrades' => ['alle' => true],
            'ProcessImports'                 => ['jetzt' => true],
            default                          => [],
        };

        return $this->json(['id' => $this->queue->push($name, $body, priority: 1)], 202);
    }
}
