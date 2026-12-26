<?php

declare(strict_types=1);

namespace App\Indexer;

use App\Core\HttpClientInterface;
use App\Core\Logger;
use App\Domain\MediaType;

/**
 * Newznab ist das einzige Indexer-Protokoll, das die Anwendung spricht.
 * Sonderfaelle einzelner Tracker gibt es nicht: sie betraefen ausschliesslich
 * Torrent-Seiten, und Foyer arbeitet nur mit Usenet.
 */
final class NewznabClient
{
    /**
     * Standardkategorien nach Newznab-Spezifikation.
     *
     * Die Oberkategorie allein genuegt nicht.
     *
     * Genau daran ist die Suche gescheitert: Foyer fragte «cat=5000» und bekam
     * von beiden Indexern null Beitraege, obwohl es die Serie dort gab. Viele
     * Newznab-Gegenstellen loesen eine Oberkategorie NICHT auf — ein Beitrag
     * in 5045 (UHD) liegt fuer sie schlicht nicht in 5000, und der Filter
     * trifft nichts. Deshalb gehen die Unterkategorien immer mit.
     *
     * Die Liste ist die uebliche Newznab-Aufteilung. Was der Indexer davon
     * wirklich fuehrt, sagt sein caps-Dokument; danach wird gefragt, sobald
     * es erreichbar ist, und diese Liste bleibt der Rueckfall.
     */
    private const CATEGORIES = [
        'movie'  => [2000, 2010, 2020, 2030, 2040, 2045, 2050, 2060, 2070],
        'series' => [5000, 5010, 5020, 5030, 5040, 5045, 5050, 5060, 5070, 5080],
    ];

    /**
     * Stand der Auswertung im gemerkten caps-Dokument. Wer sie aendert, zaehlt
     * hoch: ein Eintrag mit anderem Stand wird einmal neu geholt, statt eine
     * Woche lang die alte Auswahl zu liefern.
     */
    private const CAPS_STAND = 2;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param array{id:int, name:string, settings:array{url:string, api_key:string, categories?:array}} $indexer
     * @return list<ReleaseInfo>
     */
    public function fetchRss(array $indexer, int $limit = 100): array
    {
        // Nur Filme und Serien, mit denselben Kategorien wie bei der Suche. Bis
        // 0.8.45 kam alles, was der Indexer fuehrt, und von den zweihundert
        // Eintraegen eines Abrufs blieb fuer Filme und Serien nur ein Teil.
        //
        // Nur, wenn der Indexer seine Kategorien selbst nennt. Die ueblichen
        // Nummern zu raten hiesse, bei einem mit eigener Einteilung weniger
        // zu sehen als vorher.
        if ($this->nenntKategorien($indexer)) {
            $kategorien = array_unique([
                ...explode(',', $this->categories($indexer, MediaType::Movie)),
                ...explode(',', $this->categories($indexer, MediaType::Series)),
            ]);
            $treffer = $this->query($indexer, ['t' => 'search', 'cat' => implode(',', $kategorien), 'limit' => $limit]);

            if ($treffer !== [] || !$this->darfNochmal($indexer)) {
                return $treffer;
            }
        }

        return $this->query($indexer, ['t' => 'search', 'limit' => $limit]);
    }

    /**
     * @var array<int, array{kategorien: array<string, list<int>>, wege: array<string, bool>, max: int, stand: int}>
     *      Einmal je Lauf und Indexer geholt.
     */
    private array $capsCache = [];

    /**
     * Der Anfragezaehler, falls einer gesetzt ist.
     *
     * «Zu viele Anfragen» kam bisher immer als Ueberraschung: niemand wusste,
     * wie viele es waren. Gezaehlt wird an der einen Stelle, an der eine
     * Anfrage wirklich hinausgeht.
     */
    private ?Anfragezaehler $zaehler = null;

    public function mitZaehler(Anfragezaehler $zaehler): self
    {
        $this->zaehler = $zaehler;

        return $this;
    }

    /**
     * Was der Indexer zuletzt gemeldet hat, wenn er statt einer Liste einen
     * Fehler geschickt hat.
     *
     * Bis hierher landete das nur im Protokoll, und die Suche zeigte «0
     * Beitraege» — dieselbe Anzeige wie bei einem Indexer, der einfach nichts
     * zum Begriff hat. «Schluessel abgelehnt» und «nichts gefunden» sehen
     * damit gleich aus, und man sucht tagelang am falschen Ende.
     */
    private ?string $letzteMeldung = null;

