<?php

declare(strict_types=1);

namespace App\Indexer;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpClientInterface;
use App\Core\Logger;
use App\Decision\Decision;
use App\Decision\ReleaseCandidate;
use App\Decision\Specifications;
use App\Domain\MediaType;
use App\Domain\QualityProfile;
use App\Library\ReleaseMatcher;
use App\Parser\ReleaseParser;

/**
 * Sucht beim Indexer und bewertet, was zurueckkommt — ohne etwas zu holen.
 *
 * Die selbsttaetige Suche nimmt das Beste und verwirft den Rest stillschweigend.
 * Das ist im Alltag richtig, aber wenn sie nichts findet, steht man ratlos da:
 * Hat der Indexer nichts? Wurde alles abgelehnt? Und wenn ja, warum?
 *
 * Diese Klasse liefert alles, was der Indexer hergibt, samt Urteil und
 * Ablehnungsgruenden. Was daraus wird, entscheidet dann ein Mensch.
 */
final class ReleaseSuche
{
    private readonly ReleaseParser $parser;
    private readonly Specifications $pruefungen;
    private readonly NewznabClient $newznab;

    private readonly \App\Indexer\Anfragezaehler $zaehler;
    private readonly IndexerFactory $indexer;
    private readonly ReleaseMatcher $zuordner;

    /** @var array<int, QualityProfile> */
    private array $profile = [];

    public function __construct(
        private readonly Database $database,
        Config $config,
        HttpClientInterface $http,
        ?Logger $logger = null,
    ) {
        $this->parser     = new ReleaseParser();
        $this->zaehler    = new \App\Indexer\Anfragezaehler($database);
        $this->newznab    = (new NewznabClient($http, $logger ?? new Logger($database, 'releasesuche', false)))
            ->mitZaehler($this->zaehler);
        $this->indexer    = new IndexerFactory($database);
        $this->pruefungen = new Specifications($database, $config);
        $this->zuordner   = new ReleaseMatcher($database, $this->parser);
    }

