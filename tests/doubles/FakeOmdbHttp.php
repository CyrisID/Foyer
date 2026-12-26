<?php

declare(strict_types=1);

namespace App\Testing;

use App\Core\HttpClientInterface;
use App\Core\HttpResponse;

/**
 * OMDb als Doppel, samt der Eigenheiten, die im Umgang damit stoeren:
 * Jahresbereiche wie "2008-2013", das Wort "N/A" statt eines Leerwerts, und
 * Fehler, die mit HTTP 200 kommen.
 */
final class FakeOmdbHttp implements HttpClientInterface
{
    public const GUELTIG = 'gueltig';
    public const FALSCHER_SCHLUESSEL = 'falsch';
    public const KONTINGENT = 'kontingent';

    /** @var list<string> */
    public array $gesehen = [];

    public function __construct(private readonly string $zustand = self::GUELTIG)
    {
    }

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        $this->gesehen[] = $url . '?' . http_build_query($query);

        if ($this->zustand === self::FALSCHER_SCHLUESSEL) {
            return $this->json(['Response' => 'False', 'Error' => 'Invalid API key!']);
        }

        if ($this->zustand === self::KONTINGENT) {
            return $this->json(['Response' => 'False', 'Error' => 'Request limit reached!']);
        }

        if (isset($query['s'])) {
            return $this->suche((string) $query['s'], (string) ($query['type'] ?? ''));
        }

        if (isset($query['Season'])) {
            return $this->staffel((int) $query['Season']);
        }

        if (isset($query['i'])) {
            return $this->einzelheiten((string) $query['i']);
        }

        return $this->json(['Response' => 'False', 'Error' => 'Incorrect IMDb ID.']);
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        return $this->json(['Response' => 'False']);
    }

    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        return $this->json(['Response' => 'False']);
    }

    private function suche(string $begriff, string $art): HttpResponse
    {
        if (stripos($begriff, 'gibtsnicht') !== false) {
            return $this->json(['Response' => 'False', 'Error' => 'Movie not found!']);
        }

        $treffer = [
            ['Title' => 'The Exilant', 'Year' => '2015–2022', 'imdbID' => 'tt3230854',
             'Type' => 'series', 'Poster' => 'https://bilder.test/exilant.jpg'],
            ['Title' => 'Dorn: Part Two', 'Year' => '2024', 'imdbID' => 'tt15239678',
             'Type' => 'movie', 'Poster' => 'https://bilder.test/dorn2.jpg'],
            // Ohne Poster: kommt bei aelteren Titeln vor.
            ['Title' => 'Nebelkind', 'Year' => '1922', 'imdbID' => 'tt0013442',
             'Type' => 'movie', 'Poster' => 'N/A'],
        ];

        if ($art !== '') {
            $treffer = array_values(array_filter($treffer, static fn (array $t): bool => $t['Type'] === $art));
        }

        return $this->json(['Search' => $treffer, 'totalResults' => (string) count($treffer), 'Response' => 'True']);
    }

    private function einzelheiten(string $id): HttpResponse
    {
        return match ($id) {
            'tt3230854' => $this->json([
                'Title' => 'The Exilant', 'Year' => '2015–2022', 'Rated' => 'TV-14',
                'Released' => '14 Dec 2015', 'Runtime' => '60 min',
                'Genre' => 'Drama, Mystery, Sci-Fi', 'Plot' => 'In the 24th century.',
                'Language' => 'English, Chinese', 'Poster' => 'https://bilder.test/exilant.jpg',
                'imdbRating' => '8.5', 'imdbVotes' => '183,456', 'imdbID' => 'tt3230854',
                'Type' => 'series', 'totalSeasons' => '2', 'Response' => 'True',
            ]),
            'tt15239678' => $this->json([
                'Title' => 'Dorn: Part Two', 'Year' => '2024', 'Rated' => 'PG-13',
                'Released' => '01 Mar 2024', 'Runtime' => '166 min',
                'Genre' => 'Action, Adventure, Drama', 'Plot' => 'A miller defends his village.',
                'Language' => 'English', 'Poster' => 'https://bilder.test/dorn2.jpg',
                'imdbRating' => '8.5', 'imdbVotes' => '561,000', 'imdbID' => 'tt15239678',
                'Type' => 'movie', 'Response' => 'True',
            ]),
            // Ein noch laufender Titel: der Jahresbereich hat kein Ende.
            'tt0944947' => $this->json([
                'Title' => 'Laufende Serie', 'Year' => '2011–', 'Rated' => 'N/A',
                'Released' => 'N/A', 'Runtime' => 'N/A', 'Genre' => 'N/A', 'Plot' => 'N/A',
                'Language' => 'N/A', 'Poster' => 'N/A', 'imdbRating' => 'N/A',
                'imdbID' => 'tt0944947', 'Type' => 'series', 'totalSeasons' => '1',
                'Response' => 'True',
            ]),
            'tt0111161' => $this->json([
                'Title' => 'The Harborview Promise', 'Year' => '1994', 'Type' => 'movie',
                'imdbID' => 'tt0111161', 'Response' => 'True',
            ]),
            default => $this->json(['Response' => 'False', 'Error' => 'Incorrect IMDb ID.']),
        };
    }

    private function staffel(int $nummer): HttpResponse
    {
        $folgen = [];

        foreach (range(1, 3) as $n) {
            $folgen[] = [
                'Title'    => "Folge $n der Staffel $nummer",
                'Released' => sprintf('2015-%02d-%02d', $nummer, $n),
                'Episode'  => (string) $n,
                'imdbRating' => '8.0',
                'imdbID'   => "tt00000$nummer$n",
            ];
        }

        return $this->json([
            'Title' => 'The Exilant', 'Season' => (string) $nummer,
            'totalSeasons' => '2', 'Episodes' => $folgen, 'Response' => 'True',
        ]);
    }

    /** @param array<string, mixed> $daten */
    private function json(array $daten): HttpResponse
    {
        return new HttpResponse(200, (string) json_encode($daten), 'application/json');
    }
}
