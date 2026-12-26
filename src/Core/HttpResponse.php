<?php

declare(strict_types=1);

namespace App\Core;

final class HttpResponse
{
    /**
     * @param array<string, string> $headers Kleingeschriebene Namen
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly string $contentType,
        public readonly array $headers = [],
    ) {
    }

    /**
     * Eine Kopfzeile, gleichgueltig wie der Server sie geschrieben hat.
     *
     * HTTP-Kopfzeilen sind laut Norm ohne Ruecksicht auf Gross- und
     * Kleinschreibung zu lesen, und jeder Server macht es anders:
     * «X-DNZB-Password», «x-dnzb-password», «X-Dnzb-Password». Wer hier
     * vergleicht, statt zu normalisieren, findet die Haelfte nicht.
     */
    public function header(string $name): ?string
    {
        return $this->headers[mb_strtolower($name)] ?? null;
    }

    public function isSuccess(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /** @return array<mixed> */
    public function json(): array
    {
        $decoded = json_decode($this->body, true);

        if (!is_array($decoded)) {
            throw new \RuntimeException('Antwort war kein gueltiges JSON: ' . substr($this->body, 0, 200));
        }

        return $decoded;
    }

    public function xml(): \SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        $xml      = simplexml_load_string($this->body);
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            throw new \RuntimeException('Antwort war kein gueltiges XML: ' . substr($this->body, 0, 200));
        }

        return $xml;
    }
}