    /**
     * Sucht frei nach einem Begriff, ohne Eintrag im Bestand.
     *
     * Damit laesst sich nachsehen, ob es zu einem Titel ueberhaupt etwas gibt,
     * bevor man ihn aufnimmt. Ein Urteil ueber die Qualitaet faellt hier nicht
     * — dafuer braeuchte es einen Eintrag mit Vorgeschichte, und "ist das eine
     * Aufwertung" hat ohne vorhandene Datei keine Antwort.
     *
     * Die Sprache ist etwas anderes. Sie haengt nicht am einzelnen Titel,
     * sondern am Profil, und wer nur deutsche Filme will, will auch beim
     * Nachsehen keine englischen. Deshalb filtert $profil hier, obwohl sonst
     * nichts beurteilt wird.
     *
     * @return array{treffer:list<array<string, mixed>>, fehler:list<string>,
     *               auskunft:list<array<string, mixed>>}
     */
    public function frei(string $begriff, ?MediaType $art = null, ?QualityProfile $profil = null): array
    {
        // Fuer die Handsuche gibt es ein eigenes Merkmal. Es stand seit dem
        // Grundschema in der Tabelle und wurde nie gelesen: wer einen Indexer
        // nur fuer die selbsttaetige Suche wollte, bekam ihn trotzdem hier.
        $indexer = $this->indexer->forInteractive();

        if ($indexer === []) {
            // Auch hier mit Auskunft, wenn auch leerer: der Aufrufer soll sich
            // nicht fragen muessen, ob es den Schluessel diesmal gibt.
            return [
                'treffer'  => [],
                'fehler'   => ['Es ist kein Indexer für die Suche eingerichtet.'],
                'auskunft' => [],
            ];
        }

        $treffer  = [];
        $fehler   = [];
        $gesehen  = [];
        // Was jeder Indexer beigetragen hat. Ohne diese Auskunft sieht «kein
        // Indexer hat etwas geliefert» genauso aus wie «alles herausgefiltert»
        // — und man sucht den Fehler an der falschen Stelle.
        $auskunft = [];

        foreach ($indexer as $eintragIndexer) {
            // Erst das selbstgesetzte Limit, dann fragen. Wer sein Kontingent
            // kennt, hoert lieber selbst auf, als sich abweisen zu lassen —
            // eine Absage kostet beim Anbieter ja auch wieder eine Anfrage.
            if ($this->zaehler->erschoepft($eintragIndexer)) {
                $auskunft[] = [
                    'indexer'    => (string) $eintragIndexer['name'],
                    'kategorien' => '—',
                    'beitraege'  => 0,
                    'meldung'    => sprintf(
                        'Grenze erreicht (%d Anfragen in 24 Stunden)%s',
                        $this->zaehler->stand((int) $eintragIndexer['id']),
                        ($frei = $this->zaehler->naechsteFreigabe((int) $eintragIndexer['id'])) === null
                            ? ''
                            : ', wieder ab ' . $frei
                    ),
                ];

                continue;
            }

            try {
                $releases = $this->newznab->frei($eintragIndexer, $begriff, $art);
                $this->indexer->markSuccess((int) $eintragIndexer['id']);
            } catch (\App\Indexer\IndexerUeberlastet $absage) {
                // Abgewunken, nicht gesucht. Das gehoert in die Auskunft, sonst
                // sieht es aus wie «nichts gefunden».
                //
                // Und es gehoert vermerkt: bisher lernte die Handsuche aus
                // einer Absage gar nichts. Wer zweimal hintereinander suchte,
                // klopfte zweimal an derselben verschlossenen Tuer — und
                // verlaengerte die Sperre, statt sie abzuwarten. Die
                // selbsttaetigen Laeufe setzen den Indexer laengst aus; das
                // hier tut jetzt dasselbe.
                $this->indexer->markFailure((int) $eintragIndexer['id'], 1);

                $fehler[]   = $absage->getMessage()
                    . ' Foyer fragt ihn eine Weile nicht mehr.';
                $auskunft[] = [
                    'indexer'    => (string) $eintragIndexer['name'],
                    'kategorien' => '—',
                    'beitraege'  => 0,
                    // Der Grund des Indexers, wenn er einen nennt («Request
                    // limit reached»), sonst der Status.
                    'meldung'    => ($this->newznab->letzteMeldung() ?? 'zu viele Anfragen (HTTP 429)') . ', ausgesetzt',
                ];
                continue;
            } catch (\Throwable $problem) {
                if ($problem instanceof IndexerAbgelehnt) {
                    $this->indexer->markFailure((int) $eintragIndexer['id'], IndexerAbgelehnt::STUFE);

                    // Auch in die Auskunft: sonst fehlt der Indexer dort, als
                    // haette man ihn gar nicht gefragt.
                    $auskunft[] = [
                        'indexer'    => (string) $eintragIndexer['name'],
                        'kategorien' => '—',
                        'beitraege'  => 0,
                        'meldung'    => $this->newznab->letzteMeldung() ?? 'Zugang abgelehnt',
                    ];
                }

                $fehler[] = sprintf('%s: %s', $eintragIndexer['name'], $problem->getMessage());
                continue;
            }

            // Hat der Indexer statt einer Liste einen Fehler geschickt, gehoert
            // der hierher und nicht nur ins Protokoll: «Schluessel abgelehnt»
            // und «nichts gefunden» sahen bisher beide wie «0 Beitraege» aus.
            $meldung = $this->newznab->letzteMeldung();

            $auskunft[] = [
                'indexer'    => (string) $eintragIndexer['name'],
                'kategorien' => $art === null
                    ? 'alle'
                    : $this->newznab->kategorienFuer($eintragIndexer, $art),
                'beitraege'  => count($releases),
                'meldung'    => $meldung,
            ];

            if ($meldung !== null) {
                $fehler[] = sprintf('%s meldet: %s', $eintragIndexer['name'], $meldung);
            }

            foreach ($releases as $release) {
                $zerlegt = $this->parser->parse($release->title);

                // Beide Quellen zusammen, nicht eine statt der anderen: der
                // Indexer kennt oft die Originalsprache, der Name die
                // zusaetzlichen Tonspuren. Sagt keiner etwas, bleibt es
                // unbekannt und wird auch so ausgewiesen.
                $sprache  = \App\Parser\Sprache::zusammen($release->sprachen, $release->title);
                $sprachen = $sprache['sprachen'];
                $herkunft = $sprache['herkunft'];

                $qualitaetsId = $zerlegt?->quality?->qualityId ?? 0;

                $eintragNeu = [
                    'titel'      => $release->title,
                    'indexer'    => $eintragIndexer['name'],
                    'indexer_id' => (int) $eintragIndexer['id'],
                    'groesse'    => $release->size,
                    'alter'      => $release->publishedAt === null
                        ? null
                        : (int) $release->publishedAt->diff(new \DateTimeImmutable())->days,
                    'erkannt'    => $zerlegt?->title,
                    'jahr'       => $zerlegt?->year,
                    // Staffel und Folge kommen aus dem Parser. Frueher versuchte
                    // die Anzeige, sie aus 'erkannt' zu lesen — dort steht aber
                    // der bereinigte Titel ohne S03E01, und deshalb landete jedes
                    // Serienrelease im selben Topf.
                    'staffel'      => $zerlegt?->seasonNumber,
                    'folgen_nr'    => $zerlegt?->episodeNumbers ?? [],
                    'volle_staffel' => (bool) ($zerlegt?->fullSeason ?? false),
                    // Die Medienart kommt aus dem Release und nicht aus dem
                    // Auswahlfeld: sonst entsteht beim Aufnehmen einer Folge
                    // ein Filmeintrag, und der passt zu keinem Serienrelease.
                    'media_type' => ($zerlegt?->mediaType ?? MediaType::Movie)->value,
                    'qualitaet_id'   => $qualitaetsId,
                    'qualitaet_rang' => $this->qualitaetsrang($qualitaetsId),
                    'qualitaet'      => $this->qualitaetsname($qualitaetsId),
                    'revision'   => $zerlegt?->quality?->revision ?? 1,
                    'gruppe'     => $zerlegt?->releaseGroup,
                    'sprachen'   => $sprachen,
                    'sprache_herkunft' => $herkunft,
                    'sprache_geraten'  => $sprachen === [],
                    // Frueher flog hier raus, was die verlangte Sprache nicht
                    // nachweisen konnte. Das Ergebnis war eine leere Seite mit
                    // der Auskunft, es habe kein Indexer etwas geliefert —
                    // dabei hatte er, und nur der Filter hatte zugeschlagen.
                    // Jetzt kommt es in die Liste und traegt seinen Grund.
                    'sprache_passt' => $this->sprachePasst($sprachen, $profil),
                    // Ob der Titel schon im Bestand liegt, wird gesammelt
                    // nachgesehen, nachdem alle Treffer stehen — eine Abfrage
                    // je Release waeren bei sechzig Treffern sechzig. Bis
                    // dahin steht hier nichts.
                    'im_bestand' => null,
                    // Und wie es um ihn steht (Bestandsabgleich::nachEintrag()).
                    'zustand'    => null,
                    'download'   => $release->downloadUrl,
                    'guid'       => $release->guid,
                    // Die Querverweise, die der Indexer zum Release nennt. Sie
                    // gehen mit, wenn der Titel aufgenommen oder beantragt wird:
                    // ein Name wie «Selbst ist der Koch - The Recipe» ist
                    // kein Katalogtitel, eine IMDb-Kennung schon.
                    'tmdb_id'    => \App\Domain\Kennung::nummer($release->tmdbId),
                    'imdb_id'    => \App\Domain\Kennung::imdb($release->imdbId),
                    'tvdb_id'    => \App\Domain\Kennung::nummer($release->tvdbId),
                    // Wer den Beitrag sonst noch fuehrt. Ein Beitrag, den zwei
                    // Indexer kennen, ist der sicherere Griff.
                    'auch_bei'   => [],
                ];

                $this->aufnehmen($treffer, $gesehen, $eintragNeu, $release);
            }
        }

        $treffer = $this->zustandNachtragen($this->bestandNachtragen($treffer));

        // Nach Rang, nicht nach Groesse. Groesse war ein schlechter
        // Stellvertreter: ein 720p-Staffelpaket schlaegt jede einzelne
        // 2160p-Folge, und in der Liste stand dann das Schlechtere oben.
        //
        // Ganz unten steht, wovon niemand die Sprache kennt — auch wenn die
        // Qualitaet stimmt. Wer aussucht, soll das Sichere zuerst sehen.
        usort($treffer, static function (array $a, array $b): int {
            return [
                $b['sprachen'] === [] ? 0 : 1,
                $b['qualitaet_rang'],
                $b['revision'],
                $b['groesse'],
            ] <=> [
                $a['sprachen'] === [] ? 0 : 1,
                $a['qualitaet_rang'],
                $a['revision'],
                $a['groesse'],
            ];
        });

        return ['treffer' => $treffer, 'fehler' => $fehler, 'auskunft' => $auskunft];
    }

