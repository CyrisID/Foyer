<?php

declare(strict_types=1);

namespace App\Download;

use App\Indexer\ReleaseInfo;

/**
 * NZBGet spricht JSON-RPC statt REST. Methodennamen und die Reihenfolge der
 * Parameter von "append" sind die der NZBGet-Schnittstelle (siehe deren
 * Beschreibung der RPC-Methoden).
 */
final class NzbgetClient extends AbstractDownloadClient
{
    /**
     * Die Zustaende der Warteschlange. Alles ab PP_QUEUED ist Nachbearbeitung:
     * der Download laeuft fuer Foyer noch, fertig ist er erst im Verlauf.
     */
    private const STATUS_MAP = [
        'QUEUED'     => 'queued',
        'PAUSED'     => 'paused',
        'DOWNLOADING'=> 'downloading',
        'FETCHING'   => 'downloading',
        'PP_QUEUED'  => 'downloading',
        'LOADING_PARS'   => 'downloading',
        'VERIFYING_SOURCES' => 'downloading',
        'REPAIRING'  => 'downloading',
        'VERIFYING_REPAIRED' => 'downloading',
        'RENAMING'   => 'downloading',
        'UNPACKING'  => 'downloading',
        'MOVING'     => 'downloading',
        'EXECUTING_SCRIPT' => 'downloading',
        'PP_FINISHED' => 'downloading',
    ];

    public function add(
        ReleaseInfo $release,
        string $category,
        int $priority = 0,
        ?string $dupeKey = null,
        int $dupeScore = 0,
    ): string {
        [$nzb, $kennwort] = $this->nzbMitKennwort($release);

        // Das Kennwort, falls es eins gibt.
        //
        // NZBGet nimmt es als Nachbearbeitungsparameter entgegen und braucht
        // dann keine Kennwortliste und keinen Eingriff von Hand. Der Name der
        // NZB bleibt dabei, wie er ist: in seinen Klammern steht das Kennwort
        // oft, und ein Umbenennen wuerde sie zerstoeren.
        $parameter = [['*unpack:', 'yes']];

        if ($kennwort !== null) {
            $parameter[] = ['*unpack:password', $kennwort];
        }

        // append(NZBFilename, Content, Category, Priority, AddToTop, AddPaused,
        //        DupeKey, DupeScore, DupeMode, PPParameters)
        $id = $this->call('append', [
            // Ohne die Klammern: sonst steht das Kennwort spaeter im
            // Dateinamen im Regal.
            Kennwort::ohneKennwort($release->title) . '.nzb',
            base64_encode($nzb->body),
            $category,
            $priority,
            false,
            false,
            // Dublettenschluessel und -wertung waren bisher leer und null.
            // Damit war NZBGets Dublettenerkennung wirkungslos: es konnte
            // dieselbe Folge zweimal laden, und eine bessere Fassung verdraengte
            // die laufende schlechtere nicht. Foyer kennt beides ohnehin.
            $dupeKey ?? '',
            $dupeScore,
            'SCORE',
            $parameter,
        ]);

        if (!is_int($id) || $id <= 0) {
            throw new \RuntimeException('NZBGet hat das Release nicht angenommen.');
        }

        return (string) $id;
    }

    public function items(string $category): array
    {
        $items = [];

        foreach ($this->call('listgroups', [0]) ?: [] as $group) {
            if ($category !== '' && ($group['Category'] ?? '') !== $category) {
                continue;
            }

            $totalMb = (int) ($group['FileSizeMB'] ?? 0);
            $leftMb  = (int) ($group['RemainingSizeMB'] ?? 0);
            $status  = strtoupper((string) ($group['Status'] ?? 'QUEUED'));

            $items[] = new DownloadItem(
                downloadId: (string) $group['NZBID'],
                title:      (string) $group['NZBName'],
                size:       $totalMb * 1048576,
                sizeLeft:   $leftMb * 1048576,
                status:     self::STATUS_MAP[$status] ?? 'queued',
            );
        }

        foreach ($this->call('history', [false]) ?: [] as $entry) {
            if ($category !== '' && ($entry['Category'] ?? '') !== $category) {
                continue;
            }

            $status = (string) ($entry['Status'] ?? '');

            $items[] = new DownloadItem(
                downloadId: (string) $entry['NZBID'],
                title:      (string) $entry['Name'],
                size:       ((int) ($entry['FileSizeMB'] ?? 0)) * 1048576,
                sizeLeft:   0,
                status:     self::ausgang($status),
                // Hat ein Nachbearbeitungsskript die Dateien verschoben, steht
                // der neue Ort in FinalDir. DestDir ist dann leer, und der
                // Import hielt den Download fuer verschwunden.
                outputPath: ($entry['FinalDir'] ?? '') ?: (($entry['DestDir'] ?? '') ?: null),
                message:    self::ausgang($status) === 'completed' ? null : self::klartext($status),
            );
        }

        return $items;
    }

