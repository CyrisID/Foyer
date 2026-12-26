<?php

declare(strict_types=1);

namespace App\Testing;

use App\Core\HttpClientInterface;
use App\Core\HttpResponse;

/**
 * Ein Plex-Server und plex.tv als Doppel.
 *
 * Damit lassen sich Bibliotheksauffrischung, Zugangspruefung und Merkliste
 * pruefen, ohne einen echten Server zu brauchen. Der Doppel merkt sich alle
 * Aufrufe, sodass ein Test nachsehen kann, was Foyer tatsaechlich angestossen
 * hat.
 */
final class FakePlexHttp implements HttpClientInterface
{
    /** @var list<string> */
    public array $aufrufe = [];

    /** @var list<array{bibliothek:string, pfad:string}> */
    public array $aufgefrischt = [];

    /**
     * Wer sich ausser dem Besitzer mit eigenem Merkmal anmelden kann. Der
     * Besitzer ist das Konto hinter $merkmal (4711).
     */
    private const KONTEN = [
        'merkmal-anna'    => '{"id":8801,"username":"anna","email":"anna@example.org"}',
        'merkmal-fremder' => '{"id":8803,"username":"fremder","email":"fremd@example.org"}',
    ];

    /**
     * @param string|null $pinMerkmal Was die eingeloeste Kennung liefert, also
     *        wer sich gerade anmeldet; ohne Angabe der Besitzer.
     * @param bool $listeFaellt plex.tv beantwortet die Frage nach den
     *        Freigaben nicht.
     */
    public function __construct(
        private readonly string $merkmal = 'gutes-merkmal',
        private readonly bool $freigegeben = true,
        private readonly ?string $pinMerkmal = null,
        private readonly bool $listeFaellt = false,
    ) {
    }

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        $this->aufrufe[] = $url;

        // --- Server im eigenen Netz -------------------------------------
        if (str_contains($url, '/library/sections/') && str_contains($url, '/refresh')) {
            preg_match('#/library/sections/(\d+)/refresh#', $url, $treffer);

            $this->aufgefrischt[] = [
                'bibliothek' => $treffer[1] ?? '?',
                'pfad'       => (string) ($query['path'] ?? ''),
            ];

            return $this->antwort(200, '{}');
        }

        if (str_ends_with($url, '/library/sections')) {
            return $this->antwort(200, json_encode(['MediaContainer' => ['Directory' => [
                ['key' => '1', 'title' => 'Filme', 'type' => 'movie',
                 'Location' => [['path' => '/tmp/medien/filme']]],
                ['key' => '2', 'title' => 'Serien', 'type' => 'show',
                 'Location' => [['path' => '/tmp/medien/serien']]],
                // Absichtlich verschachtelt: eine Unterbibliothek muss die
                // genauere Zuordnung gewinnen.
                ['key' => '3', 'title' => 'Doku-Serien', 'type' => 'show',
                 'Location' => [['path' => '/tmp/medien/serien/doku']]],
            ]]]));
        }

        if (str_ends_with($url, '/identity')) {
            return $this->antwort(200, '{"MediaContainer":{"machineIdentifier":"abc123"}}');
        }

        // --- plex.tv ------------------------------------------------------
        if (str_contains($url, '/api/v2/pins/')) {
            return $this->antwort(200, json_encode(['authToken' => $this->pinMerkmal ?? $this->merkmal]));
        }

        if (str_ends_with($url, '/api/v2/user')) {
            if (in_array("X-Plex-Token: {$this->merkmal}", $headers, true)) {
                return $this->antwort(200, '{"id":4711,"username":"konrad","email":"p@example.org"}');
            }

            foreach (self::KONTEN as $merkmal => $konto) {
                if (in_array("X-Plex-Token: $merkmal", $headers, true)) {
                    return $this->antwort(200, $konto);
                }
            }

            return $this->antwort(401, '{"error":"unauthorized"}');
        }

        if (str_ends_with($url, '/api/users') && $this->listeFaellt) {
            return $this->antwort(503, '{}');
        }

        if (str_ends_with($url, '/api/users')) {
            $server = $this->freigegeben
                ? '<Server machineIdentifier="abc123" name="Wohnzimmer"/>' : '';

            return $this->antwort(200, <<<XML
                <?xml version="1.0" encoding="UTF-8"?>
                <MediaContainer>
                    <User id="8801" username="anna" email="anna@example.org">$server</User>
                    <User id="8802" username="bruno" email="bruno@example.org">$server</User>
                    <User id="8803" username="fremder" email="fremd@example.org"/>
                </MediaContainer>
                XML);
        }

        if (str_contains($url, '/library/sections/watchlist/all')) {
            return $this->antwort(200, json_encode(['MediaContainer' => ['Metadata' => [
                ['title' => 'Arkade', 'year' => 2016, 'type' => 'movie',
                 'Guid' => [['id' => 'imdb://tt2543164'], ['id' => 'tmdb://329865']]],
                ['title' => 'Seebeben', 'year' => 2022, 'type' => 'show',
                 'Guid' => [['id' => 'tmdb://95396']]],
                // Ohne TMDB-Nummer: muss übersprungen werden.
                ['title' => 'Etwas Obskures', 'year' => 1998, 'type' => 'movie',
                 'Guid' => [['id' => 'imdb://tt0000001']]],
            ]]]));
        }

        return $this->antwort(404, '{}');
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        $this->aufrufe[] = $url;

        if (str_ends_with($url, '/api/v2/pins')) {
            return $this->antwort(201, '{"id":12345,"code":"ABCD"}');
        }

        return $this->antwort(404, '{}');
    }

    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        return $this->antwort(404, '{}');
    }

    private function antwort(int $status, string $rumpf): HttpResponse
    {
        return new HttpResponse($status, $rumpf, str_starts_with(ltrim($rumpf), '<')
            ? 'application/xml' : 'application/json');
    }
}
