<?php

declare(strict_types=1);

namespace App\Testing;

use App\Core\HttpClientInterface;
use App\Core\HttpResponse;

/**
 * Bedient Indexer und Download-Client zugleich, damit sich der komplette Weg
 * pruefen laesst: Release finden, NZB laden, an SABnzbd uebergeben.
 *
 * Bewusst wird nicht der Download-Client als Ganzes ersetzt, sondern nur seine
 * HTTP-Ebene. So laeuft der echte SabnzbdClient mit, samt Aufbau des
 * Multipart-Uploads und Auswertung der Antwort.
 */
final class FakeUsenetHttp implements HttpClientInterface
{
    private FakeNewznabHttp $indexer;

    /** @var list<array{name:string, category:string, priority:string}> */
    public array $submitted = [];

    /**
     * Auftraege, die der Client kennen soll, unabhaengig davon, ob sie ueber
     * dieses Doppel uebergeben wurden. Damit laesst sich der Abgleich auch
     * dann pruefen, wenn die Uebergabe in einem frueheren Schritt geschah.
     *
     * @var array<string, array{title:string, status:string, size:int, left:int, path:?string, message:?string}>
     */
    public array $clientItems = [];

    /** @var list<string> */
    public array $calls = [];

    public function __construct()
    {
        $this->indexer = new FakeNewznabHttp();
    }

    /** Meldet einen Auftrag als laufend. */
    public function reportDownloading(string $downloadId, string $title, int $size, int $left): void
    {
        $this->clientItems[$downloadId] = [
            'title' => $title, 'status' => 'downloading',
            'size' => $size, 'left' => $left, 'path' => null, 'message' => null,
        ];
    }

    /** Meldet einen Auftrag, der in der Warteschlange wartet und noch nicht laedt. */
    public function reportQueued(string $downloadId, string $title, int $size): void
    {
        $this->clientItems[$downloadId] = [
            'title' => $title, 'status' => 'queued',
            'size' => $size, 'left' => $size, 'path' => null, 'message' => null,
        ];
    }

    /** Meldet einen Auftrag als fertig, samt Ablageordner. */
    public function reportCompleted(string $downloadId, string $title, int $size, string $path): void
    {
        $this->clientItems[$downloadId] = [
            'title' => $title, 'status' => 'completed',
            'size' => $size, 'left' => 0, 'path' => $path, 'message' => null,
        ];
    }

    /** Meldet einen Auftrag als fehlgeschlagen. */
    public function reportFailed(string $downloadId, string $title, string $message): void
    {
        $this->clientItems[$downloadId] = [
            'title' => $title, 'status' => 'failed',
            'size' => 0, 'left' => 0, 'path' => null, 'message' => $message,
        ];
    }

    /**
     * Meldet einen Auftrag, dessen Entpacken an der vollen Platte scheiterte,
     * mit dem Satz, den SABnzbd dafuer schreibt.
     */
    public function reportSpaceFailure(string $downloadId, string $title, int $size, string $path): void
    {
        $this->clientItems[$downloadId] = [
            'title' => $title, 'status' => 'failed',
            'size' => $size, 'left' => 0, 'path' => $path,
            'message' => 'Unpacking failed, write error or disk is full?',
        ];
    }

    /** @var list<string> Kennungen, fuer die ein neuer Anlauf («retry») verlangt wurde. */
    public array $retried = [];

    /** @return list<string> Suchanfragen, die beim Indexer ankamen */
    public function indexerQueries(): array
    {
        return $this->indexer->queries;
    }

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        $host = parse_url($url, PHP_URL_HOST) ?? '';
        $path = parse_url($url, PHP_URL_PATH) ?? '';

        $this->calls[] = $host . $path;

        // Die NZB-Datei selbst.
        if (str_ends_with($path, '.nzb')) {
            return new HttpResponse(
                200,
                '<?xml version="1.0"?><nzb xmlns="http://www.newzbin.com/DTD/2003/nzb"><file/></nzb>',
                'application/x-nzb'
            );
        }

        if ($host === 'sab.test') {
            return $this->sabnzbd($query);
        }

        return $this->indexer->get($url, $query, $headers);
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        $this->calls[] = 'POST ' . (parse_url($url, PHP_URL_HOST) ?? '');

        if ((string) ($query['mode'] ?? '') !== 'addfile') {
            return new HttpResponse(400, '{"status":false,"error":"unbekannter Modus"}', 'application/json');
        }

        $name = '';

        if (is_string($fields) && preg_match('/filename="([^"]+)"/', $fields, $m) === 1) {
            $name = $m[1];
        }

        $this->submitted[] = [
            'name'     => $name,
            'category' => (string) ($query['cat'] ?? ''),
            'priority' => (string) ($query['priority'] ?? ''),
        ];

        $id = 'SABnzbd_nzo_' . substr(md5($name), 0, 8);

        return new HttpResponse(
            200,
            (string) json_encode(['status' => true, 'nzo_ids' => [$id]]),
            'application/json'
        );
    }

    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        return new HttpResponse(405, '{}', 'application/json');
    }

    /** @return list<array<string, mixed>> */
    private function queueSlots(): array
    {
        $slots = [];

        foreach ($this->clientItems as $id => $entry) {
            if (!in_array($entry['status'], ['downloading', 'queued', 'paused'], true)) {
                continue;
            }

            $slots[] = [
                'nzo_id'   => $id,
                'filename' => $entry['title'],
                'mb'       => (string) round($entry['size'] / 1048576, 2),
                'mbleft'   => (string) round($entry['left'] / 1048576, 2),
                'status'   => ucfirst($entry['status']),
            ];
        }

        foreach ($this->submitted as $e) {
            $id = 'SABnzbd_nzo_' . substr(md5($e['name']), 0, 8);

            if (!isset($this->clientItems[$id])) {
                $slots[] = [
                    'nzo_id'   => $id,
                    'filename' => $e['name'],
                    'mb'       => '2200',
                    'mbleft'   => '0',
                    'status'   => 'Downloading',
                ];
            }
        }

        return $slots;
    }

    /** @return list<array<string, mixed>> */
    private function historySlots(): array
    {
        $slots = [];

        foreach ($this->clientItems as $id => $entry) {
            if (!in_array($entry['status'], ['completed', 'failed'], true)) {
                continue;
            }

            $slots[] = [
                'nzo_id'       => $id,
                'name'         => $entry['title'],
                'bytes'        => $entry['size'],
                'status'       => $entry['status'] === 'failed' ? 'Failed' : 'Completed',
                'storage'      => $entry['path'] ?? '',
                'fail_message' => $entry['message'] ?? '',
            ];
        }

        return $slots;
    }

    /** @param array<string, string|int|bool|null> $query */
    private function sabnzbd(array $query): HttpResponse
    {
        if ((string) ($query['mode'] ?? '') === 'retry') {
            $this->retried[] = (string) ($query['value'] ?? '');
        }

        $payload = match ((string) ($query['mode'] ?? '')) {
            'version' => ['version' => '4.3.2'],
            'queue'   => ['queue' => ['slots' => $this->queueSlots()]],
            'history' => ['history' => ['slots' => $this->historySlots()]],
            // SABnzbd legt fuer den neuen Anlauf einen neuen Auftrag an.
            'retry'   => ['status' => true, 'nzo_id' => 'SABnzbd_nzo_neu' . count($this->retried)],
            default   => ['status' => false, 'error' => 'unbekannter Modus'],
        };

        return new HttpResponse(200, (string) json_encode($payload), 'application/json');
    }
}
