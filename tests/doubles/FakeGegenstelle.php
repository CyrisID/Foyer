<?php

declare(strict_types=1);

namespace App\Testing;

use App\Core\HttpClientInterface;
use App\Core\HttpResponse;

/**
 * Gegenstellen fuer die Diagnose: ein Newznab-Indexer, ein SABnzbd und ein
 * NZBGet, jeweils in einer gesunden und mehreren kranken Fassungen.
 *
 * Die kranken Fassungen sind der eigentliche Zweck. Dass eine funktionierende
 * Verbindung erkannt wird, ist die leichte Uebung; dass ein abgelehnter
 * Schluessel, eine falsche Adresse und ein nicht erreichbarer Ablageordner
 * jeweils als das erkannt werden, was sie sind, ist die schwere.
 */
final class FakeGegenstelle implements HttpClientInterface
{
    public const GESUND            = 'gesund';
    public const FALSCHER_SCHLUESSEL = 'falscher_schluessel';
    public const KEINE_VERBINDUNG   = 'keine_verbindung';
    public const HTML_STATT_XML     = 'html';
    public const OHNE_SERIEN        = 'ohne_serien';
    public const KONTINGENT_ERSCHOEPFT = 'kontingent';
    public const ANGEHALTEN         = 'angehalten';
    public const FREMDER_ORDNER     = 'fremder_ordner';
    public const OHNE_KATEGORIEN    = 'ohne_kategorien';
    public const ZERTIFIKAT         = 'zertifikat';

    /** @var list<string> */
    public array $gesehen = [];

    public function __construct(
        private readonly string $zustand = self::GESUND,
        private readonly string $ablageordner = '/tmp',
    ) {
    }

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        $voll = $url . ($query === [] ? '' : '?' . http_build_query($query));
        $this->gesehen[] = $voll;

        if ($this->zustand === self::KEINE_VERBINDUNG) {
            throw new \RuntimeException('Verbindung fehlgeschlagen: Could not resolve host: indexer.test');
        }

        // Unter Windows ohne eingetragenes Wurzelzertifikat-Buendel scheitert
        // jede HTTPS-Verbindung genau so.
        if ($this->zustand === self::ZERTIFIKAT) {
            throw new \RuntimeException('Verbindung fehlgeschlagen: SSL certificate problem: '
                . 'unable to get local issuer certificate');
        }

        if ($this->zustand === self::HTML_STATT_XML) {
            return new HttpResponse(200, '<!DOCTYPE html><html><head><title>Anmelden</title></head>'
                . '<body><h1>Bitte anmelden</h1></body></html>', 'text/html');
        }

        // --- SABnzbd ------------------------------------------------------
        if (isset($query['mode'])) {
            return $this->sabnzbd((string) $query['mode'], $query);
        }

        // --- Newznab ------------------------------------------------------
        return $this->newznab($query);
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        $this->gesehen[] = $url;