    public function letzteMeldung(): ?string
    {
        return $this->letzteMeldung;
    }

    /**
     * Freie Suche nach einem Begriff, ohne Bezug zu einem Eintrag im Bestand.
     *
     * Gedacht zum Nachsehen, ob es zu einem Titel ueberhaupt etwas gibt —
     * bevor man ihn aufnimmt oder beantragt. Die gezielten Suchen brauchen
     * einen bestehenden Eintrag samt Kennungen; diese hier braucht nur einen
     * Begriff.
     *
     * @param array{id:int, name:string, settings:array{url:string, api_key:string, categories?:array}} $indexer
     * @return list<ReleaseInfo>
     */
    public function frei(array $indexer, string $begriff, ?MediaType $art = null, int $limit = 100): array
    {
        $this->letzteMeldung = null;

        $params = ['t' => 'search', 'q' => $begriff, 'limit' => $limit];

        if ($art !== null) {
            $params['cat'] = $this->kategorienFuer($indexer, $art);
        }

        $treffer = $this->query($indexer, $params);

        // Bleibt die allgemeine Suche in einer Serienkategorie leer, wird es
        // noch einmal mit «tvsearch» versucht. Newznab sieht fuer Serien einen
        // eigenen Endpunkt vor, und nicht jede Gegenstelle liefert unter
        // «search» dasselbe: manche werten dort die Kategorie anders aus oder
        // durchsuchen nur die Beitragsnamen. Das kostet eine zweite Abfrage —
        // aber nur dann, wenn die erste ohnehin nichts erbracht hat.
        // «tvsearch» nur, wenn der Indexer den Weg ueberhaupt anbietet. Eine
        // Anfrage, die nur eine Absage einbringen kann, ist die teuerste von
        // allen — und die leere Serienabfrage ist genau der Fall, in dem das
        // Kontingent ohnehin schon knapp wird.
        if ($treffer === [] && $art === MediaType::Series && $this->kann($indexer, 'tv-search')) {
            $treffer = $this->query($indexer, [
                't'     => 'tvsearch',
                'q'     => $begriff,
                'cat'   => $this->kategorienFuer($indexer, $art),
                'limit' => $limit,
            ]);
        }

        return $treffer;
    }

    /**
     * Welche Kategorien fuer diese Medienart abgefragt werden.
     *
     * Oeffentlich, weil die Suche es der Oberflaeche sagen koennen muss: kommt
     * nichts zurueck, ist die Kategorie der erste Verdacht, und dann will man
     * sehen, welche ueberhaupt gefragt wurde.
     *
     * @param array{id:int, name:string, settings:array} $indexer
     */
    public function kategorienFuer(array $indexer, MediaType $art): string
    {
        return $this->categories($indexer, $art);
    }

    /** @return list<ReleaseInfo> */
    public function searchMovie(array $indexer, string $title, ?int $year, ?int $tmdbId, ?string $imdbId): array
    {
        $params = ['t' => 'movie', 'cat' => $this->categories($indexer, MediaType::Movie)];

        if ($tmdbId !== null) {
            $params['tmdbid'] = $tmdbId;
        }

        if ($imdbId !== null) {
            $params['imdbid'] = ltrim($imdbId, 't');
        }

        // Ohne ID bleibt nur die Textsuche, dann ist "t=search" zuverlaessiger.
        if ($tmdbId === null && $imdbId === null) {
            $params    = ['t' => 'search', 'cat' => $this->categories($indexer, MediaType::Movie)];
            $params['q'] = $year !== null ? "$title $year" : $title;
        }

        $treffer = $this->query($indexer, $params);

        // Nicht jeder Indexer kennt zu jedem Release die Kennung. Bis 0.8.45
        // hiess das «nichts gefunden», obwohl das Release da war. Kommt ueber
        // die Kennung nichts, deshalb noch einmal ueber Titel und Jahr.
        if ($treffer === [] && !isset($params['q']) && $this->darfNochmal($indexer)) {
            $treffer = $this->query($indexer, [
                't'   => 'search',
                'cat' => $this->categories($indexer, MediaType::Movie),
                'q'   => self::suchbegriff($title) . ($year !== null ? " $year" : ''),
            ]);
        }

        return $treffer;
    }

