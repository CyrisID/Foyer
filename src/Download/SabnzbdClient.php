<?php

declare(strict_types=1);

namespace App\Download;

use App\Indexer\ReleaseInfo;

/**
 * SABnzbd-Anbindung. Benutzt werden die Modi addfile, queue, history, version
 * und retry der SABnzbd-Schnittstelle.
 */
final class SabnzbdClient extends AbstractDownloadClient
{
    /**
     * SABnzbd kennt keine Dublettenerkennung wie NZBGet; die beiden letzten
     * Angaben bleiben deshalb ungenutzt. Sie stehen trotzdem in der Signatur,
     * damit beide Clients austauschbar bleiben.
     */
    public function add(
        ReleaseInfo $release,
        string $category,
        int $priority = 0,
        ?string $dupeKey = null,
        int $dupeScore = 0,
    ): string
    {
        [$nzb, $kennwort] = $this->nzbMitKennwort($release);

        // Ohne die Kennwortklammern: sonst steht das Kennwort spaeter im
        // Dateinamen im Regal.
        $filename = $this->safeFilename(Kennwort::ohneKennwort($release->title)) . '.nzb';
        $boundary = '----FoyerBoundary' . bin2hex(random_bytes(8));

        $body = "--$boundary\r\n"
            . "Content-Disposition: form-data; name=\"name\"; filename=\"$filename\"\r\n"
            . "Content-Type: application/x-nzb\r\n\r\n"
            . $nzb->body . "\r\n";

        // Das Kennwort, falls es eins gibt. SABnzbd nimmt es als eigenes Feld
        // entgegen und braucht dann keine Kennwortliste.
        if ($kennwort !== null) {
            $body .= "--$boundary\r\n"
                . "Content-Disposition: form-data; name=\"password\"\r\n\r\n"
                . $kennwort . "\r\n";
        }

        $body .= "--$boundary--\r\n";

        $response = $this->http->postForm(
            $this->url(),
            $this->baseParams('addfile') + ['cat' => $category, 'priority' => $priority],
            $body,
            ["Content-Type: multipart/form-data; boundary=$boundary"]
        );

        $data = $response->json();

        if (($data['status'] ?? false) !== true) {
            $error = $data['error'] ?? 'unbekannter Fehler';
            throw new \RuntimeException("SABnzbd lehnte das Release ab: $error");
        }

        $ids = $data['nzo_ids'] ?? [];

        if ($ids === []) {
            throw new \RuntimeException('SABnzbd lieferte keine Auftrags-ID zurueck.');
        }

        return (string) $ids[0];
    }

    public function items(string $category): array
    {
        $items = [];

        $queue = $this->http->get($this->url(), $this->baseParams('queue') + [
            'start' => 0, 'limit' => 200, 'category' => $category,
        ])->json();

        foreach ($queue['queue']['slots'] ?? [] as $slot) {
            $sizeMb     = (float) str_replace(',', '', (string) ($slot['mb'] ?? '0'));
            $leftMb     = (float) str_replace(',', '', (string) ($slot['mbleft'] ?? '0'));
            $sabStatus  = strtolower((string) ($slot['status'] ?? ''));

            $items[] = new DownloadItem(
                downloadId: (string) $slot['nzo_id'],
                title:      (string) $slot['filename'],
                size:       (int) round($sizeMb * 1048576),
                sizeLeft:   (int) round($leftMb * 1048576),
                status:     match ($sabStatus) {
                    'paused'                                   => 'paused',
                    'downloading', 'fetching', 'checking'      => 'downloading',
                    'queued', 'grabbing', 'propagating'        => 'queued',
                    default                                    => 'queued',
                },
            );
        }

        $history = $this->http->get($this->url(), $this->baseParams('history') + [
            'start' => 0, 'limit' => 100, 'category' => $category,
        ])->json();

        foreach ($history['history']['slots'] ?? [] as $slot) {
            $status  = self::ausgang(
                (string) ($slot['status'] ?? ''),
                (string) ($slot['fail_message'] ?? '')
            );

            $items[] = new DownloadItem(
                downloadId: (string) $slot['nzo_id'],
                title:      (string) $slot['name'],
                size:       (int) ($slot['bytes'] ?? 0),
                sizeLeft:   0,
                status:     $status,
                outputPath: ($slot['storage'] ?? '') ?: null,
                message:    in_array($status, ['failed', 'platzmangel'], true)
                    ? (string) ($slot['fail_message'] ?? '')
                    : null,
            );
        }

        return $items;
    }

    /**
     * Was ein Eintrag im Verlauf von SABnzbd bedeutet.
     *
     * Im Verlauf steht ein Auftrag schon, solange SABnzbd ihn noch
     * nachbearbeitet: «Queued», «QuickCheck», «Verifying», «Repairing»,
     * «Fetching», «Extracting», «Moving», «Running». Bis 0.8.12 galt alles
     * ausser «Failed» als fertig, und der Import griff mitten ins Entpacken:
     * keine Videodatei, nur Archive.
     *
     * Fertig ist nur «Completed». Ein «Failed» mit voller Platte ist kein
     * Fehler des Releases (siehe CheckDownloadsTask::entpackplatz).
     */
    private static function ausgang(string $status, string $meldung): string
    {
        return match (strtolower($status)) {
            'completed' => 'completed',
            'failed'    => preg_match(
                '/disk is full|write error|no space|not enough space|festplatte (?:ist )?voll|schreibfehler|nicht genügend speicher/iu',
                $meldung
            ) === 1 ? 'platzmangel' : 'failed',
            default     => 'downloading',
        };
    }

