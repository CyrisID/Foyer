<?php

declare(strict_types=1);

namespace App\Testing;

use App\Core\HttpClientInterface;
use App\Core\HttpResponse;

/**
 * Ein Plex-Server mit Bestand, dazu Plex Discover.
 *
 * Nachgebildet ist auch, was im Umgang mit Plex stoert: Filme liegen unter
 * Video statt unter Metadata, Laufzeiten kommen in Millisekunden, und die
 * Fremdkennungen stecken als "tmdb://123" in einer Guid-Liste.
 */
final class FakePlexMetadata implements HttpClientInterface
{
    public const NORMAL           = 'normal';
    public const DISCOVER_STUMM   = 'discover_stumm';
    public const SERVER_STUMM     = 'server_stumm';
    // Ein Server, der den Bibliotheksfilter nicht kennt und nur /hubs/search hat.
    public const NUR_HUBS         = 'nur_hubs';

    /** @var list<string> */
    public array $gesehen = [];

    public function __construct(private readonly string $zustand = self::NORMAL)
    {
    }

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        $this->gesehen[] = $url;

        $istDiscover = str_contains($url, 'discover.provider.plex.tv');

        if ($istDiscover && $this->zustand === self::DISCOVER_STUMM) {
            return new HttpResponse(503, '', 'text/plain');
        }

        if (!$istDiscover && $this->zustand === self::SERVER_STUMM) {
            throw new \RuntimeException('Verbindung fehlgeschlagen: Connection refused');
        }

        if (str_ends_with($url, '/library/sections')) {
            return $this->json(['MediaContainer' => ['Directory' => [
                ['key' => '1', 'title' => 'Filme', 'type' => 'movie'],
                ['key' => '2', 'title' => 'Serien', 'type' => 'show'],
            ]]]);
        }

        // Gezielte Suche in einer Bibliothek.
        if (preg_match('#/library/sections/(\d+)/all#', $url, $treffer) === 1 && isset($query['title'])) {
            if ($this->zustand === self::NUR_HUBS) {
                return $this->json(['MediaContainer' => []]);
            }

            return $this->bibliothekssuche((int) $treffer[1], (string) $query['title']);
        }

        if (str_contains($url, '/hubs/search')) {
            return $this->hubSuche((string) ($query['query'] ?? ''));
        }

        if (str_contains($url, '/search')) {
            return $istDiscover
                ? $this->discoverSuche((string) ($query['query'] ?? ''))
                : $this->serverSuche((string) ($query['query'] ?? ''));
        }

        if (preg_match('#/library/metadata/(\d+)/children#', $url, $treffer) === 1) {
            return $this->kinder((int) $treffer[1]);
        }

        if (preg_match('#/library/metadata/(\d+)#', $url, $treffer) === 1) {
            return $this->einzelheiten((int) $treffer[1]);
        }

        if (str_contains($url, '/library/parts/') || str_contains($url, '/photo/')) {
            return new HttpResponse(200, 'BILDDATEN', 'image/jpeg');
        }

