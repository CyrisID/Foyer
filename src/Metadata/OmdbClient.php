<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Core\HttpClientInterface;
use App\Domain\MediaType;

/**
 * OMDb als Metadatenquelle.
 *
 * Die freie Stufe erlaubt tausend Abfragen am Tag und braucht nur einen
 * kostenlosen Schluessel. Dafuer sind drei Dinge schlechter als bei TMDB, und
 * es ist besser, sie zu kennen als sie zu entdecken:
 *
 * - Beschreibungen und Titel gibt es nur auf Englisch.
 * - Zu einzelnen Folgen liefert OMDb keinen Text und keine Laufzeit, nur
 *   Titel, Nummer und Sendedatum.
 * - Poster sind Verweise auf Amazon und fehlen bei aelteren Titeln oefter.
 *
 * Die Kennung ist die von IMDb, also etwas wie tt0111161.
 */
final class OmdbClient implements MetadataProvider
{
    private const BASIS = 'https://www.omdbapi.com/';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $schluessel,
    ) {
    }

    public static function schluessel(): string
    {
        return 'omdb';
    }

    /** @return list<SearchHit> */
    public function search(string $query, ?int $year = null, ?MediaType $type = null, bool $auchKatalog = false): array
    {
        $parameter = ['s' => $query, 'r' => 'json'];

        if ($year !== null) {
            $parameter['y'] = $year;
        }

        if ($type !== null) {
            $parameter['type'] = $type === MediaType::Movie ? 'movie' : 'series';
        }

        $daten = $this->hole($parameter);

        // Ohne Treffer meldet OMDb einen Fehler statt einer leeren Liste.
        if (($daten['Response'] ?? 'False') !== 'True') {
            return [];
        }

        $treffer = [];

        foreach ($daten['Search'] ?? [] as $eintrag) {
            $art = ($eintrag['Type'] ?? '') === 'series' ? MediaType::Series : MediaType::Movie;

            $treffer[] = new SearchHit(
                mediaType: $art,
                providerId: (string) ($eintrag['imdbID'] ?? ''),
                quelle: self::schluessel(),
                title: (string) ($eintrag['Title'] ?? ''),
                year: $this->jahr((string) ($eintrag['Year'] ?? '')),
                overview: null,
                posterPath: $this->bild((string) ($eintrag['Poster'] ?? '')),
                popularity: 0.0,
                originalTitle: null,
                tmdbId: null,
                imdbId: (string) ($eintrag['imdbID'] ?? ''),
            );
        }

        return $treffer;
    }

    public function movie(string $id): ItemMetadata
    {
        return $this->details($id, MediaType::Movie);
    }

    public function series(string $id): ItemMetadata
    {
        return $this->details($id, MediaType::Series);
    }

    /** @return list<SeasonMetadata> */
    public function seasons(string $id): array
    {
        $stamm = $this->hole(['i' => $id, 'plot' => 'short']);

        if (($stamm['Response'] ?? 'False') !== 'True') {
            throw new \RuntimeException((string) ($stamm['Error'] ?? 'OMDb kennt diese Kennung nicht.'));
        }

        $anzahl   = (int) ($stamm['totalSeasons'] ?? 0);
        $staffeln = [];

        for ($nummer = 1; $nummer <= $anzahl; $nummer++) {
            $daten = $this->hole(['i' => $id, 'Season' => $nummer]);

            if (($daten['Response'] ?? 'False') !== 'True') {
                continue;
            }

            $folgen = [];

            foreach ($daten['Episodes'] ?? [] as $folge) {
                $datum = (string) ($folge['Released'] ?? '');

                $folgen[] = new EpisodeMetadata(
                    number: (int) ($folge['Episode'] ?? 0),
                    title: (string) ($folge['Title'] ?? ''),
                    // OMDb liefert zu einzelnen Folgen weder Text noch Laufzeit.
                    overview: null,
                    airDate: $datum !== '' && $datum !== 'N/A' ? $datum : null,
                    runtime: null,
                );
            }

            $staffeln[] = new SeasonMetadata(
                number: $nummer,
                title: 'Staffel ' . $nummer,
                posterPath: null,
                episodes: $folgen,
            );
        }

        return $staffeln;
    }

    public function test(): string
    {
        if (trim($this->schluessel) === '') {
            throw new \RuntimeException('Es ist kein OMDb-Schlüssel hinterlegt.');
        }

        $daten = $this->hole(['i' => 'tt0111161']);

        if (($daten['Response'] ?? 'False') !== 'True') {
            $fehler = (string) ($daten['Error'] ?? 'unbekannter Fehler');

            throw new \RuntimeException(
                str_contains(strtolower($fehler), 'api key')
                    ? "OMDb lehnt den Schlüssel ab: $fehler"
                    : "OMDb meldet: $fehler"
            );
        }

        return sprintf('Verbindung steht, Probeabfrage lieferte «%s».', $daten['Title'] ?? '?');
    }

    public function bildUrl(?string $pfad, string $groesse = 'w500'): ?string
    {
        // OMDb liefert bereits vollstaendige Adressen, es gibt nichts anzuhaengen.
        return $pfad === null || $pfad === '' ? null : $pfad;
    }

    // --- Innenleben -----------------------------------------------------------

    private function details(string $id, MediaType $art): ItemMetadata
    {
        $daten = $this->hole(['i' => $id, 'plot' => 'full']);

        if (($daten['Response'] ?? 'False') !== 'True') {
            throw new \RuntimeException((string) ($daten['Error'] ?? 'OMDb kennt diese Kennung nicht.'));
        }

        $genres = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) ($daten['Genre'] ?? ''))
        ), static fn (string $g): bool => $g !== '' && $g !== 'N/A'));

        $bewertungen = [];

        if (($daten['imdbRating'] ?? 'N/A') !== 'N/A') {
            $bewertungen['imdb'] = [
                'value' => (float) $daten['imdbRating'],
                'votes' => (int) str_replace(',', '', (string) ($daten['imdbVotes'] ?? '0')),
            ];
        }

        return new ItemMetadata(
            mediaType: $art,
            providerId: $id,
            quelle: self::schluessel(),
            title: $this->wert($daten, 'Title') ?? '',
            year: $this->jahr((string) ($daten['Year'] ?? '')),
            overview: $this->wert($daten, 'Plot'),
            status: $this->status($daten, $art),
            runtime: $this->laufzeit((string) ($daten['Runtime'] ?? '')),
            genres: $genres,
            images: [],
            ratings: $bewertungen,
            alternativeTitles: [],
            imdbId: $id,
            tvdbId: null,
            tmdbId: null,
            certification: $this->wert($daten, 'Rated'),
            network: null,
            originalLanguage: $this->sprache((string) ($daten['Language'] ?? '')),
            releaseDate: $this->datum((string) ($daten['Released'] ?? '')),
        );
    }

    /**
     * @param array<string, mixed> $daten
     */
    private function status(array $daten, MediaType $art): string
    {
        if ($art === MediaType::Movie) {
            return 'released';
        }

        // Bei Serien steckt der Zustand im Jahresbereich: "2008–2013" ist
        // beendet, "2008–" laeuft noch.
        $jahre = (string) ($daten['Year'] ?? '');

        return preg_match('/[–-]\s*\d{4}/u', $jahre) === 1 ? 'ended' : 'continuing';
    }

    /** @param array<string, mixed> $daten */
    private function wert(array $daten, string $feld): ?string
    {
        $wert = trim((string) ($daten[$feld] ?? ''));

        return $wert === '' || $wert === 'N/A' ? null : $wert;
    }

    private function jahr(string $roh): ?int
    {
        return preg_match('/(\d{4})/', $roh, $treffer) === 1 ? (int) $treffer[1] : null;
    }

    private function laufzeit(string $roh): int
    {
        return preg_match('/(\d+)\s*min/i', $roh, $treffer) === 1 ? (int) $treffer[1] : 0;
    }

    private function sprache(string $roh): ?string
    {
        $erste = trim((string) (explode(',', $roh)[0] ?? ''));

        if ($erste === '' || $erste === 'N/A') {
            return null;
        }

        // OMDb nennt die Sprache ausgeschrieben. Fuer die haeufigsten wird das
        // Kuerzel eingesetzt, alles Uebrige bleibt, wie es ist.
        return [
            'English' => 'en', 'German' => 'de', 'French' => 'fr', 'Spanish' => 'es',
            'Italian' => 'it', 'Japanese' => 'ja', 'Korean' => 'ko', 'Danish' => 'da',
            'Swedish' => 'sv', 'Norwegian' => 'no', 'Dutch' => 'nl', 'Polish' => 'pl',
        ][$erste] ?? mb_strtolower(mb_substr($erste, 0, 2));
    }

    private function datum(string $roh): ?string
    {
        if ($roh === '' || $roh === 'N/A') {
            return null;
        }

        $zeit = strtotime($roh);

        return $zeit === false ? null : date('Y-m-d', $zeit);
    }

    private function bild(string $roh): ?string
    {
        return $roh === '' || $roh === 'N/A' ? null : $roh;
    }

    /**
     * @param array<string, string|int|bool|null> $parameter
     * @return array<string, mixed>
     */
    private function hole(array $parameter): array
    {
        if (trim($this->schluessel) === '') {
            throw new \RuntimeException('Es ist kein OMDb-Schlüssel hinterlegt.');
        }

        $antwort = $this->http->get(self::BASIS, [...$parameter, 'apikey' => $this->schluessel]);

        if ($antwort->status === 401) {
            throw new \RuntimeException('OMDb hat den Schlüssel abgelehnt.');
        }

        if (!$antwort->isSuccess()) {
            throw new \RuntimeException("OMDb antwortete mit HTTP {$antwort->status}.");
        }

        return $antwort->json();
    }
}
