<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Task\Puls;

final class DashboardController extends AbstractController
{
    /**
     * Die Nachweisseite.
     *
     * TMDB verlangt fuer die Nutzung seiner Schnittstelle dreierlei: das Logo,
     * den Satz «This product uses the TMDB API but is not endorsed or
     * certified by TMDB» gut sichtbar, und beides in einem «Ueber»- oder
     * «Nachweise»-Bereich. Das Logo muss dabei weniger prominent sein als das
     * eigene Zeichen.
     *
     * Genannt wird nur, was auch benutzt wird. Ein Nachweis fuer eine Quelle,
     * die gar nicht befragt wird, ist keine Sorgfalt, sondern Beiwerk — und er
     * verwaesserte die Nennung derer, die tatsaechlich Daten liefern.
     */
    public function ueber(): string
    {
        $tmdbSchluessel = trim((string) ($this->config->setting('tmdb_api_key') ?? '')) !== '';

        // Auch wenn der Schluessel entfernt wurde: liegen noch Daten von dort
        // im Bestand, gehoert der Nachweis weiterhin dazu.
        $tmdbDaten = (int) $this->database->scalar(
            "SELECT COUNT(*) FROM media_item WHERE metadata_source = 'tmdb' OR tmdb_id IS NOT NULL"
        ) > 0;

        return $this->render('ueber.twig', [
            'nav'   => 'ueber',
            'tmdb'  => $tmdbSchluessel || $tmdbDaten,
            'omdb'  => trim((string) ($this->config->setting('omdb_api_key') ?? '')) !== '',
            'plex'  => (string) $this->config->setting('plex_enabled', '0') === '1',
        ]);
    }

    /**
     * Der Titel fuer das grosse Bild oben.
     *
     * Genommen wird der zuletzt hinzugekommene mit einem Szenenbild — ein
     * Poster im Breitformat sieht auf einem Telefon aus wie ein Fehler.
     * Findet sich keiner mit Szenenbild, bleibt das Bild leer und der Titel
     * steht auf dem Untergrund.
     *
     * @return array<string, mixed>|null
     */
    private function held(): ?array
    {
        return $this->database->one(
            "SELECT i.id, i.title, i.year, i.media_type, i.images, q.title AS qualitaet
               FROM media_item i
          LEFT JOIN media_file f ON f.item_id = i.id
          LEFT JOIN quality_definition q ON q.quality_id = f.quality_id
              WHERE i.im_zulauf = 0
                AND JSON_EXTRACT(i.images, '$.backdrop') IS NOT NULL
           ORDER BY i.added_at DESC LIMIT 1"
        );
    }

    /**
     * Was zuletzt dazukam — eine Kachel je Titel, nicht je Datei.
     *
     * Vorher standen hier die letzten zwoelf DATEIEN. Wer eine Staffel
     * einliest, hat damit zwoelf Kacheln derselben Serie, und alles andere ist
     * aus der Reihe geschoben: die Reihe zeigte, was zuletzt geschrieben
     * wurde, nicht was dazugekommen ist.
     *
     * Bis 0.8.39 wurden dafuer die 120 juengsten Dateien gelesen und erst
     * danach je Eintrag gefaltet. Wer eine ganze Serie auf einmal einliest,
     * fuellt diese 120 allein, und die Reihe zeigte nur noch diese eine Serie.
     * Deshalb werden jetzt zuerst die Eintraege bestimmt, nach ihrer
     * juengsten Datei, und erst dann deren Dateien gelesen.
     *
     * Eine Serie wird eine Kachel mit der Zahl der Folgen, die seit der
     * aeltesten Kachel der Reihe dazukamen. Ein Film bleibt ein Film.
     *
     * Elf, weil zwoelf die Reihe zum Scrollen bringen; die zwoelfte Kachel
     * steht halb draussen und niemand sieht sie.
     *
     * @return list<array<string, mixed>>
     */
    private function letzteZugaengeMitBild(): array
    {
        $eintraege = $this->database->all(
            "SELECT item_id, MAX(added_at) AS zuletzt
               FROM media_file
           GROUP BY item_id
           ORDER BY zuletzt DESC, item_id DESC
              LIMIT 11"
        );

        if ($eintraege === []) {
            return [];
        }

        $ids   = array_map(static fn (array $eintrag): int => (int) $eintrag['item_id'], $eintraege);
        $seit  = (string) $eintraege[count($eintraege) - 1]['zuletzt'];
        $platz = implode(',', array_fill(0, count($ids), '?'));

        $dateien = $this->database->all(
            "SELECT i.id, i.title, i.media_type, i.year, i.images, f.added_at, q.title AS quality,
                    CASE WHEN g.number IS NULL THEN NULL
                         ELSE CONCAT('S', LPAD(g.number, 2, '0'), 'E', LPAD(u.number, 2, '0'))
                    END AS episode
               FROM media_file f
               JOIN media_item i ON i.id = f.item_id
          LEFT JOIN quality_definition q ON q.quality_id = f.quality_id
          LEFT JOIN unit_file uf ON uf.file_id = f.id
          LEFT JOIN media_unit u ON u.id = uf.unit_id
          LEFT JOIN media_group g ON g.id = u.group_id
              WHERE f.item_id IN ($platz) AND f.added_at >= ?
           GROUP BY f.id
           ORDER BY f.added_at DESC, f.id DESC",
            [...$ids, $seit]
        );

        // Erst je Eintrag sammeln, dann in der Reihenfolge der Eintraege
        // ausgeben: bei gleichem Zeitpunkt sortiert die zweite Abfrage nach
        // Dateien, nicht nach Eintraegen.
        $kacheln = [];

        foreach ($dateien as $datei) {
            $id = (int) $datei['id'];

            if ($datei['media_type'] !== 'series') {
                // Ein Film je Datei: zwei Fassungen desselben Films sind zwei
                // Zeilen in der Datenbank, aber ein Titel im Regal.
                $kacheln[$id] ??= $datei;

                continue;
            }

            if (!isset($kacheln[$id])) {
                $kacheln[$id] = ['folgen' => 0] + $datei;
                // Die einzelne Folgennummer sagt bei einer Sammelkachel nichts;
                // sie wird unten durch die Zahl der Folgen ersetzt.
                $kacheln[$id]['episode'] = null;
            }

            $kacheln[$id]['folgen']++;
        }

        $reihe = [];

        foreach ($ids as $id) {
            if (isset($kacheln[$id])) {
                $reihe[] = $kacheln[$id];
            }
        }

        return $reihe;
    }