        return $this->json(['MediaContainer' => []]);
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        return $this->json(['MediaContainer' => []]);
    }

    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        return $this->json(['MediaContainer' => []]);
    }

    /** Der Filter title= auf einer einzelnen Bibliothek. */
    private function bibliothekssuche(int $bibliothek, string $titel): HttpResponse
    {
        // Bibliothek 1 sind Filme, 2 sind Serien.
        if ($bibliothek === 1 && stripos($titel, 'Dorn') !== false) {
            return $this->json(['MediaContainer' => ['Video' => [$this->film()]]]);
        }

        if ($bibliothek === 2 && stripos($titel, 'Chronisten') !== false) {
            return $this->json(['MediaContainer' => ['Metadata' => [$this->serie()]]]);
        }

        return $this->json(['MediaContainer' => []]);
    }

    /** /hubs/search legt die Treffer in Huben ab. */
    private function hubSuche(string $begriff): HttpResponse
    {
        $filme  = stripos($begriff, 'Dorn') !== false ? [$this->film()] : [];
        $serien = stripos($begriff, 'Chronisten') !== false ? [$this->serie()] : [];

        return $this->json(['MediaContainer' => ['Hub' => [
            ['type' => 'movie', 'Metadata' => $filme],
            ['type' => 'show',  'Metadata' => $serien],
        ]]]);
    }

    private function serverSuche(string $begriff): HttpResponse
    {
        if (stripos($begriff, 'Chronisten') !== false) {
            // Serien liegen unter Metadata.
            return $this->json(['MediaContainer' => ['Metadata' => [$this->serie()]]]);
        }

        if (stripos($begriff, 'Dorn') !== false) {
            // Filme legt Plex unter Video ab, nicht unter Metadata.
            return $this->json(['MediaContainer' => ['Video' => [$this->film()]]]);
        }

        return $this->json(['MediaContainer' => []]);
    }

    /**
     * Discover verschachtelt seine Treffer, und der Name der Gruppe hat sich
     * ueber die Zeit geaendert. Hier steht die Form, an der Foyer einmal
     * gescheitert ist: SearchResults in der Mehrzahl.
     */
    private function discoverSuche(string $begriff): HttpResponse
    {
        $eintrag = [
            'ratingKey' => '90001', 'type' => 'movie', 'title' => 'Nur bei Discover',
            'year' => 2019, 'summary' => 'Ein Film, den es hier nicht gibt.',
            'thumb' => '/library/metadata/90001/thumb/1',
            'Guid' => [['id' => 'tmdb://424694'], ['id' => 'imdb://tt10016180']],
        ];

        // Auch ein Titel, den der eigene Server bereits hat: er darf beim
        // Entdecken nicht doppelt erscheinen.
        $auchLokal = $this->film();

        return $this->json(['MediaContainer' => ['SearchResults' => [
            [
                'id'           => 'external',
                'SearchResult' => [
                    ['score' => 0.9, 'Metadata' => $eintrag],
                    ['score' => 0.8, 'Metadata' => $auchLokal],
                ],
            ],
        ]]]);
    }

    private function einzelheiten(int $schluessel): HttpResponse
    {
        return match ($schluessel) {
            101     => $this->json(['MediaContainer' => ['Video' => [$this->film()]]]),
            201     => $this->json(['MediaContainer' => ['Metadata' => [$this->serie()]]]),
            90001   => $this->json(['MediaContainer' => ['Metadata' => [[
                'ratingKey' => '90001', 'type' => 'movie', 'title' => 'Nur bei Discover',
                'year' => 2019, 'duration' => 7200000,
                'Guid' => [['id' => 'tmdb://424694']],
            ]]]]),
            default => $this->json(['MediaContainer' => []]),
        };
    }

    private function kinder(int $schluessel): HttpResponse
    {
        // Staffeln der Serie
        if ($schluessel === 201) {
            return $this->json(['MediaContainer' => ['Metadata' => [
                ['ratingKey' => '2010', 'type' => 'season', 'index' => 0, 'title' => 'Specials',
                 'thumb' => '/library/metadata/2010/thumb/1'],
                ['ratingKey' => '2011', 'type' => 'season', 'index' => 1, 'title' => 'Staffel 1',
                 'thumb' => '/library/metadata/2011/thumb/1'],
            ]]]);
        }

        // Folgen einer Staffel
        $folgen = [];

        foreach (range(1, 3) as $n) {
            $folgen[] = [
                'ratingKey' => (string) ($schluessel * 10 + $n),
                'type'      => 'episode',
                'index'     => $n,
                'title'     => "Folge $n",
                'summary'   => "Beschreibung zu Folge $n.",
                'originallyAvailableAt' => sprintf('2019-05-%02d', $n),
                'duration'  => 3_300_000,
            ];
        }

        return $this->json(['MediaContainer' => ['Metadata' => $folgen]]);
    }

    /** @return array<string, mixed> */
    private function film(): array
    {
        return [
            'ratingKey' => '101', 'type' => 'movie', 'title' => 'Dorn: Part Two',
            'originalTitle' => 'Dorn: Part Two', 'year' => 2024,
            'summary' => 'Ein Müller verteidigt sein Dorf.',
            'contentRating' => 'FSK 12', 'studio' => 'Musterstudio',
            'originallyAvailableAt' => '2024-02-28',
            // Plex rechnet in Millisekunden.
            'duration' => 9_960_000,
            'rating' => 8.2, 'audienceRating' => 9.1,
            'thumb' => '/library/metadata/101/thumb/1',
            'art'   => '/library/metadata/101/art/1',
            'Genre' => [['tag' => 'Science-Fiction'], ['tag' => 'Abenteuer']],
            // Plex nennt Besetzung und Mannschaft als Geschwister des Eintrags.
            'Role'  => [
                // So liefert Plex Darstellerbilder tatsaechlich: als fertige
                // Adresse auf seinem eigenen Bilddienst, nicht als Pfad.
                ['tag' => 'Erster Darsteller',  'role' => 'Held',   'thumb' => 'https://metadata-static.plex.tv/a/people/abc.jpg'],
                ['tag' => 'Zweite Darstellerin','role' => 'Heldin', 'thumb' => '/library/metadata/101/role/2'],
                ['tag' => 'Dritter',            'role' => 'Nachbar'],
            ],
            'Director' => [['tag' => 'Die Regie']],
            'Writer'   => [['tag' => 'Das Drehbuch']],
            'Guid'  => [['id' => 'imdb://tt15239678'], ['id' => 'tmdb://693134'], ['id' => 'tvdb://12345']],
        ];
    }

    /** @return array<string, mixed> */
    private function serie(): array
    {
        return [
            'ratingKey' => '201', 'type' => 'show', 'title' => 'Chronisten',
            'year' => 2019, 'summary' => 'Die Geschichte der Katastrophe.',
            'contentRating' => 'FSK 16', 'studio' => 'Sender B', 'status' => 'ended',
            'originallyAvailableAt' => '2019-05-06',
            'duration' => 3_300_000,
            'thumb' => '/library/metadata/201/thumb/1',
            'Genre' => [['tag' => 'Drama']],
            'Guid'  => [['id' => 'tmdb://87108'], ['id' => 'tvdb://360893']],
        ];
    }

    /** @param array<string, mixed> $daten */
    private function json(array $daten): HttpResponse
    {
        return new HttpResponse(200, (string) json_encode($daten), 'application/json');
    }
}
