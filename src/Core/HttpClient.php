<?php

declare(strict_types=1);

namespace App\Core;

final class HttpClient implements HttpClientInterface
{
    public function __construct(
        private readonly int $timeoutSeconds = 30,
        private readonly string $userAgent = 'Foyer/' . Version::APP . ' (+' . Version::QUELLE . ')',
    ) {
    }

    /** @param array<string, string|int|bool|null> $query */
    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        return $this->request('GET', $this->withQuery($url, $query), null, $headers);
    }

    /**
     * Formular- oder Multipart-Daten senden.
     *
     * $fields nimmt ein Feld-Array oder einen fertig zusammengesetzten Rumpf
     * entgegen. Letzteres braucht der SABnzbd-Client, weil er die NZB-Datei als
     * Multipart-Teil selbst aufbaut.
     *
     * @param array<string, string|int|bool|null> $query
     * @param array<string, mixed>|string         $fields
     */
    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        return $this->request('POST', $this->withQuery($url, $query), $fields, $headers);
    }

    /** @param array<string, mixed> $payload */
    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        return $this->request(
            'POST',
            $url,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            [...$headers, 'Content-Type: application/json']
        );
    }

    /** @param array<string, string|int|bool|null> $query */
    private function withQuery(string $url, array $query): string
    {
        $filtered = array_filter($query, static fn (mixed $v): bool => $v !== null && $v !== '');

        if ($filtered === []) {
            return $url;
        }

        $normalised = array_map(
            static fn (mixed $v): string => is_bool($v) ? ($v ? '1' : '0') : (string) $v,
            $filtered
        );

        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($normalised);
    }

    private function request(string $method, string $url, mixed $body, array $headers): HttpResponse
    {
        $handle = curl_init($url);

        if ($handle === false) {
            throw new \RuntimeException("URL konnte nicht geoeffnet werden: $url");
        }

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_TIMEOUT        => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_USERAGENT      => $this->userAgent,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_ENCODING       => '',
        ]);

        // Foyer spricht mit Indexern, Clients und Katalogen ausschliesslich
        // HTTP. curl kann mehr, darunter «file://»: eine Adresse aus einer
        // fremden Antwort oder eine Weiterleitung haette damit eine Datei des
        // Servers gelesen. Die Namensform gibt es erst ab curl 7.85; aeltere
        // nehmen die Bitmaske.
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            curl_setopt($handle, CURLOPT_PROTOCOLS_STR, 'http,https');
            curl_setopt($handle, CURLOPT_REDIR_PROTOCOLS_STR, 'http,https');
        } else {
            curl_setopt($handle, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            curl_setopt($handle, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }

        // Wo die Wurzelzertifikate liegen. Ist auf dem Server eines
        // eingerichtet, liefert pfad() null und curl sucht selbst; sonst wird
        // das beigelegte gesetzt. Die Pruefung selbst bleibt in jedem Fall an.
        $buendel = Zertifikate::pfad();

        if ($buendel !== null) {
            curl_setopt($handle, CURLOPT_CAINFO, $buendel);
        }

        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        // Kopfzeilen mitlesen.
        //
        // Die Indexer liefern das Entpack-Kennwort auf zwei Wegen: im Kopf der
        // NZB-Datei — oder als «X-DNZB-Password» beim Abruf. Den zweiten hat
        // Foyer nie gesehen, weil die Antwort nur Status, Rumpf und Inhaltstyp
        // trug. Ein Kennwort, das mitgeliefert wird und im Papierkorb landet,
        // ist die aergerlichste Sorte fehlender Auskunft.
        $kopfzeilen = [];

        curl_setopt($handle, CURLOPT_HEADERFUNCTION, static function ($ch, string $zeile) use (&$kopfzeilen): int {
            $laenge = strlen($zeile);
            $teile  = explode(':', $zeile, 2);

            if (count($teile) === 2) {
                $kopfzeilen[mb_strtolower(trim($teile[0]))] = trim($teile[1]);
            }

            return $laenge;
        });

        $response = curl_exec($handle);

        if ($response === false) {
            $error = curl_error($handle);

            throw new \RuntimeException("Verbindung fehlgeschlagen: $error");
        }

        $status      = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $contentType = (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE);

        // Kein curl_close(): Den Handle gibt PHP seit 8.0 mit dem Objekt frei,
        // ab 8.5 meldet der Aufruf nur noch «veraltet».
        return new HttpResponse($status, (string) $response, $contentType, $kopfzeilen);
    }
}
