<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Core\HttpClient;
use App\Core\HttpClientInterface;
use App\Metadata\Neuerscheinung;
use App\Metadata\Serienstart;
use App\Metadata\TmdbClient;
use App\Task\AbstractTask;
use App\Task\TaskProgress;

/**
 * Holt Kinostarts, digitale Veroeffentlichungen und Serienstarts fuer den
 * Kalender.
 *
 * Gedacht ist das fuer die Frage, die ein Bestand allein nicht beantwortet:
 * *ab wann* gibt es einen Film ueberhaupt, und wann faengt eine Serie an, die
 * noch niemand hier verfolgt? Der Kinostart ist Information, der digitale
 * Termin ist der brauchbare — ab ihm fuehrt den Film auch ein Indexer.
 *
 * Die Titel stehen absichtlich nicht im Bestand. Sie bekommen keine
 * media_item-Zeile, sondern eigene Tabellen: ein Eintrag ohne Wurzelordner,
 * ohne Profil und ohne Absicht stuende sonst prompt unter «In Bearbeitung»
 * und wuerde gesucht.
 *
 * «Blockbuster, nicht jeder Quark» heisst: je Monat die beliebtesten. Bis
 * 0.8.28 war es eine feste Schwelle auf der Beliebtheit von TMDB, und die
 * traf die falschen. Beliebt wird ein Film bei TMDB erst kurz vor seinem
 * Start; Monate vorher liegen auch die grossen weit unten, waehrend kleine
 * kurz vor ihrem Start darueber stehen. Innerhalb eines Monats sind alle etwa
 * gleich weit weg, und dort sagt die Reihenfolge, was die Schwelle nicht sagen
 * konnte. Die Mindestbeliebtheit bleibt als Boden fuer ruhige Monate.
 *
 * Eine Bewertungsschwelle taugt fuer Filme nicht: vor dem Start hat ein Film
 * noch keine Stimmen. Fuer neue Staffeln laufender Serien taugt sie, und dort
 * gilt sie auch.
 *
 * Und neu muss ein Film sein. Die Suche nach Terminen findet auch
 * Wiederauffuehrungen: die Ausstrahlung eines alten Films im Fernsehen, die
 * Jubilaeumsvorfuehrung im Kino. Jeder Treffer wird deshalb einzeln
 * nachgefragt, und nur sein erster Termin der Art kommt in den Kalender,
 * siehe {@see Neuerscheinung}. Von einer Serie zaehlt nur der Start einer
 * Staffel, siehe {@see Serienstart}.
 */
class UpcomingReleasesTask extends AbstractTask
{
    /** Kinostart und digitale Veroeffentlichung. Reihenfolge zaehlt, siehe TmdbClient. */
    private const TYPEN = [3 => '3|2', 4 => '4'];

    /**
     * Seiten zu zwanzig Treffern je Monat und Art. Unter den Treffern sind
     * Wiederauffuehrungen und laufende Staffeln, die keinen Platz bekommen;
     * drei Seiten reichen fuer ein Dutzend, das ihn bekommt.
     */
    private const SEITEN_JE_MONAT = 3;

    /** Unter so vielen Stimmen sagt eine Bewertung noch nichts. */
    private const MIN_STIMMEN = 200;

