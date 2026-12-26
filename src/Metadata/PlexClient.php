<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Core\HttpClientInterface;
use App\Domain\MediaType;
use App\Plex\PlexSettings;

/**
 * Plex als Metadatenquelle.
 *
 * Der Gedanke dahinter: fuer alles, was im Bestand liegt, hat Plex die
 * Metadaten laengst geholt. Foyer muss sie nicht ein zweites Mal bei einem
 * dritten Anbieter besorgen, sondern kann fragen, was Plex ohnehin schon weiss.
 * Das kostet kein Kontingent, braucht kein weiteres Konto, und beide zeigen
 * anschliessend dasselbe, statt sich zu widersprechen.
 *
 * Zwei Quellen stecken dahinter:
 *
 * - Der Server im eigenen Netz. Er kennt nur, was vorhanden ist, dafuer
 *   vollstaendig und ohne Internet.
 * - Plex Discover, der weltweite Katalog. Er kennt auch, was noch nicht da
 *   ist, und wird gebraucht, wenn jemand etwas beantragt. Diese Schnittstelle
 *   ist nicht dokumentiert; Plex kann sie aendern. Deshalb steht sie hinten
 *   und ihr Ausfall legt nur die Suche lahm, nicht den Abgleich.
 *
 * Die Kennung ist Plex' ratingKey, mit einem Vorsatz, der sagt, woher er
 * stammt: "s:12345" vom Server, "d:12345" von Discover.
 */
final class PlexClient implements MetadataProvider
{
    private const DISCOVER = 'https://discover.provider.plex.tv';