    /** @return list<ReleaseInfo> */
    public function searchEpisode(
        array $indexer,
        string $title,
        ?int $tvdbId,
        ?int $season,
        ?int $episode,
    ): array {
        $params = ['t' => 'tvsearch', 'cat' => $this->categories($indexer, MediaType::Series)];

        if ($tvdbId !== null) {
            $params['tvdbid'] = $tvdbId;
        } else {
            $params['q'] = $title;
        }

        if ($season !== null) {
            $params['season'] = $season;
        }

        if ($episode !== null) {
            $params['ep'] = $episode;
        }

        $treffer = $this->query($indexer, $params);

        // Wie bei den Filmen, mit derselben Staffel und Folge.
        if ($treffer === [] && isset($params['tvdbid']) && $season !== null && $this->darfNochmal($indexer)) {
            unset($params['tvdbid']);
            $treffer = $this->query($indexer, $params + ['q' => self::suchbegriff($title)]);
        }

        return $treffer;
    }

    /** Prueft Erreichbarkeit und Schluessel, fuer den Verbindungstest in den Einstellungen. */
    public function testConnection(array $indexer): string
    {
        $response = $this->http->get($this->endpoint($indexer), [
            't'      => 'caps',
            'apikey' => $indexer['settings']['api_key'],
        ]);

        if (!$response->isSuccess()) {
            throw new \RuntimeException("Indexer antwortete mit HTTP {$response->status}.");
        }

        $xml    = $response->xml();
        $fehler = self::fehler($xml);

        if ($fehler !== null) {
            throw new \RuntimeException('Indexer meldet: '
                . ($fehler['text'] !== '' ? $fehler['text'] : 'Fehler ' . $fehler['code']));
        }

        return (string) ($xml->server['title'] ?? 'Verbindung steht');
    }

    /** Newznab-Fehler zum Zugang: Schluessel, Sperre, Rechte, abgeschaltete Schnittstelle. */
    private const ZUGANG = ['100', '101', '102', '910'];

    /** Newznab-Fehler fuer erschoepfte Kontingente an Abfragen und Downloads. */
    private const KONTINGENT = ['500', '501'];

    /**
     * Der Fehler aus einer Newznab-Antwort, falls es einer ist.
     *
     * Newznab meldet Fehler als Wurzelelement:
     *
     *     <error code="100" description="Incorrect user credentials"/>
     *
     * Manche Umsetzungen setzen ihn als Kindelement in einen Kanal. Beide
     * Formen werden gelesen. Ohne das sahen ein abgelehnter Schluessel und
     * ein erschoepftes Tageskontingent aus wie ein leeres Suchergebnis.
     *
     * @return array{code: string, text: string}|null
     */
    private static function fehler(?\SimpleXMLElement $xml): ?array
    {
        if ($xml === null) {
            return null;
        }

        $knoten = $xml->getName() === 'error' ? $xml : ($xml->error ?? null);

        if ($knoten === null || $knoten->getName() !== 'error') {
            return null;
        }

        return [
            'code' => trim((string) $knoten['code']),
            'text' => trim((string) $knoten['description']),
        ];
    }

    /** Liest XML, ohne bei einer HTML-Fehlerseite eine Warnung zu werfen. */
    private static function alsXml(string $inhalt): ?\SimpleXMLElement
    {
        if (trim($inhalt) === '' || !str_starts_with(ltrim($inhalt), '<')) {
            return null;
        }

        $vorher = libxml_use_internal_errors(true);
        $xml    = simplexml_load_string($inhalt);
        libxml_clear_errors();
        libxml_use_internal_errors($vorher);

        return $xml === false ? null : $xml;
    }

    /** «HTTP 401, Fehler 100: Invalid API key» — so viel, wie die Antwort hergibt. */
    private static function fundstelle(int $status, string $code, string $text): string
    {
        if ($code === '') {
            return "HTTP $status";
        }

        return "HTTP $status, Fehler $code" . ($text !== '' ? ": $text" : '');
    }