    /**
     * Darf dieses Release in der Liste stehen?
     *
     * Gefiltert wird nur, wenn das Profil eine Sprache zwingend verlangt.
     * Unbekannt bleibt dabei stehen: der Name sagt oft nichts, und ein
     * deutsches Release deswegen zu verbergen waere schlimmer als es an das
     * Ende der Liste zu stellen. Ausgeblendet wird nur, was nachweislich eine
     * andere Sprache hat.
     *
     * @param list<string> $sprachen
     */
    private function sprachePasst(array $sprachen, ?QualityProfile $profil): bool
    {
        if ($profil === null || !$profil->spracheZwingend() || $profil->sprachen() === []) {
            return true;
        }

        // Unbekannt ist kein Ausschlussgrund: unter Entdecken sitzt ein Mensch
        // davor, der selbst entscheidet. In der selbsttaetigen Suche wird das
        // strenger gehandhabt, dort sieht niemand nach.
        if ($sprachen === []) {
            return true;
        }

        return \App\Parser\Sprache::passt($sprachen, $profil->sprachen());
    }


    /**
     * Traegt in einem Rutsch nach, welche Treffer schon im Bestand liegen.
     *
     * Frueher stand dafuer eine Abfrage in der Schleife. Bei sechzig Treffern
     * waren das sechzig Abfragen fuer eine Frage, die eine einzige beantwortet
     * — und die Suche unter Entdecken liefert regelmaessig so viele.
     *
     * @param list<array<string, mixed>> $treffer
     * @return list<array<string, mixed>>
     */
    private function bestandNachtragen(array $treffer): array
    {
        $gesucht = [];

        foreach ($treffer as $t) {
            if ($t['erkannt'] !== null && $t['erkannt'] !== '') {
                $gesucht[$this->parser->normaliseForMatching((string) $t['erkannt'])] = true;
            }
        }

        $treffer = $this->bestandNachKennung($treffer);

        if ($gesucht === []) {
            return $treffer;
        }

        $platzhalter = implode(', ', array_fill(0, count($gesucht), '?'));
        $bekannt     = [];

        foreach ($this->database->all(
            "SELECT id, clean_title, media_type, year FROM media_item WHERE clean_title IN ($platzhalter)",
            array_keys($gesucht)
        ) as $zeile) {
            $bekannt[$zeile['media_type'] . '|' . $zeile['clean_title']][] = [
                'id'   => (int) $zeile['id'],
                'jahr' => $zeile['year'] === null ? null : (int) $zeile['year'],
            ];
        }

        foreach ($treffer as $i => $t) {
            if ($t['erkannt'] === null || $t['erkannt'] === '') {
                continue;
            }

            $schluessel = $t['media_type'] . '|'
                . $this->parser->normaliseForMatching((string) $t['erkannt']);

            $treffer[$i]['im_bestand'] ??= self::gleichesJahr($bekannt[$schluessel] ?? [], $t['jahr'] ?? null);
        }

        return $treffer;
    }