        return new HttpResponse(404, '{}', 'application/json');
    }

    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        // Die Zugangsdaten stehen bei NZBGet im Adressteil.
        $this->gesehen[] = preg_replace('#://[^@/]+@#', '://***@', $url) ?? $url;

        if ($this->zustand === self::KEINE_VERBINDUNG) {
            throw new \RuntimeException('Verbindung fehlgeschlagen: Connection refused');
        }

        if ($this->zustand === self::ZERTIFIKAT) {
            throw new \RuntimeException('Verbindung fehlgeschlagen: SSL certificate problem: '
                . 'unable to get local issuer certificate');
        }

        if ($this->zustand === self::FALSCHER_SCHLUESSEL) {
            return new HttpResponse(401, 'Unauthorized', 'text/plain');
        }

        return match ((string) ($payload['method'] ?? '')) {
            'version' => new HttpResponse(200, '{"version":"21.1","result":"21.1"}', 'application/json'),
            'status'  => new HttpResponse(200, json_encode([
                'result' => ['DownloadPaused' => $this->zustand === self::ANGEHALTEN],
            ]), 'application/json'),
            'config'  => new HttpResponse(200, json_encode([
                'result' => [
                    ['Name' => 'MainDir', 'Value' => '/downloads'],
                    ['Name' => 'DestDir', 'Value' => $this->zustand === self::FREMDER_ORDNER
                        ? '/gibt/es/hier/nicht' : $this->ablageordner],
                ],
            ]), 'application/json'),
            default   => new HttpResponse(200, '{"result":null}', 'application/json'),
        };
    }

    /** @param array<string, mixed> $query */
    private function newznab(array $query): HttpResponse
    {
        $art       = (string) ($query['t'] ?? '');
        $schluessel = (string) ($query['apikey'] ?? '');

        if ($art === 'caps') {
            return new HttpResponse(200, $this->caps(), 'application/xml');
        }

        if ($this->zustand === self::FALSCHER_SCHLUESSEL) {
            return new HttpResponse(200,
                '<?xml version="1.0"?><error code="100" description="Incorrect user credentials"/>',
                'application/xml');
        }

        if ($this->zustand === self::KONTINGENT_ERSCHOEPFT) {
            return new HttpResponse(200,
                '<?xml version="1.0"?><error code="500" description="Request limit reached"/>',
                'application/xml');
        }

        if ($schluessel === '') {
            return new HttpResponse(200,
                '<?xml version="1.0"?><error code="200" description="Missing parameter (apikey)"/>',
                'application/xml');
        }

        $eintraege = '';

        foreach (range(1, 5) as $n) {
            $eintraege .= "<item><title>Beispiel.S01E0$n.1080p.WEB-DL-GRP</title>"
                . "<enclosure url=\"https://indexer.test/nzb/$n\" length=\"1500000000\"/></item>";
        }

        return new HttpResponse(200,
            '<?xml version="1.0"?><rss version="2.0"><channel>' . $eintraege . '</channel></rss>',
            'application/xml');
    }

    private function caps(): string
    {
        $kategorien = match ($this->zustand) {
            self::OHNE_SERIEN => '<category id="2000" name="Movies"><subcat id="2040" name="HD"/></category>',
            self::OHNE_KATEGORIEN => '<category id="7000" name="Other"/>',
            default => '<category id="2000" name="Movies"><subcat id="2040" name="HD"/></category>'
                . '<category id="5000" name="TV"><subcat id="5040" name="HD"/></category>',
        };

        return '<?xml version="1.0"?><caps>'
            . '<server version="1.0" title="Testindexer"/>'
            . "<categories>$kategorien</categories></caps>";
    }

    /** @param array<string, mixed> $query */
    private function sabnzbd(string $modus, array $query): HttpResponse
    {
        if ($modus === 'version') {
            return new HttpResponse(200, '{"version":"4.2.3"}', 'application/json');
        }

        if ($this->zustand === self::FALSCHER_SCHLUESSEL) {
            return new HttpResponse(200, '{"status":false,"error":"API Key Incorrect"}', 'application/json');
        }

        return match ($modus) {
            'queue' => new HttpResponse(200, json_encode([
                'queue' => ['paused' => $this->zustand === self::ANGEHALTEN, 'slots' => []],
            ]), 'application/json'),
            'get_cats' => new HttpResponse(200, json_encode([
                'categories' => $this->zustand === self::OHNE_KATEGORIEN
                    ? ['*', 'default']
                    : ['*', 'filme', 'serien'],
            ]), 'application/json'),
            'get_config' => new HttpResponse(200, json_encode([
                'config' => ['misc' => ['complete_dir' => $this->zustand === self::FREMDER_ORDNER
                    ? '/gibt/es/hier/nicht' : $this->ablageordner]],
            ]), 'application/json'),
            default => new HttpResponse(200, '{}', 'application/json'),
        };
    }
}