    /**
     * Was ein Status aus dem NZBGet-Verlauf bedeutet.
     *
     *   SUCCESS/*        fertig.
     *   WARNING/SCRIPT   fertig; ein Nachbearbeitungsskript meldete einen
     *                    Fehler, die Dateien sind trotzdem da.
     *   WARNING/SPACE    das Entpacken scheiterte am Platz. Nicht der Fehler
     *                    des Releases: sobald Platz ist, stoesst Foyer das
     *                    Entpacken neu an (CheckDownloadsTask::entpackplatz).
     *   WARNING/*        sonst nicht brauchbar: das Kennwort fehlte, die
     *                    Daten sind beschaedigt und wurden nicht repariert,
     *                    Artikel fehlten ohne Reparaturdaten. Bis 0.8.12 galt
     *                    jedes WARNING als fertig; der Import fand dann nur
     *                    Archive oder eine beschaedigte Datei und hing.
     *   FAILURE/*        kaputt.
     *   DELETED/*        NICHT der Fehler des Releases. Entweder hat jemand
     *                    es in NZBGet von Hand geloescht, oder NZBGet hat es
     *                    als Dublette verworfen, weil eine bessere Fassung da
     *                    ist. Es zu sperren waere geradezu verkehrt herum.
     */
    private static function ausgang(string $status): string
    {
        return match (true) {
            str_starts_with($status, 'SUCCESS'), $status === 'WARNING/SCRIPT' => 'completed',
            $status === 'WARNING/SPACE'         => 'platzmangel',
            str_starts_with($status, 'DELETED') => 'deleted',
            default => 'failed',
        };
    }

    /** Die Statuskuerzel von NZBGet in einem Satz, den man lesen kann. */
    private static function klartext(string $status): string
    {
        return match ($status) {
            'FAILURE/PAR'       => 'Die Reparatur ist gescheitert.',
            'FAILURE/UNPACK'    => 'Das Entpacken ist gescheitert.',
            'FAILURE/MOVE'      => 'Die Dateien liessen sich nicht verschieben.',
            'FAILURE/BAD'       => 'Die Nachbearbeitung hat es als unbrauchbar eingestuft.',
            'FAILURE/HEALTH'    => 'Zu viele Artikel fehlten beim Anbieter.',
            'FAILURE/SCAN'      => 'Die NZB-Datei war fehlerhaft.',
            'FAILURE/FETCH'     => 'Die NZB-Datei liess sich nicht abrufen.',
            'DELETED/MANUAL'    => 'In NZBGet von Hand entfernt.',
            'DELETED/DUPE',
            'DELETED/GOOD',
            'DELETED/COPY'      => 'Von NZBGet als Dublette verworfen.',
            'WARNING/SPACE'     => 'Das Entpacken scheiterte am Platz auf der Platte.',
            'WARNING/PASSWORD'  => 'Das Entpacken scheiterte: das Kennwort fehlte oder war falsch.',
            'WARNING/REPAIRABLE'=> 'Beschädigt und nicht repariert (in NZBGet ist «ParRepair» aus).',
            'WARNING/DAMAGED'   => 'Beschädigt und nicht geprüft (in NZBGet steht «ParCheck» auf manuell).',
            'WARNING/HEALTH'    => 'Artikel fehlten, und ohne Reparaturdaten ist die Datei beschädigt.',
            'WARNING/SKIPPED'   => 'Die abgerufene Datei war keine NZB-Datei.',
            default             => $status,
        };
    }