    /**
     * Ist die Datei da, laedt sie gerade, wird gesucht, oder ist es pausiert?
     *
     * Bis 0.8.47 genuegte der Eintrag: ein Film, der erst gesucht wird, galt
     * unter Entdecken als «schon im Bestand», waehrend seine eigene Seite
     * «fehlt» sagte.
     *
     * @param list<array<string, mixed>> $treffer
     * @return list<array<string, mixed>>
     */
    private function zustandNachtragen(array $treffer): array
    {
        $zustaende = (new \App\Library\Bestandsabgleich($this->database))->nachEintrag(
            array_map('intval', array_values(array_filter(array_column($treffer, 'im_bestand'))))
        );

        foreach ($treffer as $i => $t) {
            $treffer[$i]['zustand'] = $zustaende[(int) $t['im_bestand']] ?? null;
        }

        return $treffer;
    }

    /**
     * Der Eintrag gleichen Titels, der auch im Jahr passt.
     *
     * Bis 0.8.15 genuegte der Titel: «Dorn.1984» galt als «schon im Bestand»,
     * weil «Dorn» von 2021 dort steht, und das Poster unter Entdecken war dann
     * das falsche. Nennen Release und Eintrag ein Jahr, muss es dasselbe sein;
     * fehlt es auf einer Seite, wie meist bei Serien, zaehlt der Titel allein.
     *
     * @param list<array{id:int, jahr:?int}> $eintraege
     */
    private static function gleichesJahr(array $eintraege, mixed $jahr): ?int
    {
        $jahr = is_numeric($jahr) && (int) $jahr > 0 ? (int) $jahr : null;

        foreach ($eintraege as $eintrag) {
            if ($jahr === null || $eintrag['jahr'] === null || $eintrag['jahr'] === $jahr) {
                return $eintrag['id'];
            }
        }

        return null;
    }

