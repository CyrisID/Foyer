<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Domain\MediaType;
use App\Core\HttpClient;
use App\Indexer\ReleaseSuche;
use App\Metadata\MetadataFactory;
use App\Web\Pager;

/**
 * Bestand, Detailseite und Fehlbestand.
 *
 * Alle drei Ansichten arbeiten mit derselben Zeile: einer Einheit samt ihrem
 * Zustand. Deshalb liefert diese Klasse den Zustand einmal zentral und die
 * Vorlagen zeigen ihn nur unterschiedlich an.
 */
final class LibraryController extends AbstractController
{
    public function index(): string
    {
        $type   = $this->param('type', 'all');
        $search = $this->param('q');
        $prefs  = (new \App\Web\Preferences($this->database))->forUser($this->auth->user());
        $view   = $this->param('view', (string) $prefs['view']);
        $sort   = $this->param('sort', 'title');

        if (!in_array($view, ['list', 'poster'], true)) {
            $view = 'list';
        }

        $where  = ['1 = 1'];
        $params = [];

        if (in_array($type, ['movie', 'series'], true)) {
            $where[]  = 'i.media_type = ?';
            $params[] = $type;
        }

        if ($search !== '') {
            $where[]  = '(i.title LIKE ? OR EXISTS (SELECT 1 FROM media_alias a WHERE a.item_id = i.id AND a.title LIKE ?))';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        }

        // Einträge ohne Quelle sind sonst schwer zu finden: sie sehen aus wie
        // alle anderen, nur ohne Bild.
        if ($type === 'offen') {
            $where[] = "(i.metadata_id IS NULL OR i.metadata_id = '')";
        }

        // Einträge ganz ohne Folge.
        //
        // Bei einer Serie legt erst der Metadatenabgleich die Folgen an.
        // Findet er nichts — die Quelle kennt den Titel nicht, der Abruf
        // scheitert —, bleibt der Eintrag ohne eine einzige Einheit stehen.
        // «In Bearbeitung» rechnet aber über Einheiten: ohne sie erzeugt der
        // Eintrag dort keine Zeile, in keinem der Abschnitte. Er ist
        // überwacht, es wird nie nach ihm gesucht, und nichts sagt das.
        if ($type === 'ohne-folgen') {
            $where[] = 'NOT EXISTS (SELECT 1 FROM media_unit u WHERE u.item_id = i.id)';
        }

        // Was noch im Zulauf ist, gehört nicht in den Bestand: der Eintrag
        // existiert nur als Ziel des Imports und hätte sonst nichts vorzuweisen
        // als seinen Namen. Unsichtbar wird er deshalb trotzdem nicht — unter
        // «im Zulauf» steht er, und in der Warteschlange ohnehin.
        $where[] = $type === 'zulauf' ? 'i.im_zulauf = 1' : 'i.im_zulauf = 0';

        /*
         * Sortiert wird in der Datenbank, nicht in PHP: die Reihenfolge muss
         * vor dem LIMIT feststehen, sonst sortiert die Seite nur sich selbst.
         *
         * «size» und «missing» standen hier auf `size_on_disk` und
         * `unit_count - have_count` — Namen, die es in dieser Abfrage nicht
         * mehr gibt. Sie stammen aus der Zeit, als die Unterabfragen noch im
         * SELECT standen; beim Umbau auf Blaetterung sind sie nach
         * `mitKennzahlen()` gewandert, das aber erst nach der Abfrage laeuft.
         * Beide Sortierungen antworteten seitdem mit «Unknown column» und
         * einer Fehlerseite. Deshalb hier ausgeschrieben.
         *
         * Fehlbestand zaehlt wie `mitKennzahlen()`: nur Folgen, deren
         * Sendetermin vorbei ist. Was noch gar nicht gelaufen ist, fehlt
         * nicht.
         */
        $order = match ($sort) {
            'added'   => 'i.added_at DESC',
            'size'    => '(SELECT COALESCE(SUM(f.size), 0) FROM media_file f
                            WHERE f.item_id = i.id) DESC, i.sort_title ASC',
            'missing' => '(SELECT COUNT(*) FROM media_unit u
                       LEFT JOIN unit_file uf ON uf.unit_id = u.id
                           WHERE u.item_id = i.id AND uf.file_id IS NULL
                             AND (u.air_date IS NULL OR u.air_date <= CURDATE())) DESC,
                          i.sort_title ASC',
            default   => 'i.sort_title ASC',
        };

        // Erst zaehlen, dann nur die eine Seite holen. Ohne Grenze berechnet
        // die Datenbank die Unterabfragen fuer jede einzelne Zeile; bei
        // tausend Titeln kostet dieselbe Ansicht das Zwanzigfache.
        $pager = new Pager(
            (int) $this->database->scalar(
                'SELECT COUNT(*) FROM media_item i WHERE ' . implode(' AND ', $where),
                $params
            ),
            (int) $this->param('seite', '1'),
            $view === 'poster' ? 60 : 100
        );

        $items = $this->database->all(
            'SELECT i.id, i.media_type, i.title, i.year, i.monitored, i.status, i.images, i.overview,
                    p.name AS profile
               FROM media_item i
               JOIN quality_profile p ON p.id = i.quality_profile_id
              WHERE ' . implode(' AND ', $where) . '
           ORDER BY ' . $order . '
              LIMIT ' . $pager->proSeite . ' OFFSET ' . $pager->versatz,
            $params
        );

        $items = $this->mitKennzahlen($items);

        return $this->render('library.twig', [
            'nav'    => 'library',
            'items'  => $items,
            'pager'  => $pager,
            'type'   => $type,
            'search' => $search,
            'view'   => $view,
            'sort'   => $sort,
        ]);
    }

    public function detail(array $params): string
    {
        $item = $this->database->one('SELECT * FROM media_item WHERE id = ?', [(int) $params['id']]);

        if ($item === null) {
            http_response_code(404);

            return $this->render('error.twig', ['nav' => '', 'code' => 404, 'message' => 'Diesen Eintrag gibt es nicht.']);
        }

        $profile = $this->database->one('SELECT * FROM quality_profile WHERE id = ?', [$item['quality_profile_id']]);

        // Die gezeigte Staffel steht vor der Abfrage fest: nur ihre Folgen
        // brauchen die Medienangaben. Ohne Angabe die letzte, wie bisher.
        $selected = $this->param('staffel');
        $selected = $selected === ''
            ? (int) $this->database->scalar(
                'SELECT COALESCE(MAX(g.number), 0) FROM media_unit u
              LEFT JOIN media_group g ON g.id = u.group_id WHERE u.item_id = ?',
                [(int) $item['id']]
            )
            : (int) $selected;

        // Am Telefon und am Fernseher zeigt die Detailseite keine Medienangaben.
        $ohneMedien = \App\Web\Anfrage::istHandy() || \App\Web\Anfrage::istTv();
        $units      = $this->unitsWithState((int) $item['id'], $ohneMedien ? null : $selected);

        $seasons = [];

        foreach ($units as $unit) {
            $seasons[(int) ($unit['season'] ?? 0)][] = $unit;
        }

        ksort($seasons);

        $leute = json_decode((string) ($item['people'] ?? ''), true);

        return $this->render('media.twig', [
            // Aufbereitet statt roh: eine Vorlage soll anzeigen, nicht JSON
            // auspacken.
            'wertungen' => $this->wertungen($item['ratings'] ?? null),
            // Jede Person fuehrt zu ihrer Darstellerseite, mit der Zahl der
            // Titel, in denen sie schon im Bestand mitspielt.
            'besetzung' => $this->besetzungMitWegen(
                is_array($leute) ? ($leute['cast'] ?? []) : [],
                ['eintrag' => (int) $item['id']]
            ),
            'mannschaft' => is_array($leute) ? ($leute['crew'] ?? []) : [],
            // Fuer die Rueckfrage beim Loeschen: ohne die Zahl weiss der
            // Benutzer nicht, was er gerade wegwirft.
            'dateien_gesamt' => (int) $this->database->scalar(
                'SELECT COUNT(*) FROM media_file WHERE item_id = ?', [(int) $item['id']]
            ),
            'reihe'    => $this->reihe($item),
            'auswahl_wartet' => $this->auswahlWartet((int) $item['id']),
            'nav'      => 'library',
            'item'     => $item,
            'profile'  => $profile,
            'profile_alle' => $this->database->all(
                'SELECT id, name FROM quality_profile ORDER BY name'
            ),
            'seasons'  => $seasons,
            'selected' => $selected,
            'units'    => $units,
            'genres'   => json_decode((string) ($item['genres'] ?? '[]'), true) ?: [],
            'history'  => $this->database->all(
                'SELECT h.*, q.title AS quality FROM history h
              LEFT JOIN quality_definition q ON q.quality_id = h.quality_id
                  WHERE h.item_id = ? ORDER BY h.occurred_at DESC LIMIT 20',
                [(int) $item['id']]
            ),
        ]);
    }

    /**
     * Wartet eine Staffelauswahl auf ihren naechsten Versuch? Dann um wann.
     *
     * Antwortete die Metadatenquelle beim Aufnehmen nicht, gibt es noch keine
     * Folgenliste, und die Seite sagte nur «Noch keine Folgen bekannt». Dass
     * Foyer es gleich noch einmal versucht und die Auswahl dann uebernimmt,
     * stand nur im Protokoll.
     */
    private function auswahlWartet(int $itemId): ?string
    {
        $um = $this->database->scalar(
            "SELECT DATE_FORMAT(MIN(queued_at), '%H:%i') FROM command
              WHERE name = 'RefreshMetadata' AND status = 'queued'
                AND JSON_VALUE(body, '$.item_id') = ? AND JSON_EXISTS(body, '$.versuch') = 1",
            [$itemId]
        );

        return $um === null ? null : (string) $um;
    }

    /**
     * Die Bedingung, nach der eine Einheit als fehlend gilt.
     *
     * NOT EXISTS statt LEFT JOIN mit IS NULL: die Datenbank kann die Suche
     * beim ersten Treffer abbrechen, statt alle Verknuepfungen zu bilden.
     */
    public const FEHLT = 'u.monitored = 1 AND i.monitored = 1
                          AND (u.air_date IS NULL OR u.air_date <= CURDATE())
                          AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)';

    /**
     * Was noch auf seinen Termin wartet.
     *
     * Spiegelbild von FEHLT: dieselbe Lage, nur der Sendetermin liegt noch
     * vorn. Diese Zeilen bewusst aus der Hauptliste herauszuhalten ist
     * richtig — bei einer laufenden Serie waeren es sonst alle kuenftigen
     * Folgen, und die verdeckten das, woran man wirklich etwas tun kann.
     *
     * Nur unsichtbar duerfen sie nicht sein. Wer im Kalender auf «+» drueckt,
     * merkt sich damit ausschliesslich Kuenftiges vor: der Knopf quittiert
     * mit einem Haken, und danach stand der Titel auf «In Bearbeitung»
     * nirgends. Er war im Bestand, er war im Kalender, aber die Seite, die
     * zeigen soll was ansteht, schwieg. Wie bei den pausierten Eintraegen
     * gilt: nichts zu tun ist eine Entscheidung, und sie gehoert begruendet.
     */
    public const KOMMEND = 'u.monitored = 1 AND i.monitored = 1
                          AND u.air_date > CURDATE()
                          AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)';

    /**
     * Dasselbe, aber pausiert.
     *
     * Wer einen Eintrag pausiert, nimmt ihn aus der Suche — und damit aus
     * dieser Liste. Er verschwindet dann vollstaendig: keine Datei, kein
     * Eintrag, kein Hinweis. Man sieht nur, dass nichts passiert, und findet
     * nirgends heraus warum. Genau dieser Fall hat einen halben Abend
     * gekostet.
     *
     * Ohne Ruecksicht auf den Termin, und das mit Absicht. Frueher stand hier
     * dieselbe Datumsbedingung wie in FEHLT — eine pausierte Folge mit einem
     * Termin in der Zukunft passte damit weder hierher noch zu KOMMEND, denn
     * das verlangt `monitored = 1`. Sie fiel zwischen beide Listen und war
     * auf der ganzen Seite nicht zu finden. Fuer diese Ansicht spielt das
     * Datum ohnehin keine Rolle: gezeigt wird, was nicht gesucht wird, und
     * pausiert ist pausiert, ob der Termin vorbei ist oder nicht.
     *
     * Was verworfen wurde, steht dagegen nirgends mehr. «Pausiert» ist ein
     * Schalter, «verworfen» eine Entscheidung. Wer von einer Serie nur die
     * letzte Staffel will, hat die uebrigen nicht pausiert, sondern abgelehnt
     * — und will darueber keine Auskunft mehr. Deshalb faellt Verworfenes aus
     * allen drei Listen heraus, und der Test ueber ihre Vollstaendigkeit
     * nimmt es ausdruecklich aus. Der Weg zurueck fuehrt ueber die
     * Staffelauswahl auf der Detailseite.
     */
    public const PAUSIERT = '(u.monitored = 0 OR i.monitored = 0)
                          AND u.verworfen = 0
                          AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)';

    /**
     * Die Seite zu einem Termin, den es im Bestand noch nicht gibt.
     *
     * Im Kalender liess sich ein solcher Eintrag nur vormerken — anklicken
     * ging nicht, weil es keine Seite gab, auf die man haette zeigen koennen.
     * Man sah ein Poster, einen Titel und ein Datum und musste blind
     * entscheiden.
     *
     * Gezeigt wird, was Foyer ohnehin schon hat: Beschreibung, beide Termine,
     * Poster. Nichts wird dafuer bei TMDB nachgeladen; die Angaben stehen
     * seit dem naechtlichen Abruf in der Tabelle.
     *
     * @param array<string, string> $params
     */
    public function vorschau(array $params): string
    {
        $tmdbId = (int) $params['id'];

        // Termine gibt es nur fuer das, was demnaechst erscheint.
        //
        // Anfangs war das die einzige Quelle dieser Seite — sie war ja fuer den
        // Kalender gebaut. Seit die Reihen auf sie verweisen, kommt man aber
        // auch bei einem Film von 2015 hier heraus, und der hat keinen Termin
        // mehr. Das gab einen 404 fuer einen Film, den es sehr wohl gibt.
        $termine = $this->database->all(
            'SELECT release_type, release_date, title, original_title, overview, poster_path
               FROM upcoming_release WHERE tmdb_id = ? ORDER BY release_date ASC',
            [$tmdbId]
        );

        // Steht der Film inzwischen im Bestand, gehoert der Benutzer dorthin
        // und nicht auf eine Vorschau.
        $eintrag = $this->database->one(
            "SELECT id FROM media_item WHERE media_type = 'movie' AND tmdb_id = ?",
            [$tmdbId]
        );

        if ($eintrag !== null) {
            return $this->redirect('/eintrag/' . (int) $eintrag['id']);
        }

        // Was der naechtliche Abruf mitbringt, reicht fuer Titel, Termin und
        // Poster — mehr steht in der Tabelle nicht. Besetzung, Laufzeit,
        // Genres und Freigabe kommen deshalb aus dem Filmabruf, zwischen-
        // gespeichert, damit nicht jeder Aufruf bei TMDB anklopft.
        $details = $this->filmdetails($tmdbId);

        // Weiss weder TMDB noch die Terminliste etwas, gibt es diesen Film
        // wirklich nicht. Es sei denn, TMDB wurde gar nicht gefragt, weil es
        // eben nicht antwortete: dann ist «gibt es nicht» die falsche Auskunft.
        if ($details === null && $termine === []) {
            $pausiert = $this->tmdbPausiert();
            http_response_code($pausiert ? 503 : 404);

            return $this->render('error.twig', ['nav' => 'calendar', 'code' => $pausiert ? 503 : 404,
                'message' => $pausiert
                    ? 'TMDB antwortet gerade nicht. In ein paar Minuten noch einmal versuchen.'
                    : 'Zu dieser Kennung findet Foyer keinen Film.']);
        }

        $leute = $details['people'] ?? [];

        return $this->render('vorschau.twig', [
            'nav'     => 'calendar',
            'tmdb_id' => $tmdbId,
            'titel'   => (string) ($details['title'] ?? $termine[0]['title'] ?? 'Unbekannt'),
            'original' => (string) ($termine[0]['original_title'] ?? ''),
            // Die Beschreibung aus dem Filmabruf ist die vollstaendigere; die
            // aus der Terminliste ist oft nur ein Anriss.
            'text'    => (string) ($details['overview'] ?? $termine[0]['overview'] ?? ''),
            'bild'    => ($pfad = $termine[0]['poster_path'] ?? $details['poster'] ?? null) === null
                ? null
                : 'https://image.tmdb.org/t/p/w500' . $pfad,
            // Steht ein Termin an, wird er genannt; ist der Film laengst
            // erschienen, das Datum.
            'termine' => $termine === []
                ? ($details['erschienen'] === null ? [] : [[
                    'art'   => 'Erschienen',
                    'datum' => (string) $details['erschienen'],
                ]])
                : array_map(static fn (array $t): array => [
                    'art'   => (int) $t['release_type'] === \App\Metadata\Neuerscheinung::KINO ? 'Kinostart' : 'Digital verfügbar',
                    'datum' => (string) $t['release_date'],
                ], $termine),
            // Ohne Termin gibt es nichts vorzumerken — dann wird aufgenommen.
            'kommt_noch' => $termine !== [],
            'laufzeit'      => (int) ($details['runtime'] ?? 0),
            'genres'        => $details['genres'] ?? [],
            'freigabe'      => $details['certification'] ?? null,
            'wertung'       => $details['wertung'] ?? null,
            'sprache'       => $details['sprache'] ?? null,
            'besetzung'     => $this->besetzungMitWegen($leute['cast'] ?? [], ['film' => $tmdbId]),
            'mannschaft'    => $leute['crew'] ?? [],
            // Auch hier die Reihe: gerade bei einem angekuendigten Teil ist die
            // Frage «gehoert das zu etwas, das ich schon habe» die erste.
            'reihe'         => $this->reihe([
                'collection_id'   => $details['reihe']['id'] ?? null,
                'collection_name' => $details['reihe']['name'] ?? null,
            ]),
            'unvollstaendig' => $details === null,
        ]);
    }

    /**
     * Die Besetzung fuer die Vorlage.
     *
     * Das Bild als fertige Adresse (Plex und TMDB legen ihre Bilder an ganz
     * verschiedenen Orten ab), der Weg zur Darstellerseite und wie viele
     * Titel dieser Person schon im Bestand stehen — eine Abfrage fuer alle,
     * ueber den Index auf media_person. Ohne TMDB-Nummer, etwa bei Plex als
     * Quelle, fuehrt der Name dorthin (darstellerFinden).
     *
     * @param array<mixed> $leute
     * @param array<string, int> $woher «eintrag» oder «film», fuer die Suche nach dem Namen
     * @return list<array<string, mixed>>
     */
    private function besetzungMitWegen(array $leute, array $woher): array
    {
        $leute   = array_values(array_filter($leute, 'is_array'));
        $nummern = array_values(array_unique(array_filter(array_map(
            static fn (array $p): int => (int) ($p['id'] ?? 0),
            $leute
        ))));
        /** @var array<int, int> $zahlen */
        $zahlen  = [];

        if ($nummern !== []) {
            foreach ($this->database->all(
                'SELECT person_id, COUNT(*) AS anzahl FROM media_person WHERE person_id IN ('
                . implode(',', array_fill(0, count($nummern), '?')) . ') GROUP BY person_id',
                $nummern
            ) as $zeile) {
                $zahlen[(int) $zeile['person_id']] = (int) $zeile['anzahl'];
            }
        }

        return array_map(function (array $person) use ($zahlen, $woher): array {
            $nummer = (int) ($person['id'] ?? 0);
            $rolle  = is_string($person['rolle'] ?? null) ? $person['rolle'] : null;

            return [
                ...$person,
                // «(voice)» wie auf der Darstellerseite als «(Stimme)». Was dort
                // keine Rolle ist («Self»), bleibt hier stehen, wie es kam.
                'rolle'  => $rolle === null ? null : (\App\Metadata\TmdbClient::figur($rolle) ?: $rolle),
                'bild'   => $this->bildUrl($person['bild'] ?? null, 'w185'),
                'href'   => $nummer > 0
                    ? '/darsteller/' . $nummer
                    : '/darsteller?' . http_build_query(['name' => (string) ($person['name'] ?? '')] + $woher),
                'anzahl' => $zahlen[$nummer] ?? 0,
            ];
        }, $leute);
    }

    /**
     * Alle Filme und Serien einer Person, und was davon im Bestand ist.
     *
     * Die Filmografie kommt von TMDB und liegt eine Woche im Zwischenspeicher
     * (darstellerdaten). Antwortet TMDB nicht, zeigt die Seite, was Foyer
     * selbst weiss: die Titel aus dem Bestand, in denen die Person mitspielt.
     * Erst wenn es auch das nicht gibt, kommt eine Fehlerseite.
     *
     * Filtern, Sortieren und die Ansicht wechseln geschieht im Browser: alle
     * Titel stehen ohnehin in der Seite, und ein Neuladen fuer jeden Klick
     * holte nur dieselben Daten noch einmal.
     *
     * @param array<string, string> $params
     */
    public function darsteller(array $params): string
    {
        $id = (int) $params['id'];

        ['daten' => $daten, 'grund' => $grund] = $id > 0
            ? $this->darstellerdaten($id)
            : ['daten' => null, 'grund' => 'unbekannt'];
        $lokal = $id > 0 ? $this->darstellerImBestand($id) : [];

        if ($daten === null && $lokal === []) {
            $code = $grund === 'unbekannt' ? 404 : 503;
            http_response_code($code);

            return $this->render('error.twig', ['nav' => 'library', 'code' => $code, 'message' => match ($grund) {
                'unbekannt' => 'Diese Person kennt TMDB nicht.',
                'ohne_tmdb' => 'Die Darstellerseite braucht einen TMDB-Schlüssel (Einstellungen, Metadaten).',
                default     => 'TMDB antwortet gerade nicht, und im Bestand spielt diese Person nirgends mit. '
                             . 'Später noch einmal versuchen.',
            }]);
        }

        // Ohne TMDB das, was im Bestand steht. Mit TMDB kommt es dazu, falls
        // ein Titel dort fehlt: der Bestand weiss es dann besser.
        $person = $daten ?? [
            'id' => $id, 'name' => (string) $lokal[0]['name'], 'geschlecht' => 0,
            'geboren' => null, 'gestorben' => null, 'ort' => null, 'bereich' => null,
            'biografie' => null, 'biografie_sprache' => null, 'bild' => $lokal[0]['bild'], 'titel' => [],
        ];
        $titel  = $person['titel'];
        $schon  = [];

        foreach ($titel as $t) {
            $schon[$t['art'] . ':' . $t['tmdb_id']] = true;
        }

        foreach ($lokal as $zeile) {
            $art = (string) $zeile['media_type'];

            if ((int) $zeile['tmdb_id'] <= 0 || isset($schon[$art . ':' . $zeile['tmdb_id']])) {
                continue;
            }

            $bilder  = json_decode((string) ($zeile['images'] ?? ''), true);
            $titel[] = [
                'art' => $art, 'tmdb_id' => (int) $zeile['tmdb_id'], 'title' => (string) $zeile['title'],
                'year' => $zeile['year'] === null ? null : (int) $zeile['year'], 'datum' => null,
                'rolle' => $zeile['rolle'], 'folgen' => null,
                'poster' => is_array($bilder) ? ($bilder['poster'] ?? null) : null, 'beliebtheit' => 0.0,
                // Aus den ersten zehn der Besetzung: nie ein kleiner Auftritt.
                'klein' => false,
            ];
        }

        $zustaende = (new \App\Library\Bestandsabgleich($this->database))->zustaende(array_map(
            static fn (array $t): array => ['art' => $t['art'], 'tmdb_id' => (int) $t['tmdb_id'],
                'title' => $t['title'], 'year' => $t['year']],
            $titel
        ));

        $liste = [];

        foreach ($titel as $t) {
            $stand = $zustaende[$t['art'] . ':' . $t['tmdb_id']] ?? ['zustand' => 'fehlt', 'item_id' => null];

            $liste[] = [
                ...$t,
                'zustand' => $stand['zustand'],
                'item_id' => $stand['item_id'],
                'poster'  => $this->bildUrl($t['poster'], 'w342'),
                // Der TMDB-Pfad selbst, fuer «+ anfragen»: der Antrag speichert
                // ihn so, wie ihn die Suche liefert.
                'poster_pfad' => is_string($t['poster']) ? $t['poster'] : '',
                // Im Bestand zum Eintrag, ein Film sonst zur Vorschau. Fuer
                // eine Serie ausserhalb des Bestands gibt es keine Seite.
                'href'    => match (true) {
                    $stand['item_id'] !== null => '/eintrag/' . $stand['item_id'],
                    $t['art'] === 'movie'      => '/vorschau/' . $t['tmdb_id'],
                    default                    => null,
                },
                'jahrzehnt' => $t['year'] === null ? 'Ohne Termin' : (intdiv((int) $t['year'], 10) * 10) . 'er',
                'klein'     => (bool) ($t['klein'] ?? false),
            ];
        }

        // Die Zahlen gelten den eigentlichen Rollen; kleine Auftritte stehen
        // erst auf Wunsch da (Schalter «Kurzauftritte»), und das Skript
        // zaehlt dann um.
        $haupt  = array_values(array_filter($liste, static fn (array $t): bool => !$t['klein']));
        $zaehle = static fn (callable $wer): int => count(array_filter($haupt, $wer));
        $prefs  = (new \App\Web\Preferences($this->database))->forUser($this->auth->user());

        return $this->render('darsteller.twig', [
            'nav'       => 'library',
            'person'    => $this->personAnsicht($person),
            'titel'     => $liste,
            'zahlen'    => [
                'alle'      => count($haupt),
                'filme'     => $zaehle(static fn (array $t): bool => $t['art'] === 'movie'),
                'serien'    => $zaehle(static fn (array $t): bool => $t['art'] === 'series'),
                'vorhanden' => $zaehle(static fn (array $t): bool => $t['zustand'] === 'vorhanden'),
                'fehlt'     => $zaehle(static fn (array $t): bool => $t['zustand'] !== 'vorhanden'),
                'klein'     => count($liste) - count($haupt),
            ],
            // Dieselbe Ansicht wie im Bestand.
            'ansicht'   => (string) $prefs['view'] === 'list' ? 'liste' : 'poster',
            'nur_bestand' => $daten === null,
            'staffelwahl' => (string) $this->config->setting('plex_watchlist_staffeln', 'erste'),
        ]);
    }

    /**
     * Fuehrt von einem Namen zur Darstellerseite.
     *
     * Fuer die Besetzung ohne TMDB-Nummer: Eintraege von vor 0.8.14, bis der
     * Metadatenabgleich sie nachgetragen hat, und alles, was Plex beschreibt.
     * Der Reihe nach, vom Billigsten zum Teuersten: wer unter diesem Namen
     * schon im Bestand verzeichnet ist; die Besetzung des Films oder der Serie,
     * von der man kommt, bei TMDB; zuletzt die Personensuche dort, die nur
     * einen eindeutigen Treffer gelten laesst.
     */
    public function darstellerFinden(): string
    {
        $name = mb_substr(trim($this->param('name')), 0, 255);

        if ($name === '') {
            http_response_code(404);

            return $this->render('error.twig', ['nav' => 'library', 'code' => 404, 'message' => 'Es fehlt der Name.']);
        }

        $bekannt = $this->database->all('SELECT DISTINCT person_id FROM media_person WHERE name = ? LIMIT 2', [$name]);

        if (count($bekannt) === 1) {
            return $this->redirect('/darsteller/' . (int) $bekannt[0]['person_id']);
        }

        $eintrag = (int) $this->param('eintrag');
        $zeile   = $eintrag > 0
            ? $this->database->one('SELECT media_type, tmdb_id FROM media_item WHERE id = ?', [$eintrag])
            : null;
        $film    = (int) $this->param('film') ?: (($zeile['media_type'] ?? '') === 'movie' ? (int) $zeile['tmdb_id'] : 0);
        $leute   = [];

        if ($film > 0) {
            $leute = $this->filmdetails($film)['people']['cast'] ?? [];
        } elseif (($zeile['media_type'] ?? '') === 'series' && (int) $zeile['tmdb_id'] > 0
            && ($tmdb = $this->tmdbFuerDieSeite()) !== null
        ) {
            try {
                $leute = $tmdb->series((string) $zeile['tmdb_id'])->people['cast'] ?? [];
                $this->tmdbErreicht();
            } catch (\App\Metadata\EintragUnbekannt) {
            } catch (\Throwable) {
                $this->tmdbPause();
            }
        }

        foreach ($leute as $person) {
            if (is_array($person) && (int) ($person['id'] ?? 0) > 0
                && mb_strtolower((string) ($person['name'] ?? '')) === mb_strtolower($name)
            ) {
                return $this->redirect('/darsteller/' . (int) $person['id']);
            }
        }

        $tmdb = $this->tmdbFuerDieSeite();

        if ($tmdb !== null) {
            try {
                $treffer = $tmdb->personSuchen($name);
                $this->tmdbErreicht();
                $nummer = \App\Metadata\TmdbClient::besterTreffer($treffer, $name);

                if ($nummer !== null) {
                    return $this->redirect('/darsteller/' . $nummer);
                }

                http_response_code(404);

                return $this->render('error.twig', ['nav' => 'library', 'code' => 404,
                    'message' => sprintf('Zu «%s» findet TMDB niemanden eindeutig.', $name)]);
            } catch (\Throwable) {
                $this->tmdbPause();
            }
        }

        http_response_code(503);

        return $this->render('error.twig', ['nav' => 'library', 'code' => 503,
            'message' => sprintf('Für «%s» braucht Foyer TMDB, und TMDB antwortet gerade nicht.', $name)]);
    }

    /**
     * Die Filmografie neu holen: den Zwischenspeicher verwerfen.
     *
     * @param array<string, string> $params
     */
    public function darstellerAuffrischen(array $params): string
    {
        $this->darfAendern('manager');

        $datei = $this->darstellerAblage((int) $params['id']);

        if (is_file($datei)) {
            @unlink($datei);
        }

        return $this->json(['status' => 'verworfen']);
    }

    /**
     * Poster fuer Entdecken nachladen, je Werk einmal (siehe PosterSuche).
     *
     * Die Trefferliste steht schon; was sie an Postern noch nicht kannte,
     * fragt der Browser hier in kleinen Schueben nach. Antwort je Werk: die
     * Bildadresse, false fuer «keins», null fuer «gerade nicht zu sagen»
     * (TMDB pausiert oder stumm). Antragsteller duerfen das wie die Suche
     * selbst; mehr als zwoelf Werke auf einmal nimmt die Seite nicht an.
     *
     * Seit 0.8.17 dazu unter «angaben» Titel und Jahr, wo TMDB oder der
     * Bestand sie kennen: der Kopf eines Werkblocks ersetzt damit den Namen
     * aus dem Release. Die Bildgroesse ist dieselbe wie die der Seite.
     */
    public function entdeckenPoster(): string
    {
        $this->requireCsrf();

        $werke = [];

        foreach (array_slice(is_array($_POST['werke'] ?? null) ? $_POST['werke'] : [], 0, 12) as $roh) {
            $schluessel = is_array($roh) ? (string) ($roh['schluessel'] ?? '') : '';

            if (preg_match('/^w[0-9a-f]{12}$/', $schluessel) !== 1) {
                continue;
            }

            $zahl = static fn (mixed $wert): ?int => is_numeric($wert) && (int) $wert > 0 ? (int) $wert : null;
            $jahr = $zahl($roh['jahr'] ?? null);

            $werke[$schluessel] = [
                'art'     => ($roh['art'] ?? '') === 'series' ? 'series' : 'movie',
                'titel'   => mb_substr(trim((string) ($roh['titel'] ?? '')), 0, 200),
                'jahr'    => $jahr !== null && $jahr >= 1870 && $jahr <= 2100 ? $jahr : null,
                'tmdb_id' => $zahl($roh['tmdb_id'] ?? null),
                'imdb_id' => is_string($roh['imdb_id'] ?? null) && preg_match('/^tt\d{5,10}$/', $roh['imdb_id']) === 1
                    ? $roh['imdb_id'] : null,
                'tvdb_id' => $zahl($roh['tvdb_id'] ?? null),
                'item_id' => null,
            ];
        }

        if ($werke === []) {
            return $this->json(['error' => 'Es fehlen die Werke.'], 422);
        }

        $suche    = new \App\Metadata\PosterSuche($this->database, $this->tmdbFuerDieSeite(), dirname(__DIR__, 3) . '/var/cache');
        $gefunden = $suche->suchen($werke);

        if ($suche->gestoert()) {
            $this->tmdbPause();
        } elseif ($suche->gefragt()) {
            $this->tmdbErreicht();
        }

        $poster  = [];
        $groesse = \App\Web\Bildadresse::entdecken();

        foreach ($gefunden as $schluessel => $pfad) {
            $poster[$schluessel] = is_string($pfad) ? $this->bildUrl($pfad, $groesse) : $pfad;
        }

        return $this->json(['poster' => $poster, 'angaben' => (object) $suche->angaben()]);
    }

    private function darstellerAblage(int $id): string
    {
        return dirname(__DIR__, 3) . '/var/cache/person-' . $id . '.json';
    }

    /**
     * Person und Filmografie von TMDB, eine Woche zwischengespeichert.
     *
     * Wie die Reihe: nicht laenger, weil neue Rollen angekuendigt werden;
     * nicht kuerzer, weil sonst jeder Seitenaufruf bei TMDB anklopft.
     *
     * @return array{daten: ?array<string, mixed>, grund: ?string}
     */
    private function darstellerdaten(int $id): array
    {
        $ablage = $this->darstellerAblage($id);

        if (is_file($ablage) && filemtime($ablage) > time() - 7 * 86400) {
            $gespeichert = json_decode((string) file_get_contents($ablage), true);

            // Eine Ablage von vor 0.8.15 kennt «klein» nicht: dann neu holen.
            if (is_array($gespeichert) && isset($gespeichert['titel'])
                && (int) ($gespeichert['stand'] ?? 1) === \App\Metadata\TmdbClient::PERSON_STAND
            ) {
                return ['daten' => $gespeichert, 'grund' => null];
            }
        }

        if ((string) $this->config->setting('tmdb_api_key', '') === '') {
            return ['daten' => null, 'grund' => 'ohne_tmdb'];
        }

        $tmdb = $this->tmdbFuerDieSeite();

        if ($tmdb === null) {
            return ['daten' => null, 'grund' => 'stoerung'];
        }

        try {
            $daten = $tmdb->person($id);
            $this->tmdbErreicht();
        } catch (\App\Metadata\EintragUnbekannt) {
            return ['daten' => null, 'grund' => 'unbekannt'];
        } catch (\Throwable) {
            $this->tmdbPause();

            return ['daten' => null, 'grund' => 'stoerung'];
        }

        @file_put_contents($ablage, json_encode($daten, JSON_UNESCAPED_UNICODE), LOCK_EX);

        return ['daten' => $daten, 'grund' => null];
    }

    /**
     * Wo die Person im Bestand mitspielt, aus media_person.
     *
     * @return list<array<string, mixed>>
     */
    private function darstellerImBestand(int $id): array
    {
        return $this->database->all(
            'SELECT p.name, p.rolle, p.bild, i.id AS item_id, i.media_type, i.title, i.year, i.tmdb_id, i.images
               FROM media_person p
               JOIN media_item i ON i.id = p.item_id
              WHERE p.person_id = ?
           ORDER BY i.year DESC, i.title',
            [$id]
        );
    }

    /**
     * Was die Vorlage ueber die Person braucht, fertig formuliert.
     *
     * @param array<string, mixed> $person
     * @return array<string, mixed>
     */
    private function personAnsicht(array $person): array
    {
        $bereiche = [
            'Acting' => 'Schauspiel', 'Directing' => 'Regie', 'Writing' => 'Drehbuch',
            'Production' => 'Produktion', 'Sound' => 'Musik', 'Camera' => 'Kamera',
            'Editing' => 'Schnitt', 'Art' => 'Ausstattung', 'Costume & Make-Up' => 'Kostüm und Maske',
            'Visual Effects' => 'Effekte', 'Lighting' => 'Licht', 'Crew' => 'Crew',
        ];
        $geboren   = self::datumAusTmdb($person['geboren'] ?? null);
        $gestorben = self::datumAusTmdb($person['gestorben'] ?? null);
        $alter     = $geboren === null ? null : $geboren->diff($gestorben ?? new \DateTimeImmutable('today'))->y;

        return [
            'id'          => (int) $person['id'],
            'name'        => (string) $person['name'],
            'bezeichnung' => (int) ($person['geschlecht'] ?? 0) === 1 ? 'Darstellerin' : 'Darsteller',
            'bereich'     => $person['bereich'] === null ? null : ($bereiche[$person['bereich']] ?? $person['bereich']),
            'geboren'     => $geboren === null ? null : self::datumDeutsch($geboren),
            'ort'         => $person['ort'] ?? null,
            'gestorben'   => $gestorben === null ? null : self::datumDeutsch($gestorben),
            'alter'       => $alter,
            'biografie'   => $person['biografie'] ?? null,
            'biografie_sprache' => $person['biografie_sprache'] ?? null,
            'bild'        => $this->bildUrl($person['bild'] ?? null, 'h632'),
            'tmdb'        => 'https://www.themoviedb.org/person/' . (int) $person['id'],
        ];
    }

    private static function datumAusTmdb(mixed $wert): ?\DateTimeImmutable
    {
        if (!is_string($wert) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $wert) !== 1) {
            return null;
        }

        $datum = \DateTimeImmutable::createFromFormat('!Y-m-d', $wert);

        return $datum === false ? null : $datum;
    }

    private static function datumDeutsch(\DateTimeImmutable $datum): string
    {
        $monate = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August',
            'September', 'Oktober', 'November', 'Dezember'];

        return $datum->format('j') . '. ' . $monate[(int) $datum->format('n') - 1] . ' ' . $datum->format('Y');
    }

    /**
     * Ein TMDB-Zugang fuer Abrufe waehrend des Seitenaufbaus — oder null.
     *
     * Die Detailseite fragt TMDB nach Reihe und Filmangaben, solange sie
     * nicht zwischengespeichert sind, und wartet auf die Antwort. Mit dem
     * Zeitlimit von dreissig Sekunden hing jede solche Seite, sobald TMDB
     * nicht antwortete, und belegte so lange einen FastCGI-Prozess. Jetzt
     * sind es fuenf Sekunden, und nach einem Fehlschlag wird eine Weile gar
     * nicht mehr gefragt: die Seite kommt dann ohne Reihe aus (tmdbPause).
     */
    private function tmdbFuerDieSeite(): ?\App\Metadata\TmdbClient
    {
        $schluessel = (string) $this->config->setting('tmdb_api_key', '');

        if ($schluessel === '' || $this->tmdbPausiert()) {
            return null;
        }

        return new \App\Metadata\TmdbClient(
            new \App\Core\HttpClient(5),
            $schluessel,
            (string) $this->config->setting('metadata_language', 'de-DE')
        );
    }

    /**
     * Merkt sich einen Fehlschlag (siehe tmdbFuerDieSeite).
     *
     * Die Pause waechst mit: eine Minute nach dem ersten Fehlschlag, doppelt
     * so lang, wenn TMDB auch danach nicht antwortet, hoechstens zehn
     * Minuten. In 0.8.12 waren es von Anfang an zehn: ein einziger Aussetzer
     * nahm allen Detailseiten fuer zehn Minuten die Reihe, auch wenn TMDB
     * Sekunden spaeter wieder da war. In der Datei steht die Dauer, ihr
     * Zeitstempel ist der Beginn.
     */
    private function tmdbPause(): void
    {
        $datei  = dirname(__DIR__, 3) . '/var/cache/tmdb-pause';
        $bisher = $this->tmdbPausendauer($datei);

        // Folgt der Fehlschlag gleich auf das Ende der letzten Pause, war
        // TMDB die ganze Zeit weg.
        $anschluss = $bisher > 0 && (int) @filemtime($datei) + $bisher + 120 >= time();

        @file_put_contents($datei, (string) ($anschluss ? min(600, $bisher * 2) : 60), LOCK_EX);
    }

    private function tmdbPausiert(): bool
    {
        $datei = dirname(__DIR__, 3) . '/var/cache/tmdb-pause';
        $dauer = $this->tmdbPausendauer($datei);

        return $dauer > 0 && (int) @filemtime($datei) > time() - $dauer;
    }

    /** TMDB hat geantwortet: die naechste Pause beginnt wieder bei einer Minute. */
    private function tmdbErreicht(): void
    {
        $datei = dirname(__DIR__, 3) . '/var/cache/tmdb-pause';

        if (is_file($datei)) {
            @unlink($datei);
        }
    }

    /** Sekunden; 0 ohne Pause. Eine leere Datei aus 0.8.12 gilt als eine Minute. */
    private function tmdbPausendauer(string $datei): int
    {
        // Innerhalb einer Anfrage kann die Datei eben erst geschrieben worden
        // sein; ein zwischengespeicherter Zeitstempel saehe das nicht.
        clearstatcache(true, $datei);

        if (!is_file($datei)) {
            return 0;
        }

        return max(60, (int) @file_get_contents($datei));
    }

    /**
     * Die Einzelheiten eines Films, den es im Bestand noch nicht gibt.
     *
     * Anders als bei einem Eintrag steht hier nichts in der Datenbank: der
     * Film ist ja nicht aufgenommen. Gefragt wird deshalb TMDB, und die
     * Antwort liegt drei Tage im Zwischenspeicher — Besetzung und Laufzeit
     * eines Films aendern sich nicht, und eine Seite, die bei jedem Aufruf
     * einen Netzabruf macht, ist bei einem Kalender mit vielen Terminen
     * schnell laestig.
     *
     * Antwortet TMDB nicht, faellt die Seite auf das zurueck, was der
     * naechtliche Abruf ohnehin mitgebracht hat. Sie darf daran nicht
     * scheitern.
     *
     * @return array<string, mixed>|null
     */
    private function filmdetails(int $tmdbId): ?array
    {
        $ablage = dirname(__DIR__, 3) . '/var/cache/film-' . $tmdbId . '.json';

        if (is_file($ablage) && filemtime($ablage) > time() - 3 * 86400) {
            $gespeichert = json_decode((string) file_get_contents($ablage), true);

            if (is_array($gespeichert)) {
                return $gespeichert;
            }
        }

        $tmdb = $this->tmdbFuerDieSeite();

        if ($tmdb === null) {
            return null;
        }

        try {
            $meta = $tmdb->movie((string) $tmdbId);
            $this->tmdbErreicht();
        } catch (\App\Metadata\EintragUnbekannt) {
            // Eine veraltete Kennung ist keine Stoerung: keine Pause.
            return null;
        } catch (\Throwable) {
            $this->tmdbPause();

            return null;
        }

        $details = [
            'title'         => $meta->title,
            'overview'      => $meta->overview,
            // Poster und Erscheinungsdatum, damit die Seite auch fuer einen
            // Film ohne Termin vollstaendig ist.
            'poster'        => $meta->images['poster'] ?? null,
            'erschienen'    => $meta->releaseDate,
            'runtime'       => $meta->runtime,
            'genres'        => $meta->genres,
            'certification' => $meta->certification,
            'sprache'       => $meta->originalLanguage,
            'people'        => $meta->people,
            'reihe'         => $meta->reihe,
            'wertung'       => $meta->ratings['tmdb']['value'] ?? null,
        ];

        @file_put_contents($ablage, json_encode($details, JSON_UNESCAPED_UNICODE));

        return $details;
    }

    /**
     * Die anderen Teile der Reihe, zu der dieser Film gehoert.
     *
     * Wer «Dorn» im Bestand hat, will meistens auch «Dorn: Part Two» — und
     * ohne diese Liste muesste er selbst darauf kommen, dass es ihn gibt.
     *
     * Zu jedem Teil steht dabei, woran man ist: im Bestand, vorgemerkt oder
     * noch gar nicht da. Sonst waere es nur eine Aufzaehlung, mit der man
     * nichts anfangen kann.
     *
     * Die Liste kommt von TMDB und wird eine Woche lang zwischengespeichert.
     * Nicht laenger, weil ein angekuendigter Teil dazukommen kann; nicht
     * kuerzer, weil sich sonst jeder Seitenaufruf einen Netzabruf leistet.
     *
     * @param array<string, mixed> $item
     * @return array{name: string, teile: list<array<string, mixed>>}|null
     */
    private function reihe(array $item): ?array
    {
        $reiheId = (int) ($item['collection_id'] ?? 0);

        // Steht dort nichts, heisst das nicht, dass es keine Reihe gibt.
        //
        // Die Zugehoerigkeit kommt aus dem Metadatenabgleich, und der laeuft
        // alle zwoelf Stunden. Ein Film, der vor der Einfuehrung der Reihen
        // aufgenommen wurde, hat sie also erst nach dem naechsten Lauf — bis
        // dahin fehlte das Band ohne jede Erklaerung.
        //
        // Deshalb wird hier einmal nachgefragt und das Ergebnis gleich
        // eingetragen: dieselbe Angabe, die der Abgleich spaeter ohnehin
        // schreiben wuerde, nur frueher.
        if ($reiheId <= 0
            && ($item['media_type'] ?? '') === 'movie'
            && (int) ($item['tmdb_id'] ?? 0) > 0
        ) {
            $details = $this->filmdetails((int) $item['tmdb_id']);
            $reiheId = (int) ($details['reihe']['id'] ?? 0);

            if ($reiheId > 0 && isset($item['id'])) {
                $this->database->execute(
                    'UPDATE media_item SET collection_id = ?, collection_name = ? WHERE id = ?',
                    [$reiheId, (string) ($details['reihe']['name'] ?? ''), (int) $item['id']]
                );

                $item['collection_name'] = $details['reihe']['name'] ?? '';
            }
        }

        if ($reiheId <= 0) {
            return null;
        }

        $teile = $this->reihenteile($reiheId);

        if ($teile === []) {
            return null;
        }

        // Was davon schon im Bestand steht. Eine Abfrage fuer alle Teile, nicht
        // eine je Teil.
        //
        // Gesucht wird ueber die TMDB-Nummer — aber nicht nur. Ein Eintrag, der
        // ueber Plex zugeordnet wurde, hat manchmal gar keine: Plex nennt
        // seinen eigenen Schluessel und nicht immer den von TMDB. Solche
        // Eintraege galten hier als «fehlt», obwohl die Datei danebenliegt, und
        // das Band bot an, etwas aufzunehmen, das man laengst hat.
        $kennungen = array_column($teile, 'tmdb_id');
        $platzhalter = implode(',', array_fill(0, count($kennungen), '?'));

        $bekannt = [];

        foreach ($this->database->all(
            "SELECT id, tmdb_id, monitored,
                    (SELECT COUNT(*) FROM media_file f WHERE f.item_id = i.id) AS dateien,
                    -- Laeuft gerade ein Download dazu? Nur laufende zaehlen;
                    -- ein importierter Auftrag bleibt in der Tabelle stehen.
                    (SELECT COUNT(*) FROM queue_item q
                      WHERE q.item_id = i.id
                        AND q.status NOT IN ('imported', 'failed')) AS laeuft
               FROM media_item i
              WHERE tmdb_id IN ($platzhalter) AND media_type = 'movie'",
            $kennungen
        ) as $zeile) {
            $bekannt[(int) $zeile['tmdb_id']] = $zeile;
        }

        // Der zweite Weg: ueber Titel und Jahr. Er greift nur fuer Teile, die
        // ueber die Nummer nicht gefunden wurden.
        $parser = new \App\Parser\ReleaseParser();

        foreach ($teile as $teil) {
            if (isset($bekannt[$teil['tmdb_id']]) || $teil['year'] === null) {
                continue;
            }

            $zeile = $this->database->one(
                "SELECT id, tmdb_id, monitored,
                        (SELECT COUNT(*) FROM media_file f WHERE f.item_id = i.id) AS dateien,
                        (SELECT COUNT(*) FROM queue_item q
                          WHERE q.item_id = i.id
                            AND q.status NOT IN ('imported', 'failed')) AS laeuft
                   FROM media_item i
                  WHERE media_type = 'movie' AND clean_title = ? AND year = ?",
                [$parser->normaliseForMatching((string) $teil['title']), (int) $teil['year']]
            );

            if ($zeile === null) {
                continue;
            }

            $bekannt[$teil['tmdb_id']] = $zeile;

            // Und die Nummer gleich nachtragen. Sie ist dieselbe, die der
            // Metadatenabgleich geschrieben haette, wenn seine Quelle sie
            // gekannt haette — beim naechsten Mal geht es dann ueber den
            // kurzen Weg, und die gezielte Suche beim Indexer profitiert auch.
            if ((int) ($zeile['tmdb_id'] ?? 0) <= 0) {
                $this->database->execute(
                    'UPDATE media_item SET tmdb_id = ? WHERE id = ? AND tmdb_id IS NULL',
                    [(int) $teil['tmdb_id'], (int) $zeile['id']]
                );
            }
        }

        foreach ($teile as $index => $teil) {
            $eintrag = $bekannt[$teil['tmdb_id']] ?? null;

            $teile[$index]['item_id'] = $eintrag === null ? null : (int) $eintrag['id'];
            // Vier Zustaende, und zwei davon sind «da»: was liegt und was
            // gerade kommt. Die beiden stehen in voller Farbe, der Rest
            // blasser — so sieht man mit einem Blick, was der Reihe noch
            // fehlt, ohne jede Kachel zu lesen.
            $teile[$index]['zustand'] = match (true) {
                $eintrag === null              => 'fehlt',
                (int) $eintrag['dateien'] > 0  => 'vorhanden',
                (int) $eintrag['laeuft'] > 0   => 'laedt',
                default                        => 'vorgemerkt',
            };
            $teile[$index]['bild'] = $teil['poster'] === null
                ? null
                : 'https://image.tmdb.org/t/p/w185' . $teil['poster'];
        }

        return ['name' => (string) ($item['collection_name'] ?? 'Reihe'), 'teile' => $teile];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function reihenteile(int $reiheId): array
    {
        $ablage = dirname(__DIR__, 3) . '/var/cache/reihe-' . $reiheId . '.json';

        if (is_file($ablage) && filemtime($ablage) > time() - 7 * 86400) {
            $gespeichert = json_decode((string) file_get_contents($ablage), true);

            if (is_array($gespeichert)) {
                return $gespeichert;
            }
        }

        $tmdb = $this->tmdbFuerDieSeite();

        if ($tmdb === null) {
            return [];
        }

        try {
            $teile = $tmdb->reihe($reiheId);
            $this->tmdbErreicht();
        } catch (\App\Metadata\EintragUnbekannt) {
            return [];
        } catch (\Throwable) {
            // Eine Detailseite darf nicht daran scheitern, dass TMDB gerade
            // nicht antwortet.
            $this->tmdbPause();

            return [];
        }

        @file_put_contents($ablage, json_encode($teile, JSON_UNESCAPED_UNICODE));

        return $teile;
    }

    /**
     * Was eine Aufwertung braucht: eine Datei ist da, aber die schlechtere.
     *
     * Dieselbe Rechnung, nach der die Aufwertungssuche sucht — sie steht in
     * {@see \App\Domain\Aufwertung} und nicht zweimal hier und dort.
     */
    public const UNTER_WUNSCH = 'u.monitored = 1 AND i.monitored = 1 AND '
        . \App\Domain\Aufwertung::NOETIG;

    /** Was von der Aufwertung ausgenommen wurde und sonst hier stuende. */
    public const AUFWERTUNG_AUS = \App\Domain\Aufwertung::ABGEWAEHLT;

    /** Ab hier wird nicht weitergezaehlt. Siehe fehlendeZaehlen(). */
    public const ZAEHLGRENZE = 5000;

    /** Wie viele Termine ein Kalendertag hoechstens mitgibt. */
    public const PRO_TAG = 12;

    /**
     * Zaehlt die fehlenden Einheiten, aber hoechstens bis zur Grenze.
     *
     * Eine vollstaendige Zaehlung ueber sechzigtausend Einheiten kostete
     * hundert Millisekunden — und lief zweimal, auf der Uebersicht und auf
     * «In Bearbeitung». Gedeckelt sind es zehn. Der Unterschied zwischen
     * «fuenftausend» und «sechzigtausend» aendert nichts an dem, was jemand
     * daraufhin tut; hundert Millisekunden auf jeder Seite schon.
     *
     * @return array{0:int, 1:bool} Anzahl und ob abgeschnitten wurde
     */
    public function fehlendeZaehlen(?string $bedingung = null): array
    {
        $grenze = self::ZAEHLGRENZE;

        // Gezaehlt wird, was auch gelistet wird. Vorher stand hier fest
        // self::FEHLT — in der Ansicht der pausierten Eintraege blaetterte
        // die Seite deshalb nach der Anzahl einer anderen Liste.
        $bedingung ??= self::FEHLT;

        $anzahl = (int) $this->database->scalar(
            'SELECT COUNT(*) FROM (
                SELECT 1 FROM media_unit u
                  JOIN media_item i ON i.id = u.item_id
                 WHERE ' . $bedingung . "
                 LIMIT $grenze
             ) x"
        );

        return [$anzahl, $anzahl >= $grenze];
    }

    /**
     * Keine Aufwertung mehr fuer diese Einheit.
     *
     * Ausdruecklich NICHT «nicht mehr ueberwacht» und erst recht kein Loeschen:
     * die Datei bleibt, der Eintrag bleibt, und verschwindet die Datei einmal,
     * wird sie weiterhin gesucht. Es hoert nur die Suche nach etwas Besserem
     * auf.
     *
     * @param array<string, string> $params
     */
    public function nichtAufwerten(array $params): string
    {
        return $this->aufwertungSetzen('u.id = ?', (int) $params['id'], false);
    }

    /**
     * Dasselbe fuer alle Einheiten eines Eintrags.
     *
     * Ohne das waeren es bei einer Serie mit zehn Staffeln zweihundert Klicks,
     * und niemand macht zweihundert Klicks.
     *
     * @param array<string, string> $params
     */
    public function eintragNichtAufwerten(array $params): string
    {
        return $this->aufwertungSetzen('u.item_id = ?', (int) $params['id'], false);
    }

    /** @param array<string, string> $params */
    public function eintragWiederAufwerten(array $params): string
    {
        return $this->aufwertungSetzen('u.item_id = ?', (int) $params['id'], true);
    }

    private function aufwertungSetzen(string $bedingung, int $id, bool $gewuenscht): string
    {
        $this->darfAendern('manager');

        $betroffen = $this->database->execute(
            "UPDATE media_unit u SET u.upgrade_wanted = ? WHERE $bedingung",
            [$gewuenscht ? 1 : 0, $id]
        )->rowCount();

        return $this->json([
            'status'    => $gewuenscht ? 'aufwertung_an' : 'aufwertung_aus',
            'betroffen' => $betroffen,
        ]);
    }

    /**
     * Was da ist, aber unter der Wunschqualitaet liegt.
     *
     * Eigene Ansicht, weil es ein eigener Zustand ist: der Eintrag ist
     * versorgt und faellt deshalb aus «In Bearbeitung» heraus, ist aber nicht
     * fertig. Ohne diese Seite ist das Rueckfallprofil unsichtbar — man sieht
     * nirgends, was noch auf die Wunschqualitaet wartet.
     */
    public function unterWunsch(): string
    {
        // Wie «In Bearbeitung» nur fuer Verwalter (siehe wanted()).
        $this->requireRole('manager');

        // Die Ausgenommenen stehen auf derselben Seite, nur hinter einem
        // Schalter: wer eine Aufwertung versehentlich abwaehlt, muss sie
        // zuruecknehmen koennen, ohne sie irgendwo suchen zu muessen.
        $ausgenommen = $this->param('ausgenommen') === '1';

        $bedingung = $ausgenommen ? self::AUFWERTUNG_AUS : self::UNTER_WUNSCH;

        $anzahl = (int) $this->database->scalar(
            "SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id WHERE $bedingung"
        );

        $pager = new Pager($anzahl, (int) $this->param('seite', '1'), 100);

        $units = $this->database->all(
            "SELECT u.id, u.number AS episode, u.title, u.air_date,
                    g.number AS season,
                    g.id     AS group_id,
                    i.id AS item_id, i.title AS item_title, i.media_type, i.year, i.sort_title,
                    -- Was bei der letzten Suche herauskam. «In Bearbeitung»
                    -- sagte bisher nur, DASS etwas fehlt.
                    u.last_search, u.last_search_found, u.last_search_reason,
                    -- Nur laufende Auftraege zaehlen. Ein importierter Auftrag
                    -- bleibt in der Warteschlangentabelle stehen, samt seiner
                    -- Verknuepfung zur Einheit; wer die mitzaehlt, zeigt Wochen
                    -- spaeter noch «lädt» an — bei einer Datei, die laengst an
                    -- Ort und Stelle liegt. Fehlgeschlagene ebenso: sie laden
                    -- gerade eben nicht.
                    (SELECT COUNT(*) FROM queue_unit qu
                       JOIN queue_item q ON q.id = qu.queue_id
                      WHERE qu.unit_id = u.id
                        AND q.status NOT IN ('imported', 'failed')) AS queued,
                    (SELECT qd.title
                       FROM unit_file uf
                       JOIN media_file f ON f.id = uf.file_id
                       JOIN quality_definition qd ON qd.quality_id = f.quality_id
                      WHERE uf.unit_id = u.id
                   ORDER BY qd.`rank` DESC LIMIT 1) AS vorhanden,
                    (SELECT qd.title
                       FROM quality_profile p
                       JOIN quality_definition qd ON qd.quality_id = p.cutoff_quality_id
                      WHERE p.id = i.quality_profile_id) AS wunsch,
                    (SELECT p.name FROM quality_profile p
                      WHERE p.id = i.quality_profile_id) AS profil
               FROM media_unit u
               JOIN media_item i ON i.id = u.item_id
          LEFT JOIN media_group g ON g.id = u.group_id
              WHERE $bedingung
           ORDER BY i.sort_title ASC, g.number ASC, u.number ASC
              LIMIT {$pager->proSeite} OFFSET {$pager->versatz}"
        );

        return $this->render('wanted.twig', ['nav' => 'unterwunsch', 'units' => $units,
            'pager' => $pager, 'today' => date('Y-m-d'), 'aufwertung' => true,
            'ausgenommen' => $ausgenommen,
            // Die Grundadresse fuers Blaettern, mit dem Schalter der Seite.
            // Die Vorlage nahm bisher immer /fehlt: ab Seite 2 landete man
            // von hier aus in der falschen Liste.
            'blaettern' => $this->urlBase . '/unter-wunsch?' . ($ausgenommen ? 'ausgenommen=1&' : ''),
            'ausgenommen_zahl' => (int) $this->database->scalar(
                'SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id
                  WHERE ' . self::AUFWERTUNG_AUS
            )]);
    }

    public function wanted(): string
    {
        // Nur fuer Verwalter, wie es die Seitenleiste schon immer zeigte. Am
        // Telefon stand der Weg dorthin aber fuer alle in der unteren Leiste,
        // und die Seite selbst fragte nach keiner Rolle: Antragsteller sahen
        // die ganze Warteschlange samt Releasenamen und Entpack-Kennwoertern.
        $this->requireRole('manager');

        // Pausierte anzeigen statt verstecken: «?pausiert=1» zeigt genau die,
        // die sonst unsichtbar sind. «?kommend=1» ebenso für das, dessen
        // Termin noch aussteht.
        $nurPausierte = $this->param('pausiert') !== '';
        $nurKommende  = $this->param('kommend') !== '';
        $bedingung    = match (true) {
            $nurPausierte => self::PAUSIERT,
            $nurKommende  => self::KOMMEND,
            default       => self::FEHLT,
        };

        [$anzahl, $gedeckelt] = $this->fehlendeZaehlen($bedingung);

        $pager = new Pager($anzahl, (int) $this->param('seite', '1'), 100, $gedeckelt);

        // Sortiert wird allein nach Datum. Eine zweite Stufe nach Titel
        // zwaenge die Datenbank zu einer Zwischensortierung ueber alle Treffer
        // und kostete das Siebenfache; so laeuft sie rueckwaerts durch den
        // Index und hoert nach hundert Zeilen auf.
        $units = $this->database->all(
            "SELECT u.id, u.number AS episode, u.title, u.air_date,
                    g.number AS season,
                    -- Fuer «Staffel verwerfen». Fehlte hier: der Knopf in der Liste
                    -- der pausierten Eintraege erschien deshalb nie.
                    g.id     AS group_id,
                    i.id AS item_id, i.title AS item_title, i.media_type, i.year, i.sort_title,
                    -- Was bei der letzten Suche herauskam. Ohne das sagt die
                    -- Seite nur, DASS etwas fehlt.
                    u.last_search, u.last_search_found, u.last_search_reason,
                    COALESCE(offen.anzahl, 0) AS queued,
                    -- Wie weit der laufende Download ist.
                    --
                    -- «Lädt» allein sagt nichts darueber, ob es zwei Minuten
                    -- oder zwei Stunden dauert. Die Zahlen stehen ohnehin in
                    -- der Warteschlange; sie kosten hier keine Anfrage bei
                    -- NZBGet, sondern kommen aus dem Abgleich.
                    dl.size AS dl_groesse, dl.size_left AS dl_rest, dl.status AS dl_zustand
               FROM media_unit u
               JOIN media_item i ON i.id = u.item_id
          LEFT JOIN media_group g ON g.id = u.group_id
               -- Offene Auftraege je Folge und der juengste davon, einmal fuer
               -- alle Zeilen statt vier Unterabfragen je Zeile (bis 0.8.29).
          LEFT JOIN (SELECT qu.unit_id, COUNT(*) AS anzahl, MAX(q.id) AS juengster
                       FROM queue_unit qu
                       JOIN queue_item q ON q.id = qu.queue_id
                      WHERE q.status NOT IN ('imported', 'failed')
                   GROUP BY qu.unit_id) offen ON offen.unit_id = u.id
          LEFT JOIN queue_item dl ON dl.id = offen.juengster
              WHERE $bedingung
           ORDER BY u.air_date DESC
              LIMIT {$pager->proSeite} OFFSET {$pager->versatz}"
        );

        // Innerhalb eines Sendetags nach Titel und Folge ordnen. Auf hundert
        // Zeilen ist das kostenlos.
        usort($units, static fn (array $a, array $b): int
            => [$b['air_date'], $a['sort_title'], (int) $a['season'], (int) $a['episode']]
           <=> [$a['air_date'], $b['sort_title'], (int) $b['season'], (int) $b['episode']]);

        return $this->render('wanted.twig', [
            'nav'   => 'wanted',
            'units' => $units,
            'pager' => $pager,
            'today' => date('Y-m-d'),
            // Blaettern behaelt den Schalter (siehe unterWunsch()).
            'blaettern' => $this->urlBase . '/fehlt?'
                . ($nurPausierte ? 'pausiert=1&' : ($nurKommende ? 'kommend=1&' : '')),
            // Drei Abschnitte auf einer Seite, in der Reihenfolge, in der man
            // hinsieht: was sich gerade bewegt, was darauf wartet, was vorbei
            // ist. Vorher waren das drei Menuepunkte fuer eine Geschichte, und
            // man sprang zwischen ihnen hin und her, um sie zu verstehen.
            'laufend'  => ($nurPausierte || $nurKommende) ? [] : $this->laufendeAuftraege(),
            'erledigt' => ($nurPausierte || $nurKommende) ? [] : $this->zuletztErledigt(),
            'pausiert' => $nurPausierte,
            'kommend'  => $nurKommende,
            // Wie viele auf ihren Termin warten. Steht als Hinweis ueber der
            // Liste, damit Vorgemerktes nicht spurlos verschwindet.
            'kommende_anzahl' => (int) $this->database->scalar(
                'SELECT COUNT(*) FROM media_unit u
                   JOIN media_item i ON i.id = u.item_id
                  WHERE ' . self::KOMMEND
            ),
            // Und wie viele gar keine Folge haben. Diese Seite rechnet ueber
            // Einheiten; ohne eine einzige erzeugt ein Eintrag hier keine
            // Zeile, in keinem Abschnitt.
            'ohne_folgen_anzahl' => (int) $this->database->scalar(
                'SELECT COUNT(*) FROM media_item i
                  WHERE i.monitored = 1 AND i.im_zulauf = 0
                    AND NOT EXISTS (SELECT 1 FROM media_unit u WHERE u.item_id = i.id)'
            ),
            // Wie viele unsichtbar waeren. Steht als Hinweis ueber der Liste.
            'pausierte_anzahl' => (int) $this->database->scalar(
                'SELECT COUNT(*) FROM media_unit u
                   JOIN media_item i ON i.id = u.item_id
                  WHERE ' . self::PAUSIERT
            ),
        ]);
    }

    /**
     * Was gerade laeuft — oder festhaengt.
     *
     * Dieselbe Abfrage, die die Warteschlange als eigene Seite hatte. Sie steht
     * jetzt oben auf «In Bearbeitung», weil sie die einzige ist, die sich von
     * selbst aendert: man sieht mehrmals am Tag danach.
     *
     * @return list<array<string, mixed>>
     */
    private function laufendeAuftraege(): array
    {
        return $this->database->all(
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
           ORDER BY FIELD(q.status, 'downloading', 'queued', 'paused', 'warning', 'failed'),
                    q.added_at DESC"
        );
    }

    /**
     * Was zuletzt fertig wurde.
     *
     * Verkuerzt auf die letzten sieben Tage und zwoelf Zeilen, mit einem Weg
     * zur vollstaendigen Liste. Der Verlauf ist ein Nachschlagewerk und kein
     * Arbeitsbereich — er darf ans Ende und muss nicht vollstaendig sein.
     *
     * @return list<array<string, mixed>>
     */
    private function zuletztErledigt(): array
    {
        return $this->database->all(
            "SELECT h.*, i.title AS item_title, i.media_type, qd.title AS quality,
                    u.number AS episode, g.number AS season
               FROM history h
          LEFT JOIN media_item i ON i.id = h.item_id
          LEFT JOIN media_unit u ON u.id = h.unit_id
          LEFT JOIN media_group g ON g.id = u.group_id
          LEFT JOIN quality_definition qd ON qd.quality_id = h.quality_id
              WHERE h.occurred_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
                -- «download_folder_imported» heisst: die Datei liegt im Regal.
                -- Die uebrigen Arten (umbenannt, geloescht, ignoriert) gehoeren
                -- in den vollstaendigen Verlauf, nicht in diese Kurzfassung.
                AND h.event_type IN ('download_folder_imported', 'download_failed', 'grabbed')
           ORDER BY h.occurred_at DESC
              LIMIT 12"
        );
    }

    /**
     * Der Kalender: Sendetermine von Folgen und Erscheinungstermine von Filmen.
     *
     * Beides in einem Raster, weil beides dieselbe Frage beantwortet — was
     * steht in den naechsten Wochen an. Die Folgen stehen im Bestand, die
     * Filme absichtlich nicht: sie kommen aus upcoming_release und haben
     * keinen Eintrag, den man ueberwachen koennte.
     */
    public function calendar(): string
    {
        $tage = max(7, (int) $this->config->setting('kalender_tage', '180'));
        $von  = date('Y-m-d', strtotime('-7 days'));
        $bis  = date('Y-m-d', strtotime("+$tage days"));

        $eintraege = [];

        foreach ($this->database->all(
            'SELECT u.id, u.number AS episode, u.title, u.air_date, g.number AS season,
                    i.id AS item_id, i.title AS item_title, i.images,
                    (SELECT COUNT(*) FROM unit_file uf WHERE uf.unit_id = u.id) AS has_file,
                    (SELECT COUNT(*) FROM queue_unit qu
                       JOIN queue_item q ON q.id = qu.queue_id
                      WHERE qu.unit_id = u.id
                        AND q.status NOT IN (\'imported\', \'failed\')) AS queued
               FROM media_unit u
               JOIN media_item i ON i.id = u.item_id
          LEFT JOIN media_group g ON g.id = u.group_id
              -- Nur Serien: ein vorgemerkter Film traegt sein Datum ebenfalls
              -- an der Einheit und stand sonst ein zweites Mal im Kalender,
              -- als «Folge» unter dem Filter «Serien». Filme kommen aus
              -- upcoming_release (unten).
              WHERE u.air_date BETWEEN ? AND ? AND i.media_type = \'series\'
           ORDER BY u.air_date ASC, i.sort_title ASC
              LIMIT 3000',
            [$von, $bis]
        ) as $zeile) {
            $eintraege[(string) $zeile['air_date']][] = [
                'art'     => 'serie',
                'zustand' => $zeile['has_file'] > 0
                    ? 'da'
                    : ((int) $zeile['queued'] > 0
                        ? 'laedt'
                        : ((string) $zeile['air_date'] > date('Y-m-d') ? 'kommt' : 'fehlt')),
                'titel'   => (string) $zeile['item_title'],
                'sub'     => $zeile['season'] === null
                    ? null
                    : sprintf('S%02dE%02d', (int) $zeile['season'], (int) $zeile['episode'])
                        . ($zeile['title'] === null || $zeile['title'] === '' ? '' : ' · ' . $zeile['title']),
                'bild'    => $this->posterUrl($zeile['images']),
                'ziel'    => (int) $zeile['item_id'],
            ];
        }

        // Serienstarts, die nicht im Bestand sind: neue Serien und neue
        // Staffeln (siehe UpcomingReleasesTask). Was inzwischen im Bestand
        // ist, steht oben schon mit jeder Folge. Ohne Eintrag fuehrt die
        // Kachel zur Suche beim Indexer, wie «Entdecken».
        if ((string) $this->config->setting('kalender_serienstarts', '1') === '1') {
            foreach ($this->database->all(
                'SELECT s.season, s.air_date, s.title, s.poster_path
                   FROM upcoming_series s
                  WHERE s.air_date BETWEEN ? AND ?
                    AND NOT EXISTS (SELECT 1 FROM media_item i
                                     WHERE i.media_type = \'series\' AND i.tmdb_id = s.tmdb_id)
               ORDER BY s.air_date ASC, s.popularity DESC',
                [$von, $bis]
            ) as $zeile) {
                $eintraege[(string) $zeile['air_date']][] = [
                    'art'     => 'serie',
                    'zustand' => 'start',
                    'titel'   => (string) $zeile['title'],
                    'sub'     => (int) $zeile['season'] === 1 ? 'Neue Serie' : 'Staffel ' . (int) $zeile['season'],
                    'bild'    => $zeile['poster_path'] === null
                        ? null
                        : 'https://image.tmdb.org/t/p/w342' . $zeile['poster_path'],
                    'ziel'    => null,
                    'suche'   => (string) $zeile['title'],
                ];
            }
        }

        if ((string) $this->config->setting('kalender_filmtermine', '1') === '1') {
            foreach ($this->database->all(
                'SELECT r.tmdb_id, r.release_type, r.release_date, r.title, r.poster_path, r.overview,
                        (SELECT i.id FROM media_item i
                          WHERE i.media_type = \'movie\' AND i.tmdb_id = r.tmdb_id LIMIT 1) AS item_id
                   FROM upcoming_release r
                  WHERE r.release_date BETWEEN ? AND ?
               ORDER BY r.release_date ASC, r.popularity DESC',
                [$von, $bis]
            ) as $zeile) {
                $eintraege[(string) $zeile['release_date']][] = [
                    'art'     => (int) $zeile['release_type'] === \App\Metadata\Neuerscheinung::KINO ? 'kino' : 'heim',
                    'zustand' => $zeile['item_id'] === null ? 'neu' : 'vorhanden',
                    'titel'   => (string) $zeile['title'],
                    'sub'     => null,
                    'bild'    => $zeile['poster_path'] === null
                        ? null
                        : 'https://image.tmdb.org/t/p/w342' . $zeile['poster_path'],
                    'ziel'    => $zeile['item_id'] === null ? null : (int) $zeile['item_id'],
                    'tmdb'    => (int) $zeile['tmdb_id'],
                ];
            }
        }

        ksort($eintraege);

        // Je Tag hoechstens ein Dutzend. Eine Zelle zeigt immer nur einen
        // Eintrag und blaettert; alles darueber wandert nur als Ballast in den
        // Browser. Gemessen: dreitausend Folgen im Fenster ergaben eine Seite
        // von dreihundert Kilobyte, von der neunzig Prozent nie zu sehen sind.
        $mehr = [];

        foreach ($eintraege as $tag => $liste) {
            if (count($liste) > self::PRO_TAG) {
                $mehr[$tag]       = count($liste) - self::PRO_TAG;
                $eintraege[$tag]  = array_slice($liste, 0, self::PRO_TAG);
            }
        }

        return $this->render('calendar.twig', [
            'nav'       => 'calendar',
            'eintraege' => $eintraege,
            'mehr'      => $mehr,
            'today'     => date('Y-m-d'),
            'filmtermine' => (string) $this->config->setting('kalender_filmtermine', '1') === '1'
                          || (string) $this->config->setting('kalender_serienstarts', '1') === '1',
        ]);
    }

    /** Loest eine Suche fuer einen Eintrag oder eine einzelne Folge aus. */
    public function search(array $params): string
    {
        $this->darfAendern('manager');

        $body = isset($params['unit'])
            ? ['unit_id' => (int) $params['unit']]
            : ['item_id' => (int) $params['id']];

        $this->queue->push('SearchWanted', $body, priority: 1);

        return $this->json(['status' => 'queued'], 202);
    }

    /**
     * Loescht einen Eintrag samt allem, was daran haengt.
     *
     * Das Schema raeumt selbst auf: Folgen, Staffeln, Dateisaetze, Aliasse,
     * Sperrliste, offene Releases und Meldungen haengen mit ON DELETE CASCADE
     * am Eintrag. Zwei Dinge bleiben liegen und werden hier von Hand erledigt:
     * offene Auftraege in der Warteschlange (die stuenden sonst ohne Ziel da
     * und scheiterten spaeter beim Import) und der Verlauf, der keinen
     * Fremdschluessel hat.
     *
     * Dateien auf der Platte werden nur auf ausdrueckliche Ansage geloescht.
     * Ohne sie kommt der Eintrag beim naechsten Ordner-Scan zurueck — deshalb
     * sagt die Antwort das auch.
     */
    public function eintragLoeschen(array $params): string
    {
        $this->darfAendern('manager');

        $id   = (int) $params['id'];
        $item = $this->database->one('SELECT * FROM media_item WHERE id = ?', [$id]);

        if ($item === null) {
            return $this->json(['error' => 'Diesen Eintrag gibt es nicht mehr.'], 404);
        }

        $mitDateien = $this->param('dateien') === '1';
        $dateien    = $this->database->all(
            'SELECT id, relative_path FROM media_file WHERE item_id = ?',
            [$id]
        );

        // Zuerst beim Client abmelden, dann auf der Platte loeschen. Erst die
        // Warteschlange, dann der Eintrag: ein Auftrag ohne Ziel scheiterte
        // spaeter beim Import mit einer Meldung, die niemand mehr zuordnen
        // kann. Und beim Client mit: sonst lief der Download weiter, landete
        // in «complete» und wurde nie uebernommen, weil Foyer ihn nicht mehr
        // kannte (dasselbe wie beim Entfernen aus der Warteschlange).
        //
        // Das geschieht in der Anfrage, also knapp: nur bei eingeschalteten
        // Clients, mit kurzem Zeitlimit, und nach dem ersten Fehlschlag bei
        // einem Client nicht noch einmal bei demselben. Ist er aus, wartete
        // die Anfrage sonst je Auftrag, bis sie an der Laufzeitgrenze von PHP
        // abbrach, und das, nachdem die Dateien schon geloescht waren.
        $offen = $this->database->all(
            "SELECT q.* FROM queue_item q
               JOIN download_client c ON c.id = q.download_client_id AND c.enabled = 1
              WHERE q.item_id = ? AND q.status NOT IN ('imported')",
            [$id]
        );

        if ($offen !== []) {
            $abmeldung = new \App\Download\Abmeldung(
                $this->database,
                $this->httpClient(),
                new \App\Core\Logger($this->database, 'bestand', false)
            );
            $gescheitert = [];

            foreach ($offen as $auftrag) {
                $client = (int) $auftrag['download_client_id'];

                if (isset($gescheitert[$client]) || (string) ($auftrag['download_id'] ?? '') === '') {
                    continue;
                }

                if (!$abmeldung->loeschen($auftrag)) {
                    $gescheitert[$client] = true;
                }
            }
        }

        $geloeschteDateien = 0;
        $gebliebeneDateien = 0;
        $pfad = (string) ($item['path'] ?? '');

        if ($mitDateien && $pfad !== '') {
            foreach ($dateien as $datei) {
                $voll = \App\Library\FileMover::dateipfad($pfad, (string) $datei['relative_path']);

                if ($voll === null || !is_file($voll)) {
                    continue;
                }

                // Unter Windows scheitert unlink still, solange Plex die Datei
                // offen haelt. Dann liest der naechste Scan sie wieder ein,
                // und das gehoert in die Antwort.
                if (@unlink($voll)) {
                    $geloeschteDateien++;
                } else {
                    $gebliebeneDateien++;
                }
            }

            $this->ordnerAufraeumen($pfad);
        }

        $this->database->execute(
            "DELETE FROM queue_item WHERE item_id = ? AND status NOT IN ('imported')",
            [$id]
        );
        $this->database->execute('DELETE FROM history WHERE item_id = ?', [$id]);
        $this->database->execute('DELETE FROM media_item WHERE id = ?', [$id]);

        (new \App\Core\Logger($this->database, 'bestand', false))->info(sprintf(
            '«%s» aus der Bibliothek gelöscht%s.',
            (string) $item['title'],
            $mitDateien ? sprintf(' (%d Dateien mit)', $geloeschteDateien) : ''
        ));

        return $this->json([
            'status'  => 'geloescht',
            'titel'   => (string) $item['title'],
            'dateien' => count($dateien),
            'dateien_geloescht' => $geloeschteDateien,
            // Ehrlich sein: was auf der Platte bleibt, liest der naechste Scan
            // wieder ein. Wer das nicht weiss, wundert sich morgen.
            'kommt_zurueck' => (!$mitDateien && $dateien !== []) || $gebliebeneDateien > 0,
        ]);
    }

    /**
     * Nimmt eine einzelne Folge aus «In Bearbeitung», ohne die Serie anzutasten.
     *
     * Der uebliche Fall: eine Folge, die es nicht zu holen gibt — ein
     * Sonderprogramm, eine falsch gezaehlte Doppelfolge, etwas, das nie
     * erschienen ist. Die Serie deswegen zu loeschen waere unverhaeltnismaessig.
     */
    public function folgeNichtSuchen(array $params): string
    {
        $this->darfAendern('manager');

        $unit = (int) $params['unit'];

        if ($this->database->scalar('SELECT id FROM media_unit WHERE id = ?', [$unit]) === null) {
            return $this->json(['error' => 'Diese Folge gibt es nicht mehr.'], 404);
        }

        // Ob sich etwas geaendert hat, gehoert in die Antwort. Auf der Liste
        // der pausierten Eintraege stand dieser Knopf an Folgen, die schon
        // nicht gesucht wurden: die Zeile verschwand, kam beim naechsten
        // Aufruf wieder, und niemand erfuhr warum.
        $vorher = (int) $this->database->scalar(
            'SELECT monitored FROM media_unit WHERE id = ?', [$unit]
        );

        if ($vorher === 0) {
            return $this->json(['geaendert' => false,
                'hinweis' => 'Diese Folge wurde ohnehin nicht gesucht.']);
        }

        $this->database->execute('UPDATE media_unit SET monitored = 0 WHERE id = ?', [$unit]);

        return $this->json(['geaendert' => true, 'status' => 'nicht_mehr_gesucht']);
    }

    /** Frischt die Angaben aus der Datei fuer diesen einen Eintrag auf. */
    public function medienangaben(array $params): string
    {
        $this->darfAendern('manager');

        $id = (int) $params['id'];

        if ($this->database->scalar('SELECT id FROM media_item WHERE id = ?', [$id]) === null) {
            return $this->json(['error' => 'Diesen Eintrag gibt es nicht.'], 404);
        }

        // Beides: die Angaben aus der Datei und die Metadaten der Quelle. Wer
        // den Knopf drueckt, meint «diesen Eintrag neu einlesen» und nicht
        // eins von beidem — und welches wovon kommt, muss er nicht wissen.
        //
        // alle = true: auch was schon Angaben hat. Wer den Knopf drueckt, will
        // den Stand von jetzt, nicht den von damals. Ueber item_id umgeht der
        // Metadatenabgleich ebenfalls seine Altersgrenze.
        $this->queue->push('RefreshMetadata', ['item_id' => $id], priority: 1);

        $auftrag = $this->queue->push(
            'RefreshMediaInfo',
            ['item_id' => $id, 'alle' => true],
            priority: 1
        );

        return $this->json(['status' => 'eingereiht', 'auftrag' => $auftrag], 202);
    }

    /**
     * Alle Bewertungen, die zu diesem Titel vorliegen.
     *
     * Jede Quelle nennt ihre anders — TMDB legt sie unter «tmdb» ab, Plex
     * unter «kritik» und «publikum», OMDb unter «imdb». Frueher zeigte die
     * Seite nur die erste gefundene; damit blieb eine zweite Meinung liegen,
     * obwohl sie in derselben Zeile Platz hat.
     *
     * Die Reihenfolge ist die des Zutrauens: IMDb und TMDB stuetzen sich auf
     * viele Stimmen, das Publikum bei Plex auf weniger, die Kritik auf eine
     * Handvoll.
     *
     * @return list<array{name:string, value:float, votes:?int}>
     */
    private function wertungen(mixed $roh): array
    {
        $wertungen = json_decode((string) $roh, true);

        if (!is_array($wertungen)) {
            return [];
        }

        $liste = [];

        foreach (['imdb' => 'IMDb', 'tmdb' => 'TMDB',
                  'publikum' => 'Publikum', 'kritik' => 'Kritik'] as $schluessel => $name) {
            $wert = (float) ($wertungen[$schluessel]['value'] ?? 0);

            if ($wert <= 0) {
                continue;
            }

            $liste[] = [
                'name'  => $name,
                'value' => $wert,
                'votes' => isset($wertungen[$schluessel]['votes'])
                    ? (int) $wertungen[$schluessel]['votes']
                    : null,
            ];
        }

        return $liste;
    }

    /**
     * Die Adresse des Posters, wie sie der gleichnamige Twig-Filter bildet.
     *
     * Hier noch einmal, weil der Kalender seine Daten als JSON an das Skript
     * gibt und nicht durch die Vorlage schleust — ein Filter kaeme dort nicht
     * zum Zug. Die drei Faelle bleiben dieselben: eine fertige Adresse, ein
     * Plex-Pfad, der ueber die eigene Weiterreichung laeuft, sonst TMDB.
     */
    private function posterUrl(mixed $images): ?string
    {
        $daten = is_string($images) ? json_decode($images, true) : $images;

        return $this->bildUrl(is_array($daten) ? ($daten['poster'] ?? null) : null);
    }

    /**
     * Drei Herkuenfte, drei Wege. Eine fertige Adresse bleibt, wie sie ist; ein
     * Plex-Pfad laeuft ueber Foyers eigene Weiterreichung, weil der Plex-Server
     * ein Merkmal braucht, das nicht in den Browser gehoert; alles andere ist
     * ein TMDB-Pfad.
     *
     * Steht hier und nicht nur im Twig-Filter, weil Kalender und Besetzung
     * ihre Daten als JSON an das Skript geben und dort kein Filter greift.
     */
    private function bildUrl(mixed $pfad, string $groesse = 'w342'): ?string
    {
        return \App\Web\Bildadresse::fuer($pfad, $groesse, $this->urlBase);
    }

    /** Aus «yuv420p10le» wird «10 bit». Unter zehn Bit ist es der Normalfall und keine Erwaehnung wert. */
    private function bittiefe(?string $farbraum): ?string
    {
        if ($farbraum === null || preg_match('/(\d+)le$|(\d+)be$/', $farbraum, $treffer) !== 1) {
            return null;
        }

        $bit = (int) ($treffer[1] ?: $treffer[2]);

        return $bit >= 10 ? $bit . ' bit' : null;
    }

    private function httpClient(): \App\Core\HttpClientInterface
    {
        // Kurz: geloescht wird in der Anfrage (siehe eintragLoeschen).
        return new \App\Core\HttpClient(5);
    }

    /** Raeumt leere Ordner unterhalb des Eintragspfads weg, den Pfad selbst zuletzt. */
    private function ordnerAufraeumen(string $pfad): void
    {
        if (!is_dir($pfad)) {
            return;
        }

        // Ein Wurzelordner bleibt stehen, samt allem darin. Liegt ein Film
        // lose darin, ist sein Ordner der Wurzelordner selbst: das Aufraeumen
        // lief dann durch die ganze Bibliothek, entfernte jeden leeren Ordner
        // und zuletzt den Wurzelordner, wenn er leer geworden war.
        foreach ($this->database->all('SELECT path FROM root_folder') as $wurzel) {
            if (\App\Library\MediaRepository::gleicherPfad((string) $wurzel['path'], $pfad)) {
                return;
            }
        }

        $lauf = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($pfad, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($lauf as $eintrag) {
            if ($eintrag->isDir()) {
                @rmdir($eintrag->getPathname());
            }
        }

        @rmdir($pfad);
    }

    /**
     * Verwirft eine Folge: sie verschwindet aus der Auskunft, ohne dass
     * irgendetwas auf der Platte angefasst wird.
     *
     * Eine Folge mit Datei laesst sich nicht verwerfen. Was da ist, ist da —
     * das Verwerfen betrifft den Wunsch, nicht den Bestand.
     */
    public function folgeVerwerfen(array $params): string
    {
        $this->darfAendern('manager');

        $unit = (int) $params['unit'];

        if ($this->database->scalar('SELECT id FROM media_unit WHERE id = ?', [$unit]) === null) {
            return $this->json(['error' => 'Diese Folge gibt es nicht mehr.'], 404);
        }

        if ((int) $this->database->scalar(
            'SELECT COUNT(*) FROM unit_file WHERE unit_id = ?', [$unit]
        ) > 0) {
            return $this->json([
                'error' => 'Zu dieser Folge liegt eine Datei vor. Verworfen wird nur, was fehlt.',
            ], 409);
        }

        $this->database->execute(
            'UPDATE media_unit SET monitored = 0, verworfen = 1 WHERE id = ?',
            [$unit]
        );

        return $this->json(['geaendert' => true, 'anzahl' => 1]);
    }

    /**
     * Verwirft eine ganze Staffel.
     *
     * Was schon heruntergeladen ist, bleibt: Folgen mit Datei werden
     * uebersprungen, nicht geloescht und nicht abgehaengt. Verworfen wird nur
     * das, was fehlt und ohnehin nicht gesucht wurde.
     *
     * Zusaetzlich wird die Staffel selbst abgeschaltet. Ohne das kaeme eine
     * Folge, die spaeter zur Staffel dazukommt, als gewollt herein und stuende
     * am naechsten Tag wieder auf der Liste.
     */
    public function staffelVerwerfen(array $params): string
    {
        $this->darfAendern('manager');

        $gruppe = (int) $params['group'];
        $zeile  = $this->database->one(
            'SELECT g.id, g.number, i.title FROM media_group g
               JOIN media_item i ON i.id = g.item_id WHERE g.id = ?',
            [$gruppe]
        );

        if ($zeile === null) {
            return $this->json(['error' => 'Diese Staffel gibt es nicht mehr.'], 404);
        }

        $betroffen = $this->database->execute(
            'UPDATE media_unit SET monitored = 0, verworfen = 1
              WHERE group_id = ? AND verworfen = 0
                AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = media_unit.id)',
            [$gruppe]
        )->rowCount();

        $this->database->execute('UPDATE media_group SET monitored = 0 WHERE id = ?', [$gruppe]);

        $behalten = (int) $this->database->scalar(
            'SELECT COUNT(*) FROM media_unit u
              WHERE u.group_id = ?
                AND EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)',
            [$gruppe]
        );

        return $this->json([
            'geaendert' => $betroffen > 0,
            'anzahl'    => $betroffen,
            'behalten'  => $behalten,
            'staffel'   => (int) $zeile['number'],
        ]);
    }

    /**
     * Nimmt eine pausierte Folge wieder auf — in eine Richtung.
     *
     * `toggleMonitored()` schaltet um, und das ist unter der Beschriftung
     * «Fortsetzen» falsch. Auf der Liste der pausierten Eintraege stand der
     * Knopf an Folgen, deren EINTRAG ueberwacht war und nur die Folge selbst
     * nicht. Ein Druck darauf pausierte dann die ganze Serie — das Gegenteil
     * dessen, was dort steht, und der Rest der Staffel verschwand gleich mit.
     *
     * Aufgehoben wird beides: die Folge und, falls noetig, der Eintrag. Wer
     * hier «Fortsetzen» drueckt, will diese Folge gesucht haben, und dafuer
     * muessen beide Schalter stehen.
     */
    public function folgeFortsetzen(array $params): string
    {
        $this->darfAendern('manager');

        $unit = (int) $params['unit'];
        $zeile = $this->database->one(
            'SELECT u.id, u.monitored AS folge, u.verworfen, i.id AS eintrag, i.monitored AS eintrag_ueberwacht
               FROM media_unit u JOIN media_item i ON i.id = u.item_id WHERE u.id = ?',
            [$unit]
        );

        if ($zeile === null) {
            return $this->json(['error' => 'Diese Folge gibt es nicht mehr.'], 404);
        }

        $geaendert = false;

        if ((int) $zeile['folge'] === 0 || (int) $zeile['verworfen'] === 1) {
            $this->database->execute(
                'UPDATE media_unit SET monitored = 1, verworfen = 0 WHERE id = ?', [$unit]
            );
            $geaendert = true;
        }

        if ((int) $zeile['eintrag_ueberwacht'] === 0) {
            $this->database->execute('UPDATE media_item SET monitored = 1 WHERE id = ?',
                [(int) $zeile['eintrag']]);
            $geaendert = true;
        }

        return $this->json(['geaendert' => $geaendert]);
    }

    public function toggleMonitored(array $params): string
    {
        $this->darfAendern('manager');

        $this->database->execute(
            'UPDATE media_item SET monitored = 1 - monitored WHERE id = ?',
            [(int) $params['id']]
        );

        return $this->json([
            'monitored' => (bool) $this->database->scalar(
                'SELECT monitored FROM media_item WHERE id = ?',
                [(int) $params['id']]
            ),
        ]);
    }

    /**
     * Releases beim Indexer suchen und von Hand auswählen.
     *
     * Die selbsttätige Suche nimmt das Beste und verwirft den Rest
     * stillschweigend. Wenn sie nichts findet, steht man ratlos da: hat der
     * Indexer nichts, oder wurde alles abgelehnt, und warum? Hier steht beides.
     *
     * @param array<string, string> $params
     */
    public function releases(array $params): string
    {
        $this->requireRole('manager');

        $itemId = (int) $params['id'];
        $unitId = isset($params['unit']) ? (int) $params['unit'] : null;

        $item = $this->database->one('SELECT * FROM media_item WHERE id = ?', [$itemId]);

        if ($item === null) {
            http_response_code(404);

            return $this->render('error.twig', [
                'nav' => '', 'code' => 404, 'message' => 'Diesen Eintrag gibt es nicht.',
            ]);
        }

        $einheit = $unitId === null ? null : $this->database->one(
            'SELECT u.*, g.number AS season FROM media_unit u
          LEFT JOIN media_group g ON g.id = u.group_id WHERE u.id = ?',
            [$unitId]
        );

        $begriff = $this->param('q');
        $befund  = ['treffer' => [], 'fehler' => [], 'verworfen' => 0];

        // Nur suchen, wenn ausdrücklich gewollt: jede Suche belastet die
        // Kontingente des Indexers.
        if ($this->param('los') !== '') {
            $befund = (new ReleaseSuche($this->database, $this->config, new HttpClient()))
                ->suche($itemId, $unitId, $begriff);

            // Die Adressen zum Abholen bleiben auf dem Server; die Seite
            // bekommt je Treffer eine Kennung (siehe App\Indexer\Angebote).
            $befund['treffer'] = (new \App\Indexer\Angebote($this->database))->ablegen($befund['treffer']);
        }

        return $this->render('releases.twig', [
            'nav'     => 'library',
            'item'    => $item,
            'einheit' => $einheit,
            'begriff' => $begriff,
            'gesucht' => $this->param('los') !== '',
            'treffer' => $befund['treffer'],
            'fehler'  => $befund['fehler'],
            'verworfen' => $befund['verworfen'],
        ]);
    }

    /**
     * Dieselbe Maske, aber für eine einzelne Folge.
     *
     * @param array<string, string> $params
     */
    public function releasesFolge(array $params): string
    {
        $itemId = (int) $this->database->scalar(
            'SELECT item_id FROM media_unit WHERE id = ?',
            [(int) $params['unit']]
        );

        return $this->releases(['id' => (string) $itemId, 'unit' => $params['unit']]);
    }

    /**
     * Aendert das Qualitaetsprofil eines Eintrags.
     *
     * Bisher liess sich das Profil nur beim Aufnehmen waehlen und danach nie
     * wieder — wer versehentlich 1080p genommen hatte, musste den Eintrag
     * loeschen und neu anlegen. Das ist keine Kleinigkeit: die Wunschqualitaet
     * ist der Grund, aus dem Foyer ueberhaupt sucht.
     *
     * Was schon vorliegt, bleibt liegen. Ob es nach dem Wechsel als
     * aufwertbar gilt, entscheidet die naechste Suche anhand des neuen
     * Profils — hier etwas zu loeschen waere eine Ueberraschung, die niemand
     * bestellt hat.
     *
     * @param array<string, string> $params
     */
    public function profilAendern(array $params): string
    {
        $this->darfAendern('manager');

        $id     = (int) $params['id'];
        $profil = (int) $this->param('profile_id');

        $item = $this->database->one('SELECT id, title FROM media_item WHERE id = ?', [$id]);

        if ($item === null) {
            return $this->json(['error' => 'Diesen Eintrag gibt es nicht.'], 404);
        }

        $neu = $this->database->one('SELECT id, name FROM quality_profile WHERE id = ?', [$profil]);

        if ($neu === null) {
            return $this->json(['error' => 'Dieses Profil gibt es nicht.'], 422);
        }

        $this->database->update('media_item', ['quality_profile_id' => $profil], 'id = ?', [$id]);

        (new \App\Core\Logger($this->database, 'bestand', false))->info(sprintf(
            '«%s»: Qualitätsprofil auf %s geändert.',
            (string) $item['title'],
            (string) $neu['name']
        ));

        // Gleich nachsehen, ob es die neue Wunschqualitaet schon gibt. Ohne
        // das laege die Aenderung bis zum naechsten planmaessigen Lauf
        // wirkungslos herum, und genau darauf wartet niemand.
        $auftrag = $this->queue->push('SearchWanted', ['item_id' => $id], priority: 1);

        // Und nach Besserem fuer das, was schon da ist. SearchWanted nimmt
        // nur Einheiten ohne Datei: wer von 1080p auf UHD umstellte, loeste
        // damit nichts aus, gesucht wurde erst beim taeglichen Lauf, und je
        // Einheit nach drei Tagen Wartezeit.
        $this->queue->push('SearchUpgrades', ['item_id' => $id], priority: 1);

        return $this->json([
            'status'  => 'geaendert',
            'profil'  => (string) $neu['name'],
            'auftrag' => $auftrag,
        ]);
    }

    public function releaseHolenFolge(array $params): string
    {
        $itemId = (int) $this->database->scalar(
            'SELECT item_id FROM media_unit WHERE id = ?',
            [(int) $params['unit']]
        );

        return $this->releaseHolen(['id' => (string) $itemId, 'unit' => $params['unit']]);
    }

    /**
     * Holt ein von Hand ausgewähltes Release.
     *
     * @param array<string, string> $params
     */
    public function releaseHolen(array $params): string
    {
        $this->darfAendern('manager');

        if ($this->param('angebot') === '') {
            return $this->json(['error' => 'Es fehlen Angaben zum Release.'], 422);
        }

        // Geholt wird, was die Suche unter dieser Kennung abgelegt hat. Bis
        // 0.8.18 kamen Name und Adresse aus der Anfrage, und abgerufen wurde,
        // was dort stand (siehe App\Indexer\Angebote).
        $angebot = (new \App\Indexer\Angebote($this->database))->holen($this->param('angebot'));

        if ($angebot === null) {
            return $this->json([
                'error' => 'Die Trefferliste ist nicht mehr aktuell. Suche noch einmal und wähle dann.',
            ], 410);
        }

        // Über die Warteschlange, damit der Weg derselbe ist wie bei der
        // selbsttätigen Suche: derselbe Client, derselbe Import, derselbe
        // Verlauf.
        return $this->json([
            'status'  => 'eingereiht',
            'auftrag' => $this->queue->push('GrabRelease', [
                'item_id'  => (int) $params['id'],
                'unit_id'  => isset($params['unit']) ? (int) $params['unit'] : null,
                'titel'    => $angebot['titel'],
                'download' => $angebot['download'],
                'guid'     => $angebot['guid'],
                'indexer'  => $angebot['indexer_id'],
                'tmdb_id'  => \App\Domain\Kennung::nummer($this->param('tmdb_id')),
                'imdb_id'  => \App\Domain\Kennung::imdb($this->param('imdb_id')),
            ], priority: 1),
        ], 202);
    }

    /**
     * Die Maske zum Zuordnen von Hand.
     *
     * Die selbsttätige Zuordnung verlangt eine genaue Übereinstimmung des
     * Titels. Das ist Absicht — ein falsch zugeordneter Eintrag lädt jahrelang
     * die falschen Folgen herunter, und das fällt spät auf. Der Preis dafür
     * ist, dass abweichende Schreibweisen liegenbleiben: ein Ordner heisst
     * «Der Sandwald», die Quelle kennt «Der Sandwald: Erster Teil». Hier
     * lässt sich das in einem Zug richten.
     *
     * @param array<string, string> $params
     */
    public function zuordnen(array $params): string
    {
        $this->requireRole('manager');

        $item = $this->database->one('SELECT * FROM media_item WHERE id = ?', [(int) $params['id']]);

        if ($item === null) {
            http_response_code(404);

            return $this->render('error.twig', [
                'nav' => '', 'code' => 404, 'message' => 'Diesen Eintrag gibt es nicht.',
            ]);
        }

        $typ     = MediaType::from((string) $item['media_type']);
        $fabrik  = new MetadataFactory($this->config, new HttpClient());
        $quelle  = $fabrik->schluesselFuer($typ);
        $suche   = $this->param('q') !== '' ? $this->param('q') : (string) $item['title'];

        $treffer = [];
        $fehler  = null;

        if (!$fabrik->eingerichtet($quelle)) {
            $fehler = $fabrik->wasFehlt($quelle);
        } else {
            // Dieselbe Kette wie beim selbsttaetigen Abgleich: liefert die
            // erste Quelle nichts, kommt die zweite dran. Ohne das steht man
            // hier vor einer leeren Liste, obwohl es den Titel gibt — nur eben
            // nicht in der eigenen Plex-Bibliothek.
            foreach ($fabrik->ketteFuer($typ) as $schluessel) {
                try {
                    $anbieter = $fabrik->nach($schluessel);

                    foreach (array_slice($anbieter->search($suche, null, $typ), 0, 24) as $hit) {
                        $treffer[] = [
                            'id'         => $hit->providerId,
                            'quelle'     => $hit->quelle,
                            'titel'      => $hit->title,
                            'jahr'       => $hit->year,
                            'beschreibung' => $hit->overview,
                            'poster'     => $hit->posterPath,
                            'gewaehlt'   => $item['metadata_source'] === $hit->quelle
                                            && (string) $item['metadata_id'] === $hit->providerId,
                        ];
                    }
                } catch (\Throwable $problem) {
                    $fehler = $problem->getMessage();
                }

                if ($treffer !== []) {
                    $quelle = $schluessel;
                    $fehler = null;
                    break;
                }
            }
        }

        return $this->render('zuordnen.twig', [
            'nav'     => 'library',
            'item'    => $item,
            'suche'   => $suche,
            'quelle'  => MetadataFactory::uebersicht()[$quelle]['name'] ?? strtoupper($quelle),
            'treffer' => $treffer,
            'fehler'  => $fehler,
        ]);
    }

    /**
     * Übernimmt die Auswahl und stösst den Abgleich für diesen Eintrag an.
     *
     * @param array<string, string> $params
     */
    public function zuordnenSpeichern(array $params): string
    {
        $this->darfAendern('manager');

        $id   = (int) $params['id'];
        $item = $this->database->one('SELECT * FROM media_item WHERE id = ?', [$id]);

        if ($item === null) {
            return $this->json(['error' => 'Diesen Eintrag gibt es nicht.'], 404);
        }

        $kennung = $this->param('kennung');
        $quelle  = $this->param('quelle');

        if ($kennung === '' || $quelle === '') {
            return $this->json(['error' => 'Es fehlt die Auswahl.'], 422);
        }

        // Nur Quellen, die es gibt, und Kennungen in der Laenge der Spalte —
        // sonst endete der Strict-Modus von MariaDB mit einer Fehlerseite.
        if (!isset(MetadataFactory::uebersicht()[$quelle])
            || preg_match('/^[A-Za-z0-9:._-]{1,32}$/', $kennung) !== 1
        ) {
            return $this->json(['error' => 'Diese Auswahl kenne ich nicht.'], 422);
        }

        // Die Querverweise gehoeren zur alten Zuordnung und gehen mit; der
        // Abgleich traegt die der neuen ein. Bis 0.8.10 blieb die alte
        // TMDB-Nummer stehen: gesucht wurde weiter mit ihr, und eine Serie,
        // die man auf Plex umgestellt hatte, zog der Abgleich ueber sie auf
        // den alten TMDB-Eintrag zurueck.
        $tmdbId = $quelle === 'tmdb' && ctype_digit($kennung) ? (int) $kennung : null;

        if ($tmdbId !== null) {
            $schon = $this->database->one(
                'SELECT id, title FROM media_item WHERE media_type = ? AND tmdb_id = ? AND id <> ?',
                [(string) $item['media_type'], $tmdbId, $id]
            );

            if ($schon !== null) {
                return $this->json(['error' => sprintf(
                    'Diesen Titel gibt es schon als «%s». Lösche einen der beiden Einträge.',
                    (string) $schon['title']
                )], 409);
            }
        }

        $this->database->update('media_item', [
            'metadata_source' => $quelle,
            'metadata_id'     => $kennung,
            'tmdb_id'         => $tmdbId,
            'imdb_id'         => null,
            'tvdb_id'         => null,
            // Zurücksetzen, damit der Abgleich die Angaben neu holt statt sie
            // für aktuell zu halten.
            'last_info_sync'  => null,
        ], 'id = ?', [$id]);

        // Die Nummer zurückgeben, damit die Oberfläche auf den Auftrag warten
        // kann, statt neu zu laden, bevor gearbeitet wurde.
        return $this->json([
            'status'  => 'zugeordnet',
            'auftrag' => $this->queue->push('RefreshMetadata', ['item_id' => $id], priority: 1),
        ]);
    }

    /**
     * Nimmt eine Zuordnung zurück, etwa wenn sie falsch war.
     *
     * @param array<string, string> $params
     */
    public function zuordnungLoesen(array $params): string
    {
        $this->darfAendern('manager');

        $id = (int) $params['id'];

        // Die Querverweise gehen mit. Seit der Abgleich zuerst ueber sie
        // zuordnet, hielte sonst eine falsche TMDB-Nummer den Eintrag fest:
        // gelöst, und beim naechsten Lauf wieder derselbe falsche Titel.
        $this->database->update('media_item', [
            'metadata_source' => null,
            'metadata_id'     => null,
            'tmdb_id'         => null,
            'imdb_id'         => null,
            'tvdb_id'         => null,
            'last_info_sync'  => null,
        ], 'id = ?', [$id]);

        return $this->json(['status' => 'gelöst']);
    }

    /**
     * Ergänzt die Zeilen einer Bestandsseite um Anzahl, Fehlbestand und
     * belegten Platz.
     *
     * Als Unterabfrage je Zeile führte die Datenbank dreihundert einzelne
     * Abfragen aus und brauchte dafür siebzig Millisekunden. Gebündelt für die
     * hundert Titel der Seite sind es zwei Abfragen und vier Millisekunden.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function mitKennzahlen(array $items): array
    {
        if ($items === []) {
            return $items;
        }

        $ids   = array_map(static fn (array $z): int => (int) $z['id'], $items);
        $platz = implode(',', array_fill(0, count($ids), '?'));

        $einheiten = $this->database->keyed(
            "SELECT u.item_id,
                    COUNT(*) AS gesamt,
                    COUNT(DISTINCT CASE WHEN uf.file_id IS NOT NULL THEN u.id END) AS vorhanden
               FROM media_unit u
          LEFT JOIN unit_file uf ON uf.unit_id = u.id
              WHERE u.item_id IN ($platz)
                AND (u.air_date IS NULL OR u.air_date <= CURDATE())
           GROUP BY u.item_id",
            $ids
        );

        $belegt = $this->database->keyValue(
            "SELECT item_id, SUM(size) FROM media_file WHERE item_id IN ($platz) GROUP BY item_id",
            $ids
        );

        foreach ($items as $index => $zeile) {
            $id = (int) $zeile['id'];

            $items[$index]['unit_count']   = (int) ($einheiten[$id]['gesamt'] ?? 0);
            $items[$index]['have_count']   = (int) ($einheiten[$id]['vorhanden'] ?? 0);
            $items[$index]['size_on_disk'] = (int) ($belegt[$id] ?? 0);
        }

        return $items;
    }

    /**
     * Alle Einheiten eines Eintrags samt Zustand.
     *
     * Der Zustand ist das Herz der Oberflaeche: er entscheidet ueber das
     * Quadrat links in der Zeile und ist ueberall derselbe.
     *
     * @param int|null $medienStaffel Nur fuer diese Staffel werden die
     *        Medienangaben gelesen und aufbereitet; null heisst: fuer keine.
     *        Bei einer langen Serie sind das Hunderte Kilobyte JSON, gezeigt
     *        werden davon die einer Staffel.
     *
     * @return list<array<string, mixed>>
     */
    private function unitsWithState(int $itemId, ?int $medienStaffel = null): array
    {
        $medien = $medienStaffel === null
            ? 'NULL AS media_info'
            : 'IF(COALESCE(g.number, 0) = ?, f.media_info, NULL) AS media_info';

        $rows = $this->database->all(
            "SELECT u.id, u.number AS episode, u.title, u.overview, u.air_date, u.runtime,
                    g.number AS season,
                    f.id AS file_id, f.size, f.quality_id, f.quality_revision, f.relative_path,
                    f.media_source, f.languages, $medien,
                    q.title AS quality, q.`rank` AS quality_rank,
                    -- Der laufende Auftrag: je Folge der juengste, der weder
                    -- importiert noch gescheitert ist.
                    --
                    -- Vorher stand hier ein LEFT JOIN ueber queue_unit, und der
                    -- Zustandsfilter sass am queue_item. Die Verknuepfung eines
                    -- laengst importierten Auftrags blieb damit bestehen und
                    -- vervielfachte die Zeile: eine Folge, die zweimal geholt
                    -- wurde, stand zweimal in der Liste. Danach standen hier
                    -- fuenf gleiche Unterabfragen je Folge; jetzt bestimmt eine
                    -- Gruppierung den Auftrag einmal fuer alle Folgen.
                    lauf.queue_id, que.size AS queue_size, que.size_left,
                    que.status AS queue_status, que.title AS queue_title
               FROM media_unit u
          LEFT JOIN media_group g ON g.id = u.group_id
          LEFT JOIN unit_file uf ON uf.unit_id = u.id
          LEFT JOIN media_file f ON f.id = uf.file_id
          LEFT JOIN quality_definition q ON q.quality_id = f.quality_id
          LEFT JOIN (SELECT qu.unit_id, MAX(qi.id) AS queue_id
                       FROM queue_unit qu
                       JOIN queue_item qi ON qi.id = qu.queue_id
                       JOIN media_unit mu ON mu.id = qu.unit_id
                      WHERE mu.item_id = ? AND qi.status NOT IN ('imported', 'failed')
                   GROUP BY qu.unit_id) lauf ON lauf.unit_id = u.id
          LEFT JOIN queue_item que ON que.id = lauf.queue_id
              WHERE u.item_id = ?
           ORDER BY g.number ASC, u.number ASC",
            $medienStaffel === null ? [$itemId, $itemId] : [$medienStaffel, $itemId, $itemId]
        );

        // Die Angaben aus der Datei aufbereiten: die Vorlage soll anzeigen,
        // nicht rechnen. Fehlt media_info, bleibt der Schluessel leer — das
        // ist bei allem so, was vor 0.32.0 eingelesen wurde.
        $dateien      = array_map('intval', array_column($rows, 'file_id'));
        $umwandlungen = \App\Media\Umwandlung::zuDateien($this->database, $dateien);
        $aufraeumen   = \App\Media\Umwandlung::zuDateien($this->database, $dateien, 'spuren');

        foreach ($rows as $nummer => $zeile) {
            $rows[$nummer]['medien']     = null;
            $rows[$nummer]['umwandlung'] = $umwandlungen[(int) ($zeile['file_id'] ?? 0)] ?? null;
            $rows[$nummer]['aufraeumen'] = $aufraeumen[(int) ($zeile['file_id'] ?? 0)] ?? null;

            if (($zeile['media_info'] ?? null) === null) {
                continue;
            }

            $roh = json_decode((string) $zeile['media_info'], true);

            if (!is_array($roh)) {
                continue;
            }

            $info = \App\Media\MediaInfo::ausArray($roh);

            $rows[$nummer]['medien'] = [
                'video' => array_values(array_filter([
                    $info->videoCodec === null ? null : strtoupper($info->videoCodec),
                    $info->breite === null || $info->hoehe === null
                        ? null
                        : $info->breite . '×' . $info->hoehe,
                    $info->bildrate === null ? null : rtrim(rtrim(number_format($info->bildrate, 3, ',', ''), '0'), ',') . ' fps',
                    $info->hdr,
                    $this->bittiefe($info->farbraum),
                ])),
                'bitrate' => $info->videoBitrate ?? $info->bitrate,
                'bitrate_geschaetzt' => $info->videoBitrate === null,
                'dv5'     => $info->nurDolbyVision(),
                'laufzeit' => $info->laufzeitSekunden,
                'ton' => array_map(
                    static fn (array $spur): string => \App\Media\MediaInfo::tonZeile($spur),
                    $info->tonspuren
                ),
                'untertitel' => array_map(
                    static fn (array $spur): string => ($spur['sprache'] === null
                        ? 'ohne Sprachangabe'
                        : \App\Parser\Sprache::name((string) $spur['sprache']))
                        . (($spur['erzwungen'] ?? false) ? ' (erzwungen)' : ''),
                    $info->untertitelspuren
                ),
            ];
        }

        $cutoffRank = (int) $this->database->scalar(
            'SELECT qd.`rank` FROM media_item i
               JOIN quality_profile p ON p.id = i.quality_profile_id
               JOIN quality_definition qd ON qd.quality_id = p.cutoff_quality_id
              WHERE i.id = ?',
            [$itemId]
        );

        $today = date('Y-m-d');

        foreach ($rows as $index => $row) {
            $rows[$index]['state'] = match (true) {
                $row['file_id'] !== null && (int) $row['quality_rank'] >= $cutoffRank => 'complete',
                $row['file_id'] !== null                                              => 'upgradable',
                $row['queue_id'] !== null                                             => 'downloading',
                $row['air_date'] !== null && (string) $row['air_date'] > $today        => 'unaired',
                default                                                               => 'missing',
            };

            $rows[$index]['progress'] = $row['queue_size'] > 0
                ? (int) round((($row['queue_size'] - $row['size_left']) / $row['queue_size']) * 100)
                : 0;
        }

        return $rows;
    }
}