    /**
     * Wann zuletzt eine Anfrage an welchen Indexer hinausging.
     *
     * Statisch, weil die Suche fuer jede Abfrage einen frischen Client baut —
     * ein Merkmal am Objekt waere bei der naechsten Anfrage wieder null. Ein
     * Lauf des Workers ist ein Prozess, und darin greift das.
     *
     * @var array<int, float>
     */
    private static array $zuletzt = [];

    /**
     * Haelt den Mindestabstand zwischen zwei Anfragen an denselben Indexer.
     *
     * Anbieter begrenzen nicht nur die Menge am Tag, sondern auch das Tempo:
     * fuenf Anfragen je Sekunde sind ueblich. Foyer schickte sie bisher so
     * schnell, wie die Leitung sie annahm — ein Suchlauf ueber vierzig
     * Einheiten mal drei Indexern sind hundertzwanzig Abfragen am Stueck. Wer
     * das Tempolimit reisst, bekommt HTTP 429 und im schlimmsten Fall eine
     * Sperre, und beides sieht hinterher aus wie «der Indexer findet nichts».
     *
     * Eingestellt wird es je Indexer als «requests_per_second». Ohne Angabe
     * wird nicht gebremst: wer keine Grenze kennt, soll keine erfinden.
     *
     * @param array<string, mixed> $indexer
     */
    private function abwarten(array $indexer): void
    {
        $proSekunde = (float) ($indexer['settings']['requests_per_second'] ?? 0);

        if ($proSekunde <= 0) {
            return;
        }

        $id      = (int) ($indexer['id'] ?? 0);
        $abstand = 1.0 / $proSekunde;
        $jetzt   = microtime(true);
        $letzte  = self::$zuletzt[$id] ?? 0.0;
        $warten  = ($letzte + $abstand) - $jetzt;

        if ($warten > 0) {
            // Aufgerundet auf volle Mikrosekunden, und nie laenger als eine
            // Sekunde: eine falsch eingestellte Grenze soll den Suchlauf
            // bremsen, nicht anhalten.
            usleep((int) min(1_000_000, ceil($warten * 1_000_000)));
        }

        self::$zuletzt[$id] = microtime(true);
    }

