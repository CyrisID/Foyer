<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Erlaubt es, den HTTP-Zugriff in Tests zu ersetzen. Ohne diese Schnittstelle
 * liesse sich die Metadatenanbindung nur mit echtem API-Schluessel und echter
 * Internetverbindung pruefen.
 */
interface HttpClientInterface
{
    /** @param array<string, string|int|bool|null> $query */
    public function get(string $url, array $query = [], array $headers = []): HttpResponse;

    /**
     * @param array<string, string|int|bool|null> $query
     * @param array<string, mixed>|string         $fields
     */
    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse;

    /** @param array<string, mixed> $payload */
    public function postJson(string $url, array $payload, array $headers = []): HttpResponse;
}