    /**
     * «Im Bestand» auch ueber die Kennung des Indexers.
     *
     * Der Name aus dem Release ist oft nicht der Titel im Bestand: «Selbst ist
     * der Koch - The Recipe» gegen «Selbst ist der Koch». Ohne diesen
     * Abgleich fehlte der Hinweis, und derselbe Film wurde ein zweites Mal
     * beantragt. Zwei Abfragen fuer die ganze Liste, nicht eine je Treffer.
     *
     * @param list<array<string, mixed>> $treffer
     * @return list<array<string, mixed>>
     */
    private function bestandNachKennung(array $treffer): array
    {
        $bekannt = [];

        foreach (['tmdb_id', 'imdb_id'] as $feld) {
            $werte = array_values(array_unique(array_filter(array_column($treffer, $feld))));

            if ($werte === []) {
                continue;
            }

            foreach ($this->database->all(
                "SELECT id, media_type, $feld AS wert FROM media_item WHERE $feld IN ("
                . implode(', ', array_fill(0, count($werte), '?')) . ')',
                $werte
            ) as $zeile) {
                $bekannt[$feld . '|' . $zeile['media_type'] . '|' . $zeile['wert']] = (int) $zeile['id'];
            }
        }

        foreach ($treffer as $i => $t) {
            foreach (['tmdb_id', 'imdb_id'] as $feld) {
                if (($t[$feld] ?? null) !== null
                    && isset($bekannt[$feld . '|' . $t['media_type'] . '|' . $t[$feld]])) {
                    $treffer[$i]['im_bestand'] = $bekannt[$feld . '|' . $t['media_type'] . '|' . $t[$feld]];
                    break;
                }
            }
        }

        return $treffer;
    }

    /**
     * Nimmt einen Treffer auf. Derselbe Beitrag kommt bei mehreren Indexern
     * vor; statt die spaeteren Meldungen wegzuwerfen, werden sie in die erste
     * hineingefuehrt: die Adresse zum Holen bleibt beim Indexer mit dem
     * hoechsten Vorrang, fehlende Angaben kommen von den uebrigen.
     *
     * @param list<array<string, mixed>> $treffer
     * @param array<string, int>         $gesehen Beitragsschluessel und Stelle in $treffer
     * @param array<string, mixed>       $eintragNeu
     */
    private function aufnehmen(array &$treffer, array &$gesehen, array $eintragNeu, ReleaseInfo $release): void
    {
        $schluessel = $this->beitragsschluessel($release->title);
        $stelle     = $gesehen[$schluessel] ?? null;

        if ($stelle !== null && $this->gleicherBeitrag((int) $treffer[$stelle]['groesse'], $release->size)) {
            $treffer[$stelle] = $this->fuehreZusammen($treffer[$stelle], $eintragNeu);

            return;
        }

        $treffer[]            = $eintragNeu;
        $gesehen[$schluessel] = array_key_last($treffer);
    }