    /** @var list<array<string, mixed>>|null */
    private ?array $bibliotheken = null;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly PlexSettings $plex,
    ) {
    }

    public static function schluessel(): string
    {
        return 'plex';
    }

    /** @return list<SearchHit> */
    public function search(string $query, ?int $year = null, ?MediaType $type = null, bool $auchKatalog = false): array
    {
        $treffer = $this->sucheAufServer($query, $type);

        // Beim Beantragen wird Discover immer befragt, nicht nur wenn der
        // eigene Server nichts hat. Sonst fände jemand, der etwas Neues
        // beantragen will, nur seinen eigenen Bestand — und die Suche liefe
        // gerade nach dem, was fehlt, ins Leere.
        if ($auchKatalog || $treffer === []) {
            $ausDemKatalog = $this->sucheBeiDiscover($query, $type);

            // Was der eigene Server schon kennt, nicht doppelt zeigen.
            $bekannt = [];

            foreach ($treffer as $vorhanden) {
                $bekannt[mb_strtolower($vorhanden->title) . '|' . $vorhanden->year] = true;
            }

            foreach ($ausDemKatalog as $neu) {
                if (!isset($bekannt[mb_strtolower($neu->title) . '|' . $neu->year])) {
                    $treffer[] = $neu;
                }
            }
        }

        if ($year === null) {
            return $treffer;
        }

        // Bei gesetztem Jahr eine Toleranz von einem Jahr zulassen: Erscheinungs-
        // und Produktionsjahr weichen haeufig um eines voneinander ab.
        return array_values(array_filter(
            $treffer,
            static fn (SearchHit $t): bool => $t->year === null || abs($t->year - $year) <= 1
        ));
    }

    public function movie(string $id): ItemMetadata
    {
        return $this->einzelheiten($id, MediaType::Movie);
    }

    public function series(string $id): ItemMetadata
    {
        return $this->einzelheiten($id, MediaType::Series);
    }

    /** @return list<SeasonMetadata> */
    public function seasons(string $id): array
    {
        [$woher, $schluessel] = $this->zerlege($id);

        $staffeln = [];

        foreach ($this->eintraege($woher, "/library/metadata/$schluessel/children") as $staffel) {
            // Plex zaehlt Specials als Staffel 0, das passt zu Foyer.
            $nummer = (int) ($staffel['index'] ?? 0);
            $folgen = [];

            foreach ($this->eintraege($woher, '/library/metadata/' . ($staffel['ratingKey'] ?? '') . '/children') as $folge) {
                $folgen[] = new EpisodeMetadata(
                    number: (int) ($folge['index'] ?? 0),
                    title: $this->text($folge, 'title'),
                    overview: $this->text($folge, 'summary'),
                    airDate: $this->text($folge, 'originallyAvailableAt'),
                    runtime: isset($folge['duration']) ? (int) round(((int) $folge['duration']) / 60000) : null,
                );
            }

            $staffeln[] = new SeasonMetadata(
                number: $nummer,
                title: $this->text($staffel, 'title'),
                posterPath: $this->bildPfad($woher, $staffel),
                episodes: $folgen,
            );
        }

        return $staffeln;
    }

    public function test(): string
    {
        if (!$this->plex->aktiv) {
            throw new \RuntimeException('Die Plex-Anbindung ist abgeschaltet.');
        }

        if (!$this->plex->serverErreichbar()) {
            throw new \RuntimeException(
                'Es sind weder Server noch Merkmal hinterlegt. Richte Plex zuerst unter Einstellungen, Plex ein.'
            );
        }

        $bereiche = $this->bibliotheken();

        if ($bereiche === []) {
            throw new \RuntimeException('Der Plex-Server meldet keine Bibliotheken.');
        }

        // Mit einem Titel proben, den es sicher gibt, und die Zahl nennen.
        // "Discover antwortet" allein sagt nicht, ob auch etwas ankommt — und
        // genau daran hing es zuletzt.
        $ausDemKatalog = $this->plex->token === '' ? [] : $this->sucheBeiDiscover('Matrix', null);

        return sprintf(
            'Verbindung steht, %d %s im eigenen Netz. Plex Discover: %s.',
            count($bereiche),
            count($bereiche) === 1 ? 'Bibliothek' : 'Bibliotheken',
            $ausDemKatalog === []
                ? 'keine Treffer bei der Probe, die Suche nach noch nicht vorhandenen Titeln '
                  . 'bleibt damit leer'
                : count($ausDemKatalog) . ' Treffer bei der Probe'
        );
    }

    /**
     * Bilder laufen ueber Foyer und nicht unmittelbar zu Plex.
     *
     * Sonst stuende das Plex-Merkmal in jedem Bildverweis und damit im
     * Quelltext jeder Seite. Der Umweg ueber die eigene Adresse haelt es auf
     * dem Server.
     */
    public function bildUrl(?string $pfad, string $groesse = 'w500'): ?string
    {
        return $pfad === null || $pfad === '' ? null : '/plex-bild?pfad=' . rawurlencode($pfad);
    }

    // --- Suche ----------------------------------------------------------------

    /**
     * Sucht auf dem eigenen Server.
     *
     * Zuerst gezielt in den Bibliotheken: der Filter title= auf
     * /library/sections/{key}/all ist der berechenbarste Weg und liefert nur
     * Treffer aus der richtigen Bibliothek. Erst wenn das nichts ergibt, wird
     * die allgemeine Suche versucht — sie hat ueber die Jahre mehrere Formen
     * gehabt, und welche ein Server spricht, laesst sich von aussen nicht
     * ansehen. Deshalb werden alle bekannten Antwortformen ausgewertet.
     *
     * @return list<SearchHit>
     */
    private function sucheAufServer(string $query, ?MediaType $type): array
    {
        if (!$this->plex->serverErreichbar()) {
            return [];
        }

        $treffer = $this->sucheInBibliotheken($query, $type);

        return $treffer !== [] ? $treffer : $this->allgemeineSuche($query, $type);
    }

    /** @return list<SearchHit> */
    private function sucheInBibliotheken(string $query, ?MediaType $type): array
    {
        $roh = [];

        foreach ($this->bibliotheken() as $bibliothek) {
            $art = match ($bibliothek['type'] ?? '') {
                'movie' => MediaType::Movie,
                'show'  => MediaType::Series,
                default => null,
            };

            if ($art === null || ($type !== null && $art !== $type)) {
                continue;
            }

            try {
                $antwort = $this->http->get(
                    $this->plex->url('library/sections/' . ($bibliothek['key'] ?? '') . '/all'),
                    ['title' => $query, 'includeGuids' => 1, 'X-Plex-Token' => $this->plex->token],
                    ['Accept: application/json']
                );
            } catch (\Throwable) {
                continue;
            }

            if (!$antwort->isSuccess()) {
                continue;
            }

            $roh = [...$roh, ...$this->sammleEintraege($antwort->json())];
        }

        return $this->alsTreffer($roh, 's', $type);
    }

    /** @return list<SearchHit> */
    private function allgemeineSuche(string $query, ?MediaType $type): array
    {
        // /hubs/search ist der neuere Weg, /search der aeltere. Beide werden
        // versucht, bis einer etwas liefert.
        foreach (['hubs/search', 'search'] as $pfad) {
            try {
                $antwort = $this->http->get($this->plex->url($pfad), [
                    'query'        => $query,
                    'limit'        => 30,
                    'X-Plex-Token' => $this->plex->token,
                ], ['Accept: application/json']);
            } catch (\Throwable) {
                continue;
            }

            if (!$antwort->isSuccess()) {
                continue;
            }

            $treffer = $this->alsTreffer($this->sammleEintraege($antwort->json()), 's', $type);

            if ($treffer !== []) {
                return $treffer;
            }
        }

        return [];
    }

    /**
     * Sammelt alles ein, was nach einem Plex-Eintrag aussieht.
     *
     * Discover verschachtelt seine Treffer, und wie tief und unter welchem
     * Namen hat sich ueber die Jahre geaendert: mal Metadata, mal Video, mal
     * SearchResult, mal SearchResults, mal Hub. Die Schnittstelle ist nicht
     * dokumentiert, also laesst sich das weder nachlesen noch fuer die Zukunft
     * festschreiben.
     *
     * Statt auf eine Schreibweise zu setzen, wird der ganze Baum durchgegangen
     * und alles genommen, was einen ratingKey und eine brauchbare Art hat. Das
     * ist unelegant, aber es ueberlebt eine Umbenennung — und genau daran ist
     * die Suche zuvor gescheitert: gelesen wurde SearchResult, geliefert hat
     * Plex SearchResults.
     *
     * @param mixed $knoten
     * @return list<array<string, mixed>>
     */
    private function sammleEintraege(mixed $knoten): array
    {
        if (!is_array($knoten)) {
            return [];
        }

        // Ein Eintrag erkennt sich an ratingKey und einer Art, mit der Foyer
        // etwas anfangen kann.
        if (isset($knoten['ratingKey']) && in_array($knoten['type'] ?? '', ['movie', 'show'], true)) {
            return [$knoten];
        }

        $gefunden = [];

        foreach ($knoten as $unterknoten) {
            $gefunden = [...$gefunden, ...$this->sammleEintraege($unterknoten)];
        }

        return $gefunden;
    }

    /**
     * Die Bibliotheken des Servers, einmal je Aufruf geholt.
     *
     * @return list<array<string, mixed>>
     */
    private function bibliotheken(): array
    {
        if ($this->bibliotheken !== null) {
            return $this->bibliotheken;
        }

        try {
            return $this->bibliotheken = $this->eintraege('s', '/library/sections', 'Directory');
        } catch (\Throwable) {
            return $this->bibliotheken = [];
        }
    }

    /** @return list<SearchHit> */
    private function sucheBeiDiscover(string $query, ?MediaType $type): array
    {
        if ($this->plex->token === '') {
            return [];
        }

        try {
            $antwort = $this->http->get(self::DISCOVER . '/library/search', [
                'query'        => $query,
                'limit'        => 30,
                'searchTypes'  => 'movies,tv',
                'includeMetadata' => 1,
            ], $this->kopfzeilen());
        } catch (\Throwable) {
            return [];
        }

        if (!$antwort->isSuccess()) {
            return [];
        }

        return $this->alsTreffer($this->sammleEintraege($antwort->json()), 'd', $type);
    }

    /**
     * @param list<array<string, mixed>> $roh
     * @return list<SearchHit>
     */
    private function alsTreffer(array $roh, string $woher, ?MediaType $type): array
    {
        $treffer = [];

        foreach ($roh as $eintrag) {
            $art = $this->art($eintrag);

            if ($art === null || ($type !== null && $art !== $type)) {
                continue;
            }

            $kennungen = $this->kennungen($eintrag);

            $treffer[] = new SearchHit(
                mediaType: $art,
                providerId: $woher . ':' . ($eintrag['ratingKey'] ?? ''),
                quelle: self::schluessel(),
                title: $this->text($eintrag, 'title') ?? '',
                year: isset($eintrag['year']) ? (int) $eintrag['year'] : null,
                overview: $this->text($eintrag, 'summary'),
                posterPath: $this->bildPfad($woher, $eintrag),
                popularity: (float) ($eintrag['audienceRating'] ?? 0),
                originalTitle: $this->text($eintrag, 'originalTitle'),
                tmdbId: $kennungen['tmdb'],
                imdbId: $kennungen['imdb'] === null ? null : (string) $kennungen['imdb'],
            );
        }

        return $treffer;
    }

    // --- Einzelheiten ----------------------------------------------------------

    private function einzelheiten(string $id, MediaType $art): ItemMetadata
    {
        [$woher, $schluessel] = $this->zerlege($id);

        $eintraege = $this->eintraege($woher, "/library/metadata/$schluessel");
        $eintrag   = $eintraege[0] ?? null;

        if ($eintrag === null) {
            throw new \RuntimeException("Plex kennt den Eintrag $schluessel nicht.");
        }

        $genres = [];

        foreach ($eintrag['Genre'] ?? [] as $genre) {
            $name = $this->text($genre, 'tag');

            if ($name !== null) {
                $genres[] = $name;
            }
        }

        // Plex liefert Besetzung und Mannschaft als Geschwister des Eintrags:
        // Role mit Name, Rolle und Bild, Director und Writer nur mit Namen.
        // Das Bild liegt auf dem Plex-Server und laeuft deshalb ueber Foyers
        // eigene Weiterreichung, wie das Poster auch.
        $besetzung = [];

        foreach (array_slice($eintrag['Role'] ?? [], 0, 10) as $person) {
            $name = $this->text($person, 'tag');

            if ($name === null) {
                continue;
            }

            $besetzung[] = [
                'name'  => $name,
                'rolle' => $this->text($person, 'role'),
                'bild'  => $this->bildPfad($woher, $person, 'thumb'),
            ];
        }

        $mannschaft = [];

        foreach (['Director' => 'Director', 'Writer' => 'Screenplay'] as $feld => $aufgabe) {
            foreach ($eintrag[$feld] ?? [] as $person) {
                $name = $this->text($person, 'tag');

                if ($name !== null && count($mannschaft) < 4) {
                    $mannschaft[] = ['name' => $name, 'aufgabe' => $aufgabe];
                }
            }
        }

        $leute = array_filter(['cast' => $besetzung, 'crew' => $mannschaft]);

        $kennungen  = $this->kennungen($eintrag);
        $bewertungen = [];

        foreach (['rating' => 'kritik', 'audienceRating' => 'publikum'] as $feld => $name) {
            if (isset($eintrag[$feld])) {
                $bewertungen[$name] = ['value' => (float) $eintrag[$feld]];
            }
        }

        return new ItemMetadata(
            mediaType: $art,
            providerId: $id,
            quelle: self::schluessel(),
            title: $this->text($eintrag, 'title') ?? '',
            year: isset($eintrag['year']) ? (int) $eintrag['year'] : null,
            overview: $this->text($eintrag, 'summary'),
            status: $this->status($eintrag, $art),
            runtime: isset($eintrag['duration']) ? (int) round(((int) $eintrag['duration']) / 60000) : 0,
            genres: $genres,
            images: array_filter([
                'poster'   => $this->bildPfad($woher, $eintrag),
                'backdrop' => $this->bildPfad($woher, $eintrag, 'art'),
            ]),
            ratings: $bewertungen,
            people: $leute,
            alternativeTitles: array_filter([$this->text($eintrag, 'originalTitle')]),
            imdbId: $kennungen['imdb'] === null ? null : (string) $kennungen['imdb'],
            tvdbId: $kennungen['tvdb'],
            tmdbId: $kennungen['tmdb'],
            certification: $this->text($eintrag, 'contentRating'),
            network: $this->text($eintrag, 'studio'),
            originalLanguage: null,
            releaseDate: $this->text($eintrag, 'originallyAvailableAt'),
        );
    }

    // --- Innenleben ------------------------------------------------------------

    /**
     * Holt eine Liste von Eintraegen, entweder vom eigenen Server oder von
     * Discover.
     *
     * @return list<array<string, mixed>>
     */
    private function eintraege(string $woher, string $pfad, string $feld = 'Metadata'): array
    {
        if ($woher === 's') {
            if (!$this->plex->serverErreichbar()) {
                return [];
            }

            $antwort = $this->http->get(
                $this->plex->url(ltrim($pfad, '/')),
                ['X-Plex-Token' => $this->plex->token, 'includeGuids' => 1],
                ['Accept: application/json']
            );
        } else {
            $antwort = $this->http->get(
                self::DISCOVER . $pfad,
                ['includeGuids' => 1],
                $this->kopfzeilen()
            );
        }

        if (!$antwort->isSuccess()) {
            return [];
        }

        $behaelter = $antwort->json()['MediaContainer'] ?? [];

        // Plex legt Filme unter Video ab, alles Uebrige unter Metadata.
        return [...($behaelter[$feld] ?? []), ...($feld === 'Metadata' ? ($behaelter['Video'] ?? []) : [])];
    }

    /**
     * Trennt die Kennung in Herkunft und Schluessel.
     *
     * @return array{0:string, 1:string}
     */
    private function zerlege(string $id): array
    {
        if (preg_match('/^([sd]):(.+)$/', $id, $treffer) === 1) {
            return [$treffer[1], $treffer[2]];
        }

        // Ohne Vorsatz wird der eigene Server angenommen. So bleiben von Hand
        // eingetragene Kennungen brauchbar.
        return ['s', $id];
    }

    /** @param array<string, mixed> $eintrag */
    private function art(array $eintrag): ?MediaType
    {
        return match ($eintrag['type'] ?? '') {
            'movie' => MediaType::Movie,
            'show'  => MediaType::Series,
            default => null,
        };
    }

    /**
     * Zieht die Fremdkennungen aus den Guid-Eintraegen.
     *
     * Plex fuehrt sie als "tmdb://12345", "imdb://tt123", "tvdb://456". Sie
     * sind wertvoll: der Indexer sucht damit gezielter, und ein spaeterer
     * Wechsel der Metadatenquelle findet den Titel darueber wieder.
     *
     * @param array<string, mixed> $eintrag
     * @return array{tmdb:?int, tvdb:?int, imdb:?string}
     */
    private function kennungen(array $eintrag): array
    {
        $gefunden = ['tmdb' => null, 'tvdb' => null, 'imdb' => null];

        foreach ($eintrag['Guid'] ?? [] as $guid) {
            if (preg_match('#^(tmdb|tvdb|imdb)://(.+)$#', (string) ($guid['id'] ?? ''), $treffer) !== 1) {
                continue;
            }

            $gefunden[$treffer[1]] = $treffer[1] === 'imdb' ? $treffer[2] : (int) $treffer[2];
        }

        return $gefunden;
    }

    /** @param array<string, mixed> $eintrag */
    private function status(array $eintrag, MediaType $art): string
    {
        if ($art === MediaType::Movie) {
            return 'released';
        }

        return match ($this->text($eintrag, 'status')) {
            'ended', 'canceled' => 'ended',
            default             => 'continuing',
        };
    }

    /** @param array<string, mixed> $eintrag */
    private function text(array $eintrag, string $feld): ?string
    {
        $wert = trim((string) ($eintrag[$feld] ?? ''));

        return $wert === '' ? null : $wert;
    }

    /**
     * Der Bildpfad eines Plex-Eintrags, in der Form, die Foyer weiterverwendet.
     *
     * Mit dem Vorsatz der Herkunft: das Abrufen muss spaeter wissen, ob es
     * beim eigenen Server oder bei Discover nachfragen soll.
     *
     * Zwei Sorten kommen vor. Poster und Szenenbilder liegen auf dem eigenen
     * Server und stehen als Pfad da — sie bekommen das Herkunftszeichen und
     * laufen spaeter ueber Foyers Weiterreichung, weil der Plex-Server ein
     * Merkmal braucht, das nicht in den Browser gehoert.
     *
     * Darstellerbilder liefert Plex dagegen als fertige Adresse auf seinem
     * eigenen Bilddienst. Die darf nicht auch noch das Herkunftszeichen
     * bekommen: daraus wuerde «s:https://...», die Weiterreichung suchte das
     * auf dem Heimserver und faende nichts. Genau daran blieben die
     * Darstellerbilder leer, waehrend die Poster kamen.
     *
     * @param array<string, mixed> $eintrag
     */
    private function bildPfad(string $woher, array $eintrag, string $feld = 'thumb'): ?string
    {
        $pfad = $this->text($eintrag, $feld);

        if ($pfad === null) {
            return null;
        }

        return str_starts_with($pfad, 'http://') || str_starts_with($pfad, 'https://')
            ? $pfad
            : $woher . ':' . $pfad;
    }

    /** @return list<string> */
    private function kopfzeilen(): array
    {
        return [
            'Accept: application/json',
            'X-Plex-Token: ' . $this->plex->token,
            'X-Plex-Client-Identifier: ' . $this->plex->clientId,
            'X-Plex-Product: Foyer',
        ];
    }
}