    /**
     * @param array<string, string|int|null> $params
     * @return list<ReleaseInfo>
     */
    private function query(array $indexer, array $params): array
    {
        $params['apikey']   = $indexer['settings']['api_key'];
        $params['extended'] = 1;
        $params['o']        = 'xml';

        // Nicht mehr verlangen, als der Indexer laut caps hergibt: ein strenger
        // antwortet sonst mit Fehler 201 statt mit Beitraegen.
        $hoechstens = $this->caps($indexer)['max'];

        if (isset($params['limit']) && $hoechstens > 0 && (int) $params['limit'] > $hoechstens) {
            $params['limit'] = $hoechstens;
        }

        // Auf der Debug-Stufe steht die Abfrage im Protokoll, wie sie
        // abgeschickt wird — ohne den Schluessel, der gehoert nicht dorthin.
        // Ohne das laesst sich von aussen nicht nachvollziehen, warum ein
        // Indexer nichts liefert; mit ihr kann man die Adresse im Browser
        // aufrufen und sieht dieselbe Antwort.
        $sichtbar = $params;
        unset($sichtbar['apikey']);

        $this->logger->debug(sprintf('%s: %s', $indexer['name'], http_build_query($sichtbar)));

        // Genau hier geht eine Anfrage hinaus, und genau hier wird sie
        // gezaehlt — vor dem Absenden, denn auch eine Absage zaehlt beim
        // Anbieter mit.
        $this->zaehler?->zaehle((int) ($indexer['id'] ?? 0));

        $this->abwarten($indexer);

        $response = $this->http->get($this->endpoint($indexer), $params);

        // 429 ist kein leeres Ergebnis, sondern eine Absage: der Indexer hat
        // gar nicht gesucht. Wer das als «nichts gefunden» verbucht, merkt den
        // Eintrag als erfolglos vor und fragt tagelang nicht wieder, obwohl nie
        // jemand gefragt hat. Deshalb eine eigene Ausnahme, die der Aufrufer
        // von einem Fehlschlag unterscheiden kann.
        if ($response->status === 429) {
            $this->letzteMeldung = 'zu viele Anfragen (HTTP 429)';

            throw new IndexerUeberlastet(sprintf(
                '%s nimmt gerade keine weiteren Anfragen an (HTTP 429).',
                $indexer['name']
            ));
        }

        // Newznab meldet Fehler als Dokument, je nach Umsetzung mit HTTP 200
        // oder mit passendem Status: NNTmux schickt Fehler 100 als 401, 101
        // als 403 und die Kontingente 500/501 als 429. Frueher wurde bei
        // jedem anderen Status nur «HTTP 401» vermerkt und eine leere Liste
        // geliefert. Der Aufrufer quittierte das als Erfolg: ein Indexer mit
        // falschem Schluessel wurde nie stillgelegt, sondern fuer jede Einheit
        // neu gefragt.
        $fehler = self::fehler(self::alsXml($response->body));
        $code   = $fehler['code'] ?? '';
        $text   = $fehler['text'] ?? '';

        if (in_array($code, self::KONTINGENT, true)) {
            $this->letzteMeldung = $text !== '' ? $text : "Fehler $code";

            throw new IndexerUeberlastet(sprintf(
                '%s: Kontingent erschöpft (%s).',
                $indexer['name'],
                self::fundstelle($response->status, $code, $text)
            ));
        }

        if (in_array($response->status, [401, 403], true) || in_array($code, self::ZUGANG, true)) {
            $this->letzteMeldung = $text !== '' ? $text : "HTTP {$response->status}";

            throw new IndexerAbgelehnt(sprintf(
                'lehnt den Zugang ab (%s). Den API-Schlüssel in den Einstellungen prüfen.',
                self::fundstelle($response->status, $code, $text)
            ));
        }

        if (!$response->isSuccess()) {
            $this->letzteMeldung = "antwortete mit HTTP {$response->status}";

            throw new \RuntimeException(sprintf(
                'antwortete mit %s.',
                self::fundstelle($response->status, $code, $text)
            ));
        }

        // Anfragebezogen (fehlender oder falscher Parameter, unbekannte
        // Funktion): der Indexer ist in Ordnung, nur diese Frage nicht.
        if ($fehler !== null) {
            $this->letzteMeldung = $text !== '' ? $text : "Fehler $code";
            $this->logger->warn("Indexer {$indexer['name']}: " . $this->letzteMeldung);

            return [];
        }

        $xml = $response->xml();

        $releases = [];

        foreach ($xml->channel->item ?? [] as $item) {
            $release = $this->mapItem($item, $indexer);

            if ($release !== null) {
                $releases[] = $release;
            }
        }

        $this->logger->debug(sprintf(
            '%s antwortete mit %d %s.',
            $indexer['name'],
            count($releases),
            count($releases) === 1 ? 'Beitrag' : 'Beiträgen'
        ));

        return $releases;
    }

    private function mapItem(\SimpleXMLElement $item, array $indexer): ?ReleaseInfo
    {
        $attributes = $this->readAttributes($item);
        $title      = trim((string) $item->title);
        $url        = (string) ($item->enclosure['url'] ?? $item->link ?? '');

        if ($title === '' || $url === '') {
            return null;
        }

        $size = (int) ($attributes['size'] ?? (string) ($item->enclosure['length'] ?? '0'));

        $published = null;
        if (isset($item->pubDate)) {
            $parsed    = \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC2822, (string) $item->pubDate);
            $published = $parsed === false ? null : $parsed;
        }