    public function nachbearbeiten(string $downloadId): ?string
    {
        // editqueue(Command, Offset, EditText, IDs): «HistoryProcess» schickt
        // den Auftrag aus dem Verlauf noch einmal durch die Nachbearbeitung,
        // unter derselben Kennung.
        $this->call('editqueue', ['HistoryProcess', 0, '', [(int) $downloadId]]);

        return null;
    }

    public function remove(string $downloadId, bool $deleteData): void
    {
        $command = $deleteData ? 'HistoryFinalDelete' : 'HistoryDelete';

        // editqueue(Command, Offset, EditText, IDs)
        $this->call('editqueue', ['GroupFinalDelete', 0, '', [(int) $downloadId]]);
        $this->call('editqueue', [$command, 0, '', [(int) $downloadId]]);
    }

    public function test(): string
    {
        $version = $this->call('version');

        if (!is_string($version) || $version === '') {
            throw new \RuntimeException('NZBGet antwortete unerwartet. Stimmen Benutzer und Kennwort?');
        }

        return "NZBGet $version";
    }

    /**
     * Laeuft ueberhaupt etwas?
     *
     * NZBGet kennt mehrere Bremsen, und sie fuehlen sich alle gleich an: die
     * Warteschlange steht und nichts bewegt sich.
     *
     *   DownloadPaused  jemand hat angehalten — oder eine Regel hat es getan
     *   PostPaused      die Nachbearbeitung steht
     *   QuotaReached    das eingestellte Monatskontingent ist aufgebraucht
     *   FreeDiskSpace   auf der Platte ist kein Raum mehr
     *
     * Besonders tueckisch ist die Einstellung «ParPauseQueue»: waehrend einer
     * Reparatur haelt NZBGet die ganze Warteschlange an. Haengt eine Reparatur
     * — etwa weil ein Release unvollstaendig ist und nie zu retten war —,
     * warten alle anderen Downloads mit, ohne dass irgendwo ein Fehler steht.
     *
     * @return array{pausiert: bool, grund: string|null, rate: int,
     *               offen_mb: int, platz_mb: int|null}
     */
    public function zustand(): array
    {
        $status = $this->call('status');

        if (!is_array($status)) {
            return ['pausiert' => false, 'grund' => null, 'rate' => 0, 'offen_mb' => 0, 'platz_mb' => null];
        }

        $grund = match (true) {
            (bool) ($status['QuotaReached'] ?? false)  => 'das Kontingent ist aufgebraucht',
            (bool) ($status['DownloadPaused'] ?? false) => 'der Download ist angehalten',
            (bool) ($status['PostPaused'] ?? false)     => 'die Nachbearbeitung ist angehalten',
            default => null,
        };

        return [
            'pausiert' => $grund !== null,
            'grund'    => $grund,
            'rate'     => (int) ($status['DownloadRate'] ?? 0),
            'offen_mb' => (int) ($status['RemainingSizeMB'] ?? 0),
            'platz_mb' => isset($status['FreeDiskSpaceMB']) ? (int) $status['FreeDiskSpaceMB'] : null,
        ];
    }

    public function auftragFortsetzen(string $downloadId): void
    {
        // editqueue(Command, Offset, EditText, IDs)
        //
        // «GroupResume» gilt genau diesem einen Auftrag. Der globale
        // «resumedownload» wuerde ihn nicht anfassen: er ist nicht angehalten,
        // weil der Client steht, sondern fuer sich.
        $this->call('editqueue', ['GroupResume', 0, '', [(int) $downloadId]]);
    }

    public function fortsetzen(): void
    {
        // Beides: der Download und die Nachbearbeitung koennen getrennt
        // angehalten sein, und eines allein anzuwerfen hilft dann nicht.
        $this->call('resumedownload');
        $this->call('resumepost');
    }