    private const MONATE = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli',
                            'August', 'September', 'Oktober', 'November', 'Dezember'];

    /**
     * Die Termine je Film und die Angaben je Serie, einmal je Lauf gefragt:
     * ein Film mit Kinostart und Heimkinotermin kostet so nur eine Anfrage,
     * eine Serie, die in jedem Monat sendet, ebenso. null heisst, TMDB hat
     * nicht geantwortet.
     *
     * @var array<int, array<string, mixed>|null>
     */
    private array $termine = [];

    /** @var array<int, array<string, mixed>|null> */
    private array $serien = [];

    /** Ohne Antwort von TMDB in diesem Lauf, je Art, und zuletzt am Stueck. */
    private int $filmAusfaelle = 0;
    private int $serienAusfaelle = 0;
    private int $ausfaelleAmStueck = 0;
    private int $nichtGefragt = 0;
    private string $letzterAusfall = '';

    /** @var array<string, true> «Art:Film» aller Treffer, die dieser Lauf beurteilt hat */
    private array $gesehen = [];

    /** @var array<string, true> Was dieser Lauf gemerkt hat, damit kein Monat es zweimal zaehlt */
    private array $gemerkt = [];

    /** @var array<string, string> Je «Art:Film» der Grund, warum er nicht neu ist */
    private array $nichtNeu = [];

    private int $schritt = 0;
    private int $schritte = 1;

    /** Nach so vielen Fehlschlaegen am Stueck ist TMDB gerade nicht zu erreichen. */
    private const AUFGEBEN_NACH = 5;

    protected function httpClient(): HttpClientInterface
    {
        return new HttpClient();
    }

    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        $filme  = (string) $this->config->setting('kalender_filmtermine', '1') === '1';
        $serien = (string) $this->config->setting('kalender_serienstarts', '1') === '1';

        if (!$filme && !$serien) {
            $progress->report(100, 'Film- und Serientermine sind abgeschaltet.');

            return;
        }

        $schluessel = (string) ($this->config->setting('tmdb_api_key') ?? '');

        if (trim($schluessel) === '') {
            $meldung = 'Ohne TMDB-Schlüssel gibt es keine Film- und Serientermine.';
            $this->logger->warn($meldung);
            $progress->report(100, $meldung);

            return;
        }

        $region      = strtoupper(substr((string) $this->config->setting('kalender_region', 'DE'), 0, 2));
        $beliebtheit = (float) $this->config->setting('kalender_beliebtheit', '5');
        $jeMonat     = max(1, (int) $this->config->setting('kalender_je_monat', '10'));
        $tage        = max(7, (int) $this->config->setting('kalender_tage', '180'));
        $bewertung   = (float) $this->config->setting('kalender_bewertung', '7.5');

        // Rueckwaerts eine Woche: ein Film, der letzten Freitag digital
        // erschienen ist, ist genau der, den man jetzt sucht.
        $von = date('Y-m-d', strtotime('-7 days'));
        $bis = date('Y-m-d', strtotime("+$tage days"));

        $tmdb = new TmdbClient(
            $this->httpClient(),
            $schluessel,
            (string) $this->config->setting('metadata_language', 'de-DE')
        );

        $this->termine           = [];
        $this->serien            = [];
        $this->filmAusfaelle     = 0;
        $this->serienAusfaelle   = 0;
        $this->ausfaelleAmStueck = 0;
        $this->nichtGefragt      = 0;
        $this->letzterAusfall    = '';
        $this->gesehen           = [];
        $this->gemerkt           = [];
        $this->nichtNeu          = [];

        $monate         = self::monate($von, $bis, $jeMonat);
        $this->schritt  = 0;
        $this->schritte = max(1, count($monate) * (($filme ? 2 : 0) + ($serien ? 2 : 0)));

        $bilanz = [];

        if ($filme) {
            $bilanz[] = $this->filmtermine($tmdb, $monate, $region, $von, $bis, $beliebtheit, $progress);
        }

        if ($serien) {
            $bilanz[] = $this->serienstarts($tmdb, $monate, $von, $bis, $beliebtheit, $bewertung, $progress);
        }

        $this->berichten(implode(' ', $bilanz), $progress);
    }

    /** Bilanz, Wiederauffuehrungen und Ausfaelle ins Protokoll, die Bilanz auch an den Auftrag. */
    private function berichten(string $bilanz, TaskProgress $progress): void
    {
        $this->logger->info($bilanz);

        if ($this->nichtNeu !== []) {
            $liste = array_values($this->nichtNeu);
            $this->logger->info('Nicht neu, deshalb nicht im Kalender: ' . implode('; ', array_slice($liste, 0, 12))
                . (count($liste) > 12 ? sprintf(' und %d weitere.', count($liste) - 12) : '.'));
        }

        // Eine Zeile fuer alle, nicht eine je Titel: fiel TMDB aus, standen
        // sonst sechsundzwanzig gleiche Warnungen untereinander.
        if ($this->filmAusfaelle + $this->serienAusfaelle > 0) {
            $wofuer = [];

            if ($this->filmAusfaelle > 0) {
                $wofuer[] = sprintf('%d %s', $this->filmAusfaelle, $this->filmAusfaelle === 1 ? 'Film' : 'Filme');
            }

            if ($this->serienAusfaelle > 0) {
                $wofuer[] = sprintf('%d %s', $this->serienAusfaelle, $this->serienAusfaelle === 1 ? 'Serie' : 'Serien');
            }

            $this->logger->warn(sprintf(
                'TMDB lieferte für %s keine Termine (%s)%s. Deren Kalendereinträge bleiben, wie sie sind; '
                . 'der nächste Lauf fragt wieder.',
                implode(' und ', $wofuer),
                rtrim($this->letzterAusfall, '. '),
                $this->nichtGefragt > 0
                    ? sprintf(', nach %d Fehlschlägen am Stück wurden %d weitere nicht mehr gefragt',
                        self::AUFGEBEN_NACH, $this->nichtGefragt)
                    : ''
            ));
        }

        $progress->report(100, $bilanz);
    }

    /**
     * Kinostarts und digitale Termine, je Monat die beliebtesten neuen.
     *
     * @param list<array{0: string, 1: string, 2: int}> $monate
     */
    private function filmtermine(
        TmdbClient $tmdb,
        array $monate,
        string $region,
        string $von,
        string $bis,
        float $beliebtheit,
        TaskProgress $progress,
    ): string {
        $gesamt    = 0;
        $verworfen = 0;

        /** @var array<string, array{termin: ?string, grund: ?string}> $urteile */
        $urteile = [];

        foreach (self::TYPEN as $typ => $filter) {
            foreach ($monate as [$anfang, $ende, $plaetze]) {
                $this->fortschritt($progress, ($typ === Neuerscheinung::KINO ? 'Kinostarts ' : 'Digital ')
                    . self::monat($anfang));

                $behalten = 0;

                for ($seite = 1; $seite <= self::SEITEN_JE_MONAT && $behalten < $plaetze; $seite++) {
                    try {
                        $treffer = $tmdb->kommende($anfang, $ende, $filter, $region, $seite);
                    } catch (\Throwable $problem) {
                        // Antwortet TMDB auf die Suche nicht, dann auch fuer
                        // den naechsten Monat nicht: eine Warnung je Art.
                        $this->logger->warn(sprintf('TMDB (%s, Seite %d): %s',
                            $filter, $seite, $problem->getMessage()));
                        continue 3;
                    }

                    if ($treffer === []) {
                        break;
                    }

                    foreach ($treffer as $stelle => $film) {
                        if ((float) ($film['popularity'] ?? 0) < $beliebtheit) {
                            // Nach Beliebtheit sortiert: ab hier wird es nur
                            // noch unbekannter, die restlichen Seiten sparen
                            // wir uns. Bis 0.8.6 stand hier «continue 2», und
                            // das holte trotzdem jede weitere Seite.
                            $verworfen += count($treffer) - $stelle;
                            break 2;
                        }

                        $id       = (int) $film['id'];
                        $gemeldet = substr((string) $film['release_date'], 0, 10);

                        // Ein gemeldeter Termin ausserhalb des Fensters ist der
                        // erste Termin der Art, und den Treffer hat ein
                        // spaeterer ausgeloest: ein Klassiker kommt mit dem
                        // Kinostart von 1978, obwohl die Jubilaeumsvorfuehrung
                        // 2027 gefunden wurde. Das ist nie neu, und eine
                        // Nachfrage braucht es dafuer nicht.
                        if ($gemeldet < $von || $gemeldet > $bis) {
                            continue;
                        }

                        $schluessel = $typ . ':' . $id;

                        if (!isset($urteile[$schluessel])) {
                            $angaben = $this->termineVon($tmdb, $id);

                            if ($angaben === null) {
                                continue;
                            }

                            $this->gesehen[$schluessel] = true;

                            $urteil = $urteile[$schluessel]
                                    = Neuerscheinung::bewerte($typ, $angaben, $region, $von, $bis, $gemeldet);

                            if ($urteil['termin'] === null) {
                                $this->vergessen($typ, $id);

                                if ($urteil['grund'] !== null) {
                                    $this->nichtNeu[$schluessel] = $this->beschreibe(
                                        (string) ($film['title'] ?? ''), $typ, $gemeldet, $urteil['grund']);
                                }
                            }
                        }

                        $termin = $urteile[$schluessel]['termin'];

                        // Jeder Termin zaehlt in seinem Monat. Gefunden hat ihn
                        // hier vielleicht ein anderer derselben Art: die
                        // Vorpremiere Ende Dezember, der Kinostart im Januar.
                        if ($termin === null || $termin < $anfang || $termin > $ende
                            || isset($this->gemerkt[$schluessel])
                        ) {
                            continue;
                        }

                        $film['release_date'] = $termin;
                        $this->merken($typ, $film);
                        $this->gemerkt[$schluessel] = true;
                        $gesamt++;

                        if (++$behalten >= $plaetze) {
                            break 2;
                        }
                    }
                }
            }
        }

        // Was ein frueherer Lauf gemerkt hat und TMDB diesmal nicht mehr
        // nennt, etwa weil andere Filme im Monat beliebter geworden sind,
        // bleibt bis zu seinem Termin stehen. Geprueft wird es trotzdem: bis
        // 0.8.6 kamen auch Wiederauffuehrungen in die Tabelle, und die sollen
        // nicht warten, bis ihr Tag vorbei ist.
        foreach ($this->database->all(
            'SELECT id, tmdb_id, release_type, release_date, title
               FROM upcoming_release
              WHERE release_date BETWEEN ? AND ?',
            [$von, $bis]
        ) as $zeile) {
            $typ = (int) $zeile['release_type'];
            $id  = (int) $zeile['tmdb_id'];

            if (isset($this->gesehen[$typ . ':' . $id])) {
                continue;
            }

            $angaben = $this->termineVon($tmdb, $id);

            if ($angaben === null) {
                continue;
            }

            $tag    = (string) $zeile['release_date'];
            $urteil = Neuerscheinung::bewerte($typ, $angaben, $region, $von, $bis, $tag);

            if ($urteil['termin'] === null) {
                $this->database->execute('DELETE FROM upcoming_release WHERE id = ?', [(int) $zeile['id']]);

                if ($urteil['grund'] !== null) {
                    $this->nichtNeu[$typ . ':' . $id] = $this->beschreibe((string) $zeile['title'], $typ, $tag, $urteil['grund']);
                }
            } elseif ($urteil['termin'] !== $tag) {
                $this->database->execute(
                    'UPDATE upcoming_release SET release_date = ? WHERE id = ?',
                    [$urteil['termin'], (int) $zeile['id']]
                );
            }
        }

        // Was aus dem Fenster gefallen ist, verschwindet. Sonst wuechse die
        // Tabelle unbegrenzt und der Kalender zeigte Termine von vorgestern.
        $entfernt = $this->database->execute(
            'DELETE FROM upcoming_release WHERE release_date < ? OR release_date > ?',
            [$von, $bis]
        )->rowCount();

        return sprintf(
            '%d Termine gemerkt, %d wegen zu geringer Beliebtheit übergangen, %d nicht neu, %d abgelaufene entfernt.',
            $gesamt,
            $verworfen,
            count($this->nichtNeu),
            $entfernt
        );
    }

    /**
     * Neue Serien und neue Staffeln hoch bewerteter Serien, je Monat die
     * beliebtesten. Was im Bestand ist, steht ohnehin mit jeder Folge im
     * Kalender und wird hier uebergangen.
     *
     * Eine neue Serie braucht eine Beschreibung in der eingestellten Sprache.
     * Ohne sie waeren die beliebtesten neuen Serien eines Monats vor allem
     * fremdsprachige Dauerserien, die hier niemand zeigt; was in Deutschland
     * startet, hat bei TMDB in aller Regel schon vorher einen deutschen Text.
     *
     * @param list<array{0: string, 1: string, 2: int}> $monate
     */
    private function serienstarts(
        TmdbClient $tmdb,
        array $monate,
        string $von,
        string $bis,
        float $beliebtheit,
        float $bewertung,
        TaskProgress $progress,
    ): string {
        $bestand = array_flip(array_map('intval', array_column($this->database->all(
            "SELECT tmdb_id FROM media_item WHERE media_type = 'series' AND tmdb_id IS NOT NULL"
        ), 'tmdb_id')));

        $gesamt = 0;

        foreach (['neu', 'staffel'] as $art) {
            foreach ($monate as [$anfang, $ende, $plaetze]) {
                $this->fortschritt($progress, ($art === 'neu' ? 'Neue Serien ' : 'Neue Staffeln ')
                    . self::monat($anfang));

                $behalten = 0;

                for ($seite = 1; $seite <= self::SEITEN_JE_MONAT && $behalten < $plaetze; $seite++) {
                    try {
                        $treffer = $art === 'neu'
                            ? $tmdb->neueSerien($anfang, $ende, $seite)
                            : $tmdb->laufendeSerien($anfang, $ende, $bewertung, self::MIN_STIMMEN, $seite);
                    } catch (\Throwable $problem) {
                        $this->logger->warn(sprintf('TMDB (%s, Seite %d): %s',
                            $art === 'neu' ? 'neue Serien' : 'neue Staffeln', $seite, $problem->getMessage()));
                        continue 3;
                    }

                    if ($treffer === []) {
                        break;
                    }

                    foreach ($treffer as $serie) {
                        if ((float) ($serie['popularity'] ?? 0) < $beliebtheit) {
                            break 2;
                        }

                        $id = (int) $serie['id'];

                        if (isset($bestand[$id])) {
                            continue;
                        }

                        if ($art === 'neu') {
                            $tag    = substr((string) ($serie['first_air_date'] ?? ''), 0, 10);
                            $starts = trim((string) ($serie['overview'] ?? '')) !== ''
                                   && $tag >= $anfang && $tag <= $ende
                                ? [['staffel' => 1, 'termin' => $tag]]
                                : [];
                        } else {
                            $angaben = $this->serieVon($tmdb, $id);

                            if ($angaben === null) {
                                continue;
                            }

                            $starts = Serienstart::staffeln($angaben, $anfang, $ende);
                        }

                        foreach ($starts as $start) {
                            $schluessel = 'serie:' . $id . ':' . $start['staffel'];

                            if (isset($this->gemerkt[$schluessel])) {
                                continue;
                            }

                            $this->merkeStart($id, $start['staffel'], $start['termin'], $serie);
                            $this->gemerkt[$schluessel] = true;
                            $gesamt++;

                            if (++$behalten >= $plaetze) {
                                break 3;
                            }
                        }
                    }
                }
            }
        }

        // Wie bei den Filmen: Gemerktes bleibt bis zu seinem Tag, aber ein
        // verschobener Start zieht mit, und eine Serie, die inzwischen im
        // Bestand ist, steht dort schon mit jeder Folge.
        $verschoben = 0;

        foreach ($this->database->all(
            'SELECT id, tmdb_id, season, air_date FROM upcoming_series WHERE air_date BETWEEN ? AND ?',
            [$von, $bis]
        ) as $zeile) {
            $id = (int) $zeile['tmdb_id'];

            if (isset($this->gemerkt['serie:' . $id . ':' . (int) $zeile['season']])) {
                continue;
            }

            if (isset($bestand[$id])) {
                $this->database->execute('DELETE FROM upcoming_series WHERE id = ?', [(int) $zeile['id']]);
                continue;
            }

            $angaben = $this->serieVon($tmdb, $id);

            if ($angaben === null) {
                continue;
            }

            $termin = null;

            foreach (Serienstart::staffeln($angaben, $von, $bis) as $start) {
                if ($start['staffel'] === (int) $zeile['season']) {
                    $termin = $start['termin'];
                }
            }

            if ($termin === null) {
                $this->database->execute('DELETE FROM upcoming_series WHERE id = ?', [(int) $zeile['id']]);
                $verschoben++;
            } elseif ($termin !== (string) $zeile['air_date']) {
                $this->database->execute('UPDATE upcoming_series SET air_date = ? WHERE id = ?',
                    [$termin, (int) $zeile['id']]);
                $verschoben++;
            }
        }

        $entfernt = $this->database->execute(
            'DELETE FROM upcoming_series WHERE air_date < ? OR air_date > ?',
            [$von, $bis]
        )->rowCount();

        return sprintf(
            'Serien: %d %s gemerkt, %d verschoben oder abgesagt, %d abgelaufene entfernt.',
            $gesamt,
            $gesamt === 1 ? 'Start' : 'Starts',
            $verschoben,
            $entfernt
        );
    }

    /**
     * Das Fenster in Kalendermonaten, der erste und der letzte angeschnitten.
     *
     * Ein angeschnittener Monat bekommt anteilig Platz: neun Tage im Juni
     * sind kein ganzer Monat, und am Ende des Fensters staenden sonst so
     * viele Termine in einer Woche wie anderswo in einem Monat.
     *
     * @return list<array{0: string, 1: string, 2: int}> Anfang, Ende, Plaetze
     */
    private static function monate(string $von, string $bis, int $jeMonat): array
    {
        $monate = [];
        $anfang = $von;

        while ($anfang <= $bis) {
            $ende   = min($bis, date('Y-m-t', (int) strtotime($anfang)));
            $breite = (int) round((strtotime($ende . ' 12:00') - strtotime($anfang . ' 12:00')) / 86400) + 1;

            $monate[] = [$anfang, $ende, max(1, (int) ceil($jeMonat * $breite / (int) date('t', (int) strtotime($anfang))))];
            $anfang   = date('Y-m-d', (int) strtotime($ende . ' 12:00 +1 day'));
        }

        return $monate;
    }

    private static function monat(string $tag): string
    {
        return self::MONATE[(int) substr($tag, 5, 2) - 1] . ' ' . substr($tag, 0, 4);
    }

    private function fortschritt(TaskProgress $progress, string $was): void
    {
        $progress->report(min(95, (int) round($this->schritt++ / $this->schritte * 100)), $was);
    }

    /**
     * Ohne Antwort bleibt alles, wie es ist: nichts Neues gemerkt, nichts
     * Gemerktes geloescht. Der naechste Lauf fragt wieder.
     *
     * Abgefangen werden nur Ausnahmen von TMDB und der Verbindung. Ein
     * Programmfehler (\Error) bricht den Lauf ab und steht einmal im
     * Protokoll. In 0.8.7 fing diese Stelle alles ab, und ein Fehler im Code
     * wurde zu einer Warnung je Film, waehrend der Lauf als erledigt galt.
     *
     * @return array<string, mixed>|null
     */
    private function termineVon(TmdbClient $tmdb, int $id): ?array
    {
        if (!array_key_exists($id, $this->termine)) {
            $this->termine[$id] = $this->einzeln(static fn (): array => $tmdb->termine($id), $this->filmAusfaelle);
        }

        return $this->termine[$id];
    }

    /** @return array<string, mixed>|null */
    private function serieVon(TmdbClient $tmdb, int $id): ?array
    {
        if (!array_key_exists($id, $this->serien)) {
            $this->serien[$id] = $this->einzeln(static fn (): array => $tmdb->serienTermine($id), $this->serienAusfaelle);
        }

        return $this->serien[$id];
    }

    /**
     * Eine Einzelabfrage. Nach {@see AUFGEBEN_NACH} Fehlschlaegen am Stueck
     * wird nicht mehr gefragt, egal ob nach Film oder Serie: TMDB ist dann
     * fuer beides nicht da.
     *
     * @param callable(): array<string, mixed> $frage
     * @return array<string, mixed>|null
     */
    private function einzeln(callable $frage, int &$ausfaelle): ?array
    {
        if ($this->ausfaelleAmStueck >= self::AUFGEBEN_NACH) {
            $this->nichtGefragt++;

            return null;
        }

        try {
            $antwort                 = $frage();
            $this->ausfaelleAmStueck = 0;

            return $antwort;
        } catch (\Exception $problem) {
            $this->letzterAusfall = $problem->getMessage();
            $ausfaelle++;
            $this->ausfaelleAmStueck++;

            return null;
        }
    }

    private function beschreibe(string $titel, int $typ, string $tag, string $grund): string
    {
        return sprintf(
            '%s (%s %s): %s',
            $titel === '' ? 'Ohne Titel' : $titel,
            $typ === Neuerscheinung::KINO ? 'Kino' : 'Heimkino',
            date('d.m.Y', (int) strtotime($tag)),
            $grund
        );
    }

    private function vergessen(int $typ, int $id): void
    {
        $this->database->execute(
            'DELETE FROM upcoming_release WHERE tmdb_id = ? AND release_type = ?',
            [$id, $typ]
        );
    }

    /** @param array<string, mixed> $film */
    private function merken(int $typ, array $film): void
    {
        $this->database->execute(
            'INSERT INTO upcoming_release
                (tmdb_id, release_type, release_date, title, original_title, overview, poster_path, popularity, fetched_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
                release_date = VALUES(release_date),
                title        = VALUES(title),
                original_title = VALUES(original_title),
                overview     = VALUES(overview),
                poster_path  = VALUES(poster_path),
                popularity   = VALUES(popularity),
                fetched_at   = NOW()',
            [
                (int) $film['id'],
                $typ,
                substr((string) $film['release_date'], 0, 10),
                mb_substr((string) ($film['title'] ?? 'Ohne Titel'), 0, 255),
                isset($film['original_title']) ? mb_substr((string) $film['original_title'], 0, 255) : null,
                $film['overview'] ?? null,
                $film['poster_path'] ?? null,
                (float) ($film['popularity'] ?? 0),
            ]
        );
    }

    /** @param array<string, mixed> $serie Treffer aus /discover/tv */
    private function merkeStart(int $id, int $staffel, string $termin, array $serie): void
    {
        $this->database->execute(
            'INSERT INTO upcoming_series
                (tmdb_id, season, air_date, title, original_title, overview, poster_path, popularity, vote_average, fetched_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
                air_date       = VALUES(air_date),
                title          = VALUES(title),
                original_title = VALUES(original_title),
                overview       = VALUES(overview),
                poster_path    = VALUES(poster_path),
                popularity     = VALUES(popularity),
                vote_average   = VALUES(vote_average),
                fetched_at     = NOW()',
            [
                $id,
                $staffel,
                $termin,
                mb_substr((string) ($serie['name'] ?? $serie['original_name'] ?? 'Ohne Titel'), 0, 255),
                isset($serie['original_name']) ? mb_substr((string) $serie['original_name'], 0, 255) : null,
                ($serie['overview'] ?? '') === '' ? null : $serie['overview'],
                $serie['poster_path'] ?? null,
                (float) ($serie['popularity'] ?? 0),
                isset($serie['vote_count']) && (int) $serie['vote_count'] > 0 ? (float) ($serie['vote_average'] ?? 0) : null,
            ]
        );
    }
}