    /**
     * Was vorgemerkt ist und noch kommt, je Titel eine Zeile.
     *
     * Bis 0.8.40 hiess der Abschnitt «Heute im Programm» und zeigte nur, was
     * gestern, heute oder morgen erschien. Er war deshalb fast immer leer.
     * Jetzt steht hier alles Ueberwachte, dessen Termin heute oder spaeter
     * liegt und das noch keine Datei hat: dieselbe Lage wie «noch nicht
     * erschienen» unter Fehlend, dazu was heute erscheint. Eine Serie steht
     * einmal da, mit ihrer naechsten Folge, ein Film mit seinem Termin.
     * Seit 0.8.42 als Posterreihe wie «Zuletzt hinzugekommen», seit 0.8.43
     * auch unter «Demnächst» am Telefon, seit 0.8.44 am Fernseher. Die
     * Filmtermine, die dort vorher standen, zeigt weiter der Kalender.
     *
     * In 0.8.41 und 0.8.42 hiess das in der Vorlage «demnaechst», wie die
     * Filmtermine von Telefon und Fernseher. Es stand nach ihnen in der Liste
     * und ersetzte sie: beide zeigten unter «Demnächst» leere Kacheln.
     *
     * @return list<array<string, mixed>>
     */
    private function vorgemerkt(): array
    {
        $einheiten = $this->database->all(
            "SELECT u.id, u.number AS episode, u.title, u.air_date, g.number AS season,
                    i.id AS item_id, i.title AS item_title, i.media_type, i.images,
                    COALESCE(offen.anzahl, 0) AS queued
               FROM media_unit u
               JOIN media_item i ON i.id = u.item_id
          LEFT JOIN media_group g ON g.id = u.group_id
          LEFT JOIN (SELECT qu.unit_id, COUNT(*) AS anzahl
                       FROM queue_unit qu
                       JOIN queue_item q ON q.id = qu.queue_id
                      WHERE q.status NOT IN ('failed', 'imported')
                   GROUP BY qu.unit_id) offen ON offen.unit_id = u.id
              WHERE u.monitored = 1 AND i.monitored = 1
                AND u.air_date >= CURDATE()
                AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)
           ORDER BY u.air_date ASC, i.sort_title ASC, g.number ASC, u.number ASC"
        );

        $titel = [];

        foreach ($einheiten as $einheit) {
            // Die erste Zeile je Titel ist sein naechster Termin.
            $titel[(int) $einheit['item_id']] ??= $einheit;
        }