    /**
     * Die Newsserver, wie NZBGet sie fuehrt — und ob es verschluesselt zu
     * ihnen spricht.
     *
     * NZBGet gibt seine gesamte Konfiguration ueber `config` heraus, als Liste
     * von Name-Wert-Paaren: `Server1.Host`, `Server1.Encryption`, und so fort.
     * Interessant sind hier nur die Verschluesselung je Server und ob die
     * eigene Steuerung verschluesselt erreichbar ist.
     *
     * Ein Kennwort steht in dieser Antwort ebenfalls («Server1.Password»);
     * uebernommen wird davon nichts, gelesen werden nur die drei Felder.
     *
     * @return list<array{name: string, stufe: string, hinweis: string}>
     */
    public function verbindungen(): array
    {
        $roh = $this->call('config');

        if (!is_array($roh)) {
            return [];
        }

        $werte = [];

        foreach ($roh as $paar) {
            if (is_array($paar) && isset($paar['Name'])) {
                $werte[(string) $paar['Name']] = (string) ($paar['Value'] ?? '');
            }
        }

        $zeilen = [];

        for ($i = 1; $i <= 20; $i++) {
            $host = $werte["Server$i.Host"] ?? '';

            if ($host === '') {
                continue;
            }

            // NZBGet schaltet Server einzeln ab; ein stillgelegter sagt nichts
            // ueber die Sicherheit der laufenden aus.
            if (mb_strtolower($werte["Server$i.Active"] ?? 'yes') === 'no') {
                continue;
            }

            $verschluesselt = mb_strtolower($werte["Server$i.Encryption"] ?? '') === 'yes';
            $port           = $werte["Server$i.Port"] ?? '';

            $zeilen[] = [
                'name'    => sprintf('Newsserver %s%s', $host, $port === '' ? '' : ":$port"),
                'stufe'   => $verschluesselt ? 'ok' : 'warn',
                'hinweis' => $verschluesselt
                    ? 'verschlüsselt (TLS)'
                    : 'unverschlüsselt — in NZBGet unter NEWS-SERVERS «Encryption» auf yes '
                      . 'und den Port auf 563 stellen',
            ];
        }

        // Und die eigene Steuerung: darueber laeuft Foyers Zugriff.
        //
        // Laeuft NZBGet auf demselben Rechner, ist das ein Hinweis und kein
        // offener Punkt — die Verbindung verlaesst die Maschine nicht. Sonst
        // gehen hier Zugangsdaten ueber das Netz.
        $sicher = mb_strtolower($werte['SecureControl'] ?? '') === 'yes';
        $host   = (string) ($this->settings['host'] ?? '');
        $lokal  = $host === '127.0.0.1' || $host === '::1' || mb_strtolower($host) === 'localhost';

        $zeilen[] = [
            'name'    => 'Steuerung von NZBGet',
            'stufe'   => $sicher ? 'ok' : ($lokal ? 'hinweis' : 'warn'),
            'hinweis' => match (true) {
                $sicher => 'verschlüsselt erreichbar',
                $lokal  => 'unverschlüsselt, aber nur auf diesem Rechner erreichbar — '
                           . 'die Verbindung verlässt die Maschine nicht',
                default => 'unverschlüsselt und über das Netz: hier gehen Benutzer und '
                           . 'Kennwort im Klartext mit. In NZBGet unter SECURITY '
                           . '«SecureControl» einschalten',
            },
        ];

        return $zeilen;
    }

    /** @param list<mixed> $params */
    private function call(string $method, array $params = []): mixed
    {
        $response = $this->http->postJson(
            $this->url(),
            ['method' => $method, 'params' => $params, 'id' => 1, 'jsonrpc' => '2.0'],
            // NZBGet laesst sich auch ohne Anmeldung betreiben; dann stehen
            // die beiden Felder gar nicht in den Einstellungen. Ohne die
            // Vorgabe warf jede einzelne Abfrage zwei PHP-Warnungen.
            ['Authorization: Basic ' . base64_encode(
                ($this->settings['username'] ?? '') . ':' . ($this->settings['password'] ?? '')
            )]
        );

        if ($response->status === 401) {
            throw new \RuntimeException('NZBGet hat die Anmeldung abgelehnt.');
        }

        if (!$response->isSuccess()) {
            throw new \RuntimeException("NZBGet antwortete mit HTTP {$response->status}.");
        }

        $data = $response->json();

        if (isset($data['error'])) {
            $message = $data['error']['message'] ?? 'unbekannter Fehler';
            throw new \RuntimeException("NZBGet meldet: $message");
        }

        return $data['result'] ?? null;
    }

    private function url(): string
    {
        return $this->adresse('/jsonrpc', 6789);
    }
}