        return new ReleaseInfo(
            title:        $title,
            downloadUrl:  $url,
            guid:         (string) ($item->guid ?? $url),
            size:         $size,
            publishedAt:  $published,
            indexerId:    $indexer['id'],
            indexerName:  $indexer['name'],
            tmdbId:       isset($attributes['tmdbid']) ? (int) $attributes['tmdbid'] : null,
            tvdbId:       isset($attributes['tvdbid']) ? (int) $attributes['tvdbid'] : null,
            imdbId:       $attributes['imdb'] ?? $attributes['imdbid'] ?? null,
            // Newznab sieht fuer Filme und Serien das Merkmal "language" vor.
            // Pflicht sind nur Groesse und Kategorie, also fehlt es oft — aber
            // wo es kommt, ist es besser als jede Deutung des Namens. Die
            // Abfrage schickt bereits extended=1 und bekommt es damit
            // mitgeliefert; frueher wurde es hier gelesen und weggeworfen.
            sprachen:     \App\Parser\Sprache::ausIndexer($attributes['language'] ?? null),
            breite:       self::breiteAus($attributes['resolution'] ?? null),
        );
    }

    /**
     * Die Bildbreite aus dem Merkmal «resolution».
     *
     * Manche Indexer schreiben «3840x2160 1.78:1». Genommen wird die erste
     * Zahl — nicht jedes Release nennt eine Aufloesung im Namen, und der
     * Indexer hat sie aus der Datei gelesen.
     */
    private static function breiteAus(?string $roh): int
    {
        if ($roh === null || preg_match('/(\d{3,5})\s*[x\xd7]\s*(\d{3,5})/u', $roh, $t) !== 1) {
            return 0;
        }

        return (int) $t[1];
    }

    /**
     * Die newznab:attr-Merkmale eines Beitrags.
     *
     * Die Falle steckt in der zweiten Zeile: `$attr['name']` sucht die
     * Eigenschaft **im Namensraum des Elements**. Weil das Element ueber
     * children('newznab', true) geholt wurde, ist das der Newznab-Namensraum —
     * gesucht wird also `newznab:name`, und das gibt es nicht. `name` und
     * `value` stehen ohne Praefix da. Ohne attributes() kam hier deshalb
     * nichts an ausser einem leeren Schluessel.
     *
     * Das ist lange nicht aufgefallen, weil die Groesse ersatzweise aus
     * `enclosure length` kommt und die Kennungen des Indexers nirgends
     * unentbehrlich sind. Sichtbar wurde es erst, als die Sprache gebraucht
     * wurde.
     *
     * @return array<string, string>
     */
    private function readAttributes(\SimpleXMLElement $item): array
    {
        $out = [];

        foreach ($item->children('newznab', true)->attr ?? [] as $attr) {
            $eigenschaften = $attr->attributes();
            $name          = strtolower(trim((string) ($eigenschaften['name'] ?? '')));

            if ($name === '') {
                continue;
            }

            $out[$name] = (string) ($eigenschaften['value'] ?? '');
        }

        return $out;
    }

    /**
     * Stehen die Kategorien in den Einstellungen oder im caps-Dokument?
     *
     * @param array<string, mixed> $indexer
     */
    private function nenntKategorien(array $indexer): bool
    {
        return !empty($indexer['settings']['categories'])
            || $this->ausCaps($indexer, MediaType::Movie) !== []
            || $this->ausCaps($indexer, MediaType::Series) !== [];
    }

    /**
     * Eine zweite Anfrage nur, wenn das Kontingent des Indexers sie hergibt.
     *
     * @param array<string, mixed> $indexer
     */
    private function darfNochmal(array $indexer): bool
    {
        return $this->zaehler === null || !$this->zaehler->erschoepft($indexer);
    }

    /**
     * Der Titel, wie er in Releasenamen steht: Umlaute umschrieben, sonst nur
     * Buchstaben und Ziffern. Ein Strich vor einem Wort hiesse in der Suche
     * vieler Indexer «ohne dieses Wort».
     */
    private static function suchbegriff(string $titel): string
    {
        $titel = strtr($titel, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']);
        $titel = str_replace(["'", '’', '`'], '', $titel);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $titel));
    }

    private function endpoint(array $indexer): string
    {
        return rtrim($indexer['settings']['url'], '/') . '/api';
    }

    private function categories(array $indexer, MediaType $type): string
    {
        $configured = $indexer['settings']['categories'][$type->value] ?? null;

        if ($configured) {
            return implode(',', $configured);
        }

        return implode(',', $this->ausCaps($indexer, $type) ?: self::CATEGORIES[$type->value]);
    }

    /**
     * Das caps-Dokument eines Indexers — einmal geholt, alles darin genutzt.
     *
     * Es beantwortet zwei Fragen auf einmal: welche Unterkategorien er wirklich
     * fuehrt, und welche Suchwege er anbietet. Beides einzeln zu holen waere
     * zwei Anfragen fuer dieselbe Antwort gewesen.
     *
     * Gemerkt wird eine Woche lang auf der Platte, nicht nur im
     * Arbeitsspeicher: jede Suche von Hand ist ein eigener Ablauf, und ohne
     * Ablage kostete jede eine Anfrage extra. Auch ein leeres Ergebnis wird
     * gemerkt — ein Indexer ohne caps-Dokument bekaeme sonst bei jeder Suche
     * eine Anfrage, die nie etwas bringt.
     *
     * @param array{id:int, name:string, settings:array} $indexer
     * @return array{kategorien: array<string, list<int>>, wege: array<string, bool>, max: int, stand: int}
     */
    private function caps(array $indexer): array
    {
        $id = (int) ($indexer['id'] ?? 0);

        if (isset($this->capsCache[$id])) {
            return $this->capsCache[$id];
        }

        $ablage = dirname(__DIR__, 2) . '/var/cache/caps-' . $id . '.json';

        if (is_file($ablage) && filemtime($ablage) > time() - 7 * 86400) {
            $gemerkt = json_decode((string) file_get_contents($ablage), true);

            // Aus einer anderen Fassung (ohne «max» oder mit anderem Stand der
            // Auswertung): einmal neu holen.
            if (is_array($gemerkt) && isset($gemerkt['kategorien'], $gemerkt['wege'], $gemerkt['max'])
                && ($gemerkt['stand'] ?? 1) === self::CAPS_STAND) {
                /** @var array{kategorien: array<string, list<int>>, wege: array<string, bool>, max: int, stand: int} $gemerkt */
                return $this->capsCache[$id] = $gemerkt;
            }
        }

        $caps = ['kategorien' => [], 'wege' => [], 'max' => 0, 'stand' => self::CAPS_STAND];

        try {
            $response = $this->http->get($this->endpoint($indexer), [
                't'      => 'caps',
                'apikey' => $indexer['settings']['api_key'],
            ]);

            $this->zaehler?->zaehle($id);

            if ($response->isSuccess()) {
                $xml = $response->xml();

                // Alle Hauptkategorien im Tausend der Art, nicht nur die runde
                // Nummer: manche Indexer fuehren Filme nach Sprache getrennt,
                // «2000 Movies», «2100 Movies - DE», «2200 Movies - ES» und so
                // fort. Bis 0.8.27 fragte Foyer nur 2000 samt Unterkategorien,
                // und ein rein deutsches Release kam nie an; nur was der
                // Indexer zusaetzlich unter 2000 einsortierte, etwa German.DL.
                foreach ([MediaType::Movie->value => 2000, MediaType::Series->value => 5000] as $art => $ober) {
                    foreach ($xml->categories->category ?? [] as $kategorie) {
                        $nummer = (int) $kategorie['id'];

                        if ($nummer < $ober || $nummer >= $ober + 1000) {
                            continue;
                        }

                        $caps['kategorien'][$art][] = $nummer;

                        foreach ($kategorie->subcat ?? [] as $unter) {
                            $caps['kategorien'][$art][] = (int) $unter['id'];
                        }
                    }

                    if (isset($caps['kategorien'][$art])) {
                        $caps['kategorien'][$art] = array_values(array_unique($caps['kategorien'][$art]));
                    }
                }

                $caps['max'] = max(0, (int) ($xml->limits['max'] ?? 0));

                foreach ($xml->searching->children() ?? [] as $name => $knoten) {
                    $caps['wege'][(string) $name] = mb_strtolower((string) $knoten['available']) === 'yes';
                }
            }
        } catch (\Throwable) {
            // Eine Suche darf nicht daran scheitern, dass caps schweigt.
            $caps = ['kategorien' => [], 'wege' => [], 'max' => 0, 'stand' => self::CAPS_STAND];
        }

        @file_put_contents($ablage, json_encode($caps));

        return $this->capsCache[$id] = $caps;
    }

    /**
     * Die Unterkategorien, die dieser Indexer wirklich fuehrt.
     *
     * @param array{id:int, name:string, settings:array} $indexer
     * @return list<int>
     */
    private function ausCaps(array $indexer, MediaType $type): array
    {
        return $this->caps($indexer)['kategorien'][$type->value] ?? [];
    }

    /**
     * Bietet dieser Indexer den Weg ueberhaupt an?
     *
     * Steht es nicht im caps-Dokument — oder gibt es keins —, wird angenommen,
     * dass er ihn kann: lieber einmal zu viel gefragt als eine Faehigkeit
     * verschenkt, die er hat.
     *
     * @param array{id:int, name:string, settings:array} $indexer
     */
    private function kann(array $indexer, string $weg): bool
    {
        return $this->caps($indexer)['wege'][$weg] ?? true;
    }

}