    public function nachbearbeiten(string $downloadId): ?string
    {
        // «retry» nimmt einen Auftrag aus dem Verlauf wieder auf: fehlende
        // Teile werden nachgeladen, dann wird entpackt. SABnzbd legt dafuer
        // einen neuen Auftrag an, mit eigener Kennung.
        $daten = $this->http->get($this->url(), $this->baseParams('retry') + ['value' => $downloadId])->json();

        if (($daten['status'] ?? false) !== true) {
            throw new \RuntimeException('SABnzbd lehnte den neuen Anlauf ab: ' . (string) ($daten['error'] ?? 'unbekannter Fehler'));
        }

        $neu = (string) ($daten['nzo_id'] ?? '');

        return $neu === '' ? null : $neu;
    }

    public function remove(string $downloadId, bool $deleteData): void
    {
        foreach (['queue', 'history'] as $mode) {
            $this->http->get($this->url(), $this->baseParams($mode) + [
                'name'      => 'delete',
                'value'     => $downloadId,
                'del_files' => $deleteData ? 1 : 0,
            ]);
        }
    }

    public function test(): string
    {
        $response = $this->http->get($this->url(), $this->baseParams('version'));
        $data     = $response->json();

        if (!isset($data['version'])) {
            throw new \RuntimeException('SABnzbd antwortete unerwartet. Stimmt der API-Schluessel?');
        }

        return 'SABnzbd ' . $data['version'];
    }

    /**
     * Laeuft ueberhaupt etwas?
     *
     * SABnzbd nennt seinen Zustand in der Warteschlangenauskunft: «Paused»
     * oder «Downloading», dazu die Rate und der freie Platz.
     *
     * @return array{pausiert: bool, grund: string|null, rate: int,
     *               offen_mb: int, platz_mb: int|null}
     */
    public function zustand(): array
    {
        $daten = $this->http->get($this->url(), $this->baseParams('queue'))->json();
        $queue = $daten['queue'] ?? [];

        $pausiert = ($queue['paused'] ?? false) === true
            || mb_strtolower((string) ($queue['status'] ?? '')) === 'paused';

        return [
            'pausiert' => $pausiert,
            'grund'    => $pausiert ? 'der Download ist angehalten' : null,
            // SABnzbd rechnet in Kilobyte je Sekunde.
            'rate'     => (int) round(((float) ($queue['kbpersec'] ?? 0)) * 1024),
            'offen_mb' => (int) round((float) ($queue['mbleft'] ?? 0)),
            'platz_mb' => isset($queue['diskspace1'])
                ? (int) round(((float) $queue['diskspace1']) * 1024)
                : null,
        ];
    }

    public function auftragFortsetzen(string $downloadId): void
    {
        $this->http->get($this->url(), $this->baseParams('queue') + [
            'name'  => 'resume',
            'value' => $downloadId,
        ]);
    }

    public function fortsetzen(): void
    {
        $this->http->get($this->url(), $this->baseParams('resume'));
    }

    /**
     * Die Newsserver, wie SABnzbd sie fuehrt.
     *
     * `get_config` gibt die gesamte Konfiguration heraus; unter `servers`
     * steht je Server ein `ssl`-Schalter. Gelesen werden nur Name, Port und
     * dieser Schalter — die Antwort enthaelt auch Kennwoerter, und die haben
     * in Foyer nichts verloren.
     *
     * @return list<array{name: string, stufe: string, hinweis: string}>
     */
    public function verbindungen(): array
    {
        $antwort = $this->http->get($this->url(), $this->baseParams('get_config'));
        $daten   = $antwort->json();
        $zeilen  = [];

        foreach ($daten['config']['servers'] ?? [] as $server) {
            if ((int) ($server['enable'] ?? 1) === 0) {
                continue;
            }

            $sicher = (int) ($server['ssl'] ?? 0) === 1;
            $host   = (string) ($server['host'] ?? 'Newsserver');
            $port   = (string) ($server['port'] ?? '');

            $zeilen[] = [
                'name'    => sprintf('Newsserver %s%s', $host, $port === '' ? '' : ":$port"),
                'stufe'   => $sicher ? 'ok' : 'warn',
                'hinweis' => $sicher
                    ? 'verschlüsselt (TLS)'
                    : 'unverschlüsselt — in SABnzbd unter Servers «SSL» einschalten '
                      . 'und den Port auf 563 stellen',
            ];
        }

        return $zeilen;
    }

    /** @return array<string, string|int> */
    private function baseParams(string $mode): array
    {
        return ['mode' => $mode, 'output' => 'json', 'apikey' => $this->settings['api_key']];
    }

    private function url(): string
    {
        return $this->adresse('/api', 8080);
    }

    private function safeFilename(string $title): string
    {
        return preg_replace('/[^A-Za-z0-9._-]/', '.', $title) ?? 'release';
    }
}