        return array_values($titel);
    }

    /**
     * «Zuletzt hinzugekommen» an Telefon und Fernseher.
     *
     * Bis 0.8.44 nach dem Zeitpunkt, an dem der Titel in Foyer aufgenommen
     * wurde. Ein Film, der Wochen vorher vorgemerkt war und dessen Datei
     * heute kam, stand deshalb weit hinten, und ein gerade vorgemerkter Titel
     * ohne Datei stand vorn. Jetzt wie am Schreibtisch: nach der juengsten
     * Datei je Titel, und nur Titel mit Datei.
     *
     * @return list<array<string, mixed>>
     */
    private function letzteZugaenge(): array
    {
        return $this->database->all(
            "SELECT i.id AS item_id, i.title, i.year, i.images
               FROM (SELECT item_id, MAX(added_at) AS zuletzt
                       FROM media_file
                   GROUP BY item_id) f
               JOIN media_item i ON i.id = f.item_id
              WHERE i.im_zulauf = 0
           ORDER BY f.zuletzt DESC, i.id DESC
              LIMIT 14"
        );
    }

    /** @return list<array<string, mixed>> */
    private function fehlendeMitBild(): array
    {
        return $this->database->all(
            "SELECT i.id AS item_id, i.title AS item_title, i.images,
                    CASE WHEN g.number IS NULL THEN 'fehlt'
                         ELSE CONCAT('S', LPAD(g.number, 2, '0'), 'E', LPAD(u.number, 2, '0')) END AS was
               FROM media_unit u
               JOIN media_item i ON i.id = u.item_id
          LEFT JOIN media_group g ON g.id = u.group_id
              WHERE " . LibraryController::FEHLT . "
           ORDER BY u.air_date DESC LIMIT 14"
        );
    }

    /** Die Sammelseite der Handyansicht. Am Schreibtisch fuehrt sie zur Uebersicht. */
    public function mehr(): string
    {
        // Ohne «return» wird die Kopfzeile zwar gesetzt, der Ablauf laeuft
        // aber weiter — und «mehr.twig» gibt es nur unter templates/handy/.
        // Auf dem Rechner endete die Seite deshalb in einer Fehlerseite statt
        // in der Umleitung. Erreichbar ist das nicht nur ueber ein Lesezeichen:
        // wer in der Handyansicht auf «Mehr» steht und dort auf die
        // Schreibtischansicht umschaltet, landet genau hier.
        if (!\App\Web\Anfrage::istHandy()) {
            return $this->redirect('/');
        }

        return $this->render('mehr.twig', ['nav' => 'mehr']);
    }

    /**
     * Was nur die Handyansicht braucht.
     *
     * @return array<string, mixed>
     */
    private function fuerHandy(): array
    {
        return [
            'held'          => $this->held(),
            'zuletzt'       => $this->letzteZugaenge(),
            'inbearbeitung' => $this->fehlendeMitBild(),
            // Der Titel des Eintrags, nicht der Releasename: die Kachel sehen
            // auch Antragsteller, und die Warteschlange ist Verwaltern vorbehalten.
            'laufend'       => $this->database->all(
                "SELECT COALESCE(i.title, q.title) AS title, i.images, q.item_id
                   FROM queue_item q
              LEFT JOIN media_item i ON i.id = q.item_id
                  WHERE q.status IN ('downloading', 'queued')
               ORDER BY q.id DESC LIMIT 8"
            ),
        ];
    }

    /** Seit wann der Hintergrunddienst schweigt, fuer alle, die darauf warten; sonst null. */
    private function dienstStill(): ?string
    {
        if (!$this->auth->hasRole('manager')) {
            return null;
        }

        $minuten = Puls::stillSeit($this->database, $this->config->setting(Puls::NAME));

        return $minuten === null ? null : Puls::dauer($minuten);
    }

    public function index(): string
    {
        // Die Reihen braucht auch der Fernseher; seine Übersicht ist wie die
        // am Telefon aus Reihen gebaut.
        $handy = \App\Web\Anfrage::istHandy() || \App\Web\Anfrage::istTv();

        $counts = $this->database->one(
            "SELECT SUM(media_type = 'movie') AS movies, SUM(media_type = 'series') AS series FROM media_item"
        ) ?? [];

        return $this->render('dashboard.twig', [
            'nav'     => 'dashboard',
            // Fuer die Handyansicht: das Titelbild oben, die Reihen darunter.
            // Nur dort geholt — fuenf Abfragen, die der Schreibtisch nie
            // anzeigt, waeren auf jeder Uebersicht verschenkt.
            ...($handy ? $this->fuerHandy() : []),
            'movies'  => (int) ($counts['movies'] ?? 0),
            'series'  => (int) ($counts['series'] ?? 0),
            'missing' => (int) $this->database->scalar(
                // Gedeckelt: siehe LibraryController::fehlendeZaehlen(). Eine
                // vollstaendige Zaehlung kostete hier hundert Millisekunden,
                // jedes Mal, wenn jemand die Uebersicht aufruft.
                'SELECT COUNT(*) FROM (
                    SELECT 1 FROM media_unit u
                      JOIN media_item i ON i.id = u.item_id
                     WHERE ' . \App\Web\Controller\LibraryController::FEHLT . '
                     LIMIT ' . \App\Web\Controller\LibraryController::ZAEHLGRENZE . '
                 ) x'
            ),
            'zaehlgrenze' => \App\Web\Controller\LibraryController::ZAEHLGRENZE,
            'size'     => (int) $this->database->scalar('SELECT COALESCE(SUM(size), 0) FROM media_file'),
            'pending'  => (int) $this->database->scalar("SELECT COUNT(*) FROM request WHERE status = 'pending'"),
            'vorgemerkt' => $this->vorgemerkt(),
            'dienst_still' => $this->dienstStill(),
            // Erst die zwoelf juengsten Dateien bestimmen, dann dazu
            // verknuepfen. Als Unterabfrage je Zeile kostete dieselbe Angabe
            // das Dreihundertfache, weil die Datenbank sie fuer jede Datei
            // einzeln aufloeste statt einmal fuer die Auswahl.
            'recent'   => $this->letzteZugaengeMitBild(),
        ]);
    }
}