    /**
     * Schluessel, unter dem zwei Indexer denselben Beitrag melden.
     *
     * Der blosse kleingeschriebene Titel reicht nicht: derselbe Beitrag traegt
     * bei verschiedenen Indexern gern abweichende Trennzeichen — mal Punkte,
     * mal Unterstriche, mal ein angehaengtes Kuerzel in Klammern. Ohne
     * Vereinheitlichung stuende er zweimal in der Liste.
     */
    private function beitragsschluessel(string $titel): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower($titel, 'UTF-8')) ?? mb_strtolower($titel, 'UTF-8');
    }

    /**
     * Meinen zwei Meldungen wirklich denselben Beitrag?
     *
     * Namen koennen sich gleichen, ohne dasselbe zu meinen. Die Groesse
     * entscheidet mit: weichen sie um mehr als zwei Prozent ab, sind es zwei
     * verschiedene Beitraege und beide gehoeren in die Liste. Kennt einer die
     * Groesse nicht, wird ihm geglaubt.
     */
    private function gleicherBeitrag(int $eine, int $andere): bool
    {
        if ($eine <= 0 || $andere <= 0) {
            return true;
        }

        return abs($eine - $andere) <= max($eine, $andere) * 0.02;
    }

    /**
     * Fuehrt eine zweite Meldung desselben Beitrags in die erste hinein.
     *
     * Der erste Indexer bleibt der massgebliche — von ihm stammt die Adresse
     * zum Holen, und die funktioniert nur mit seinem Zugang. Uebernommen wird
     * ausschliesslich, was dort fehlt: eine Sprachangabe, die der erste nicht
     * hatte, eine Groesse, die er nicht kannte, ein Alter. So gewinnt nicht
     * der erste, sondern der vollstaendigste Stand.
     *
     * @param array<string, mixed> $vorhanden
     * @param array<string, mixed> $neu
     * @return array<string, mixed>
     */
    private function fuehreZusammen(array $vorhanden, array $neu): array
    {
        $vorhanden['auch_bei'] = array_values(array_unique([
            ...($vorhanden['auch_bei'] ?? []),
            (string) $neu['indexer'],
        ]));

        if (($vorhanden['sprachen'] ?? []) === [] && ($neu['sprachen'] ?? []) !== []) {
            $vorhanden['sprachen'] = $neu['sprachen'];
            $vorhanden['sprache_herkunft'] = $neu['sprache_herkunft'] ?? 'indexer';
            $vorhanden['sprache_geraten']  = false;
        }

        if ((int) ($vorhanden['groesse'] ?? 0) <= 0 && (int) ($neu['groesse'] ?? 0) > 0) {
            $vorhanden['groesse'] = $neu['groesse'];
        }

        if (($vorhanden['alter'] ?? null) === null && ($neu['alter'] ?? null) !== null) {
            $vorhanden['alter'] = $neu['alter'];
        }

        // Kennt nur einer der Indexer die Kennung, gilt sie fuer beide Meldungen.
        foreach (['tmdb_id', 'imdb_id', 'tvdb_id'] as $feld) {
            $vorhanden[$feld] ??= $neu[$feld] ?? null;
        }

        return $vorhanden;
    }

    /**
     * Die Qualitaetsstufen, einmal geholt.
     *
     * Sie stehen in einer kleinen, festen Tabelle und aendern sich waehrend
     * einer Suche nicht. Sie je Treffer einzeln zu erfragen kostete bei
     * sechzig Treffern hundertzwanzig Abfragen — fuer eine Tabelle mit gut
     * dreissig Zeilen.
     *
     * @var array<int, array{titel:string, rang:int}>|null
     */
    private ?array $stufen = null;

    /** @return array<int, array{titel:string, rang:int}> */
    private function stufen(): array
    {
        if ($this->stufen !== null) {
            return $this->stufen;
        }

        $this->stufen = [];

        foreach ($this->database->all('SELECT quality_id, title, `rank` FROM quality_definition') as $zeile) {
            $this->stufen[(int) $zeile['quality_id']] = [
                'titel' => (string) $zeile['title'],
                'rang'  => (int) $zeile['rank'],
            ];
        }

        return $this->stufen;
    }

    private function qualitaetsrang(int $id): int
    {
        return $this->stufen()[$id]['rang'] ?? 0;
    }

    /**
     * Sucht zu einem Eintrag oder einer einzelnen Folge.
     *
     * «verworfen» zaehlt, was die Indexer schickten, aber nicht hierher
     * gehoert: bis 0.8.47 stand dann «Kein Indexer hat etwas geliefert» da.
     *
     * @return array{treffer:list<array<string, mixed>>, fehler:list<string>, verworfen:int}
     */
    public function suche(int $itemId, ?int $unitId = null, string $begriff = ''): array
    {
        $eintrag = $this->database->one('SELECT * FROM media_item WHERE id = ?', [$itemId]);

        if ($eintrag === null) {
            return ['treffer' => [], 'fehler' => ['Diesen Eintrag gibt es nicht.'], 'verworfen' => 0];
        }

        $art     = MediaType::from((string) $eintrag['media_type']);
        $einheit = $unitId === null
            ? null
            : $this->database->one(
                'SELECT u.*, g.number AS season FROM media_unit u
              LEFT JOIN media_group g ON g.id = u.group_id
                  WHERE u.id = ?',
                [$unitId]
            );

        // Tippt jemand einen eigenen Begriff, gilt nur der. Bis 0.29.0 wurden
        // Jahr und Kennungen des Eintrags trotzdem mitgeschickt: aus einer
        // Suche nach «A-Crew» in einem Eintrag von 2009 wurde die Abfrage
        // «A-Crew 2009», und bei einem Eintrag mit TMDB-Nummer verpuffte der
        // Begriff ganz, weil dann ueber die Nummer gesucht wird. Beides sah
        // aus, als kenne der Indexer den Titel nicht.
        $eigenerBegriff = $begriff !== '';
        $titel     = $eigenerBegriff ? $begriff : (string) $eintrag['title'];
        $treffer   = [];
        $fehler    = [];
        $gesehen   = [];
        $verworfen = 0;

        $indexer = $this->indexer->forSearch();

        if ($indexer === []) {
            return ['treffer' => [], 'fehler' => ['Es ist kein Indexer für die Suche eingerichtet.'], 'verworfen' => 0];
        }

        foreach ($indexer as $eintragIndexer) {
            try {
                $releases = $art === MediaType::Movie
                    ? $this->newznab->searchMovie(
                        $eintragIndexer,
                        $titel,
                        $eigenerBegriff || $eintrag['year'] === null ? null : (int) $eintrag['year'],
                        $eigenerBegriff || $eintrag['tmdb_id'] === null ? null : (int) $eintrag['tmdb_id'],
                        $eigenerBegriff || $eintrag['imdb_id'] === null ? null : (string) $eintrag['imdb_id'],
                    )
                    : $this->newznab->searchEpisode(
                        $eintragIndexer,
                        $titel,
                        // Staffel und Folge bleiben: die sind Struktur, keine
                        // Identitaet. Die Serienkennung faellt weg, sonst
                        // suchte der Indexer weiter nach der alten Serie.
                        $eigenerBegriff || $eintrag['tvdb_id'] === null ? null : (int) $eintrag['tvdb_id'],
                        $einheit === null || $einheit['season'] === null ? null : (int) $einheit['season'],
                        $einheit === null || $einheit['number'] === null ? null : (int) $einheit['number'],
                    );

                $this->indexer->markSuccess((int) $eintragIndexer['id']);
            } catch (\Throwable $problem) {
                if ($problem instanceof IndexerAbgelehnt) {
                    $this->indexer->markFailure((int) $eintragIndexer['id'], IndexerAbgelehnt::STUFE);
                }

                $fehler[] = sprintf('%s: %s', $eintragIndexer['name'], $problem->getMessage());
                continue;
            }

            foreach ($releases as $release) {
                $urteil = $this->beurteile($release, $eintrag, $unitId);

                if ($urteil === null) {
                    $verworfen++;
                    continue;
                }

                [$entscheidung, $kandidat] = $urteil;

                $eintragNeu = [
                    'titel'       => $release->title,
                    'indexer'     => $eintragIndexer['name'],
                    'groesse'     => $release->size,
                    'alter'       => $release->publishedAt === null
                        ? null
                        : (int) $release->publishedAt->diff(new \DateTimeImmutable())->days,
                    'qualitaet'   => $this->qualitaetsname($kandidat->qualityId()),
                    'gruppe'      => $kandidat->parsed->releaseGroup,
                    'angenommen'  => $entscheidung->isAccepted(),
                    'gruende'     => array_map(
                        static fn ($ablehnung): string => $ablehnung->reason,
                        $entscheidung->rejections
                    ),
                    'guid'        => $release->guid,
                    'download'    => $release->downloadUrl,
                    'indexer_id'  => (int) $eintragIndexer['id'],
                    'tmdb_id'     => \App\Domain\Kennung::nummer($release->tmdbId),
                    'imdb_id'     => \App\Domain\Kennung::imdb($release->imdbId),
                    'auch_bei'    => [],
                ];

                $this->aufnehmen($treffer, $gesehen, $eintragNeu, $release);
            }
        }

        // Angenommene zuerst, darin die bessere Qualitaet, dann das juengere.
        usort($treffer, static function (array $a, array $b): int {
            return [$b['angenommen'], $b['groesse']] <=> [$a['angenommen'], $a['groesse']];
        });

        return ['treffer' => $treffer, 'fehler' => $fehler, 'verworfen' => $verworfen];
    }

    /**
     * Beurteilt ein Release mit demselben Weg, den auch die selbsttaetige
     * Suche geht: derselbe Zuordner, dieselben Pruefungen, dasselbe Profil.
     * Eine zweite Beurteilung waere nicht nur Aufwand, sie wuerde auch
     * abweichen und damit erklaeren, was gar nicht passiert.
     *
     * @param array<string, mixed> $eintrag
     * @return array{0:Decision, 1:ReleaseCandidate}|null
     */
    private function beurteile(ReleaseInfo $release, array $eintrag, ?int $unitId): ?array
    {
        $treffer = $this->zuordner->match($release->title, (int) $eintrag['id'], $release->tmdbId, $release->imdbId);

        if ($treffer === null) {
            return null;
        }

        // Bei einer Suche zu einer bestimmten Folge zaehlt nur, was sie enthaelt.
        if ($unitId !== null) {
            $ids = array_map(static fn (array $e): int => (int) $e['id'], $treffer['units']);

            if (!in_array($unitId, $ids, true)) {
                return null;
            }
        }

        $profilId = (int) $treffer['item']['quality_profile_id'];

        if (!isset($this->profile[$profilId])) {
            $zeile = $this->database->one('SELECT * FROM quality_profile WHERE id = ?', [$profilId]);

            if ($zeile === null) {
                return null;
            }

            $this->profile[$profilId] = new QualityProfile($zeile, $this->database);
        }

        $kandidat = new ReleaseCandidate(
            release: $release,
            parsed:  $treffer['parsed'],
            item:    $treffer['item'],
            units:   $treffer['units'],
            profile: [],
        );

        return [
            new Decision($kandidat, $this->pruefungen->checkAll($kandidat, $this->profile[$profilId])),
            $kandidat,
        ];
    }

    private function qualitaetsname(int $id): string
    {
        return $this->stufen()[$id]['titel'] ?? 'unbekannt';
    }
}
