<?php

declare(strict_types=1);

namespace App\Diagnose;

use App\Core\HttpClientInterface;

/**
 * Prueft einen Download-Client in Stufen.
 *
 * Die letzte Stufe ist die wichtigste und fehlt in vergleichbaren Programmen
 * meist: Foyer fragt den Client nach seinem Ablageordner und sieht nach, ob es
 * diesen Ordner selbst erreichen kann. Kann es das nicht, laeuft spaeter alles
 * scheinbar richtig, nur importiert wird nie. Das ist der haeufigste Grund,
 * warum eine frische Einrichtung nicht funktioniert, und von aussen der am
 * schwersten zu erkennende.
 */
final class ClientDiagnose
{
    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    /** @param array<string, mixed> $einstellungen */
    public function pruefe(string $art, array $einstellungen): Befund
    {
        return $art === 'nzbget'
            ? $this->nzbget($einstellungen)
            : $this->sabnzbd($einstellungen);
    }

    // --- SABnzbd ------------------------------------------------------------

    /** @param array<string, mixed> $e */
    private function sabnzbd(array $e): Befund
    {
        $mitschrift = new MitschreibenderHttpClient($this->http);
        $schluessel = (string) ($e['api_key'] ?? '');
        $mitschrift->verbirg($schluessel);

        $basis  = $this->basisAdresse($e);
        $stufen = [];
        $gefunden = [];

        if ($basis === null) {
            return new Befund([Stufe::fehler('Adresse', 'Es ist kein Server eingetragen.')], []);
        }

        $stufen[] = Stufe::ok('Adresse', $basis);

        // --- 1  Antwortet dort SABnzbd? -----------------------------------
        try {
            $antwort = $mitschrift->get($basis . '/api', ['mode' => 'version', 'output' => 'json']);
        } catch (\Throwable $fehler) {
            $stufen[] = Stufe::fehler(
                'Erreichbarkeit',
                $fehler->getMessage(),
                $this->ratZurErreichbarkeit($fehler->getMessage(), $basis)
            );

            return new Befund($stufen, $mitschrift->aufrufe());
        }

        $version = $antwort->json()['version'] ?? null;

        if ($version === null) {
            $stufen[] = Stufe::fehler(
                'Erreichbarkeit',
                "Unter $basis/api antwortet kein SABnzbd (HTTP {$antwort->status}).",
                'Prüfe Server und Port. Steht SABnzbd hinter einem Unterpfad, gehört der ins Feld Unterverzeichnis.'
            );

            return new Befund($stufen, $mitschrift->aufrufe());
        }

        $stufen[] = Stufe::ok('Erreichbarkeit', "SABnzbd $version",
            $mitschrift->letzterAufruf()?->dauerMs ?? 0);

        // --- 2  Wird der Schlüssel angenommen? ---------------------------
        if (trim($schluessel) === '') {
            $stufen[] = Stufe::fehler(
                'Schlüssel',
                'Es ist kein API-Schlüssel eingetragen.',
                'In SABnzbd unter Einstellungen, Allgemein. Nimm den vollen Schlüssel, nicht den nur lesenden.'
            );

            return new Befund($stufen, $mitschrift->aufrufe());
        }

        try {
            $antwort = $mitschrift->get($basis . '/api', [
                'mode' => 'queue', 'output' => 'json', 'apikey' => $schluessel,
            ]);
        } catch (\Throwable $fehler) {
            $stufen[] = Stufe::fehler('Schlüssel', $fehler->getMessage());

            return new Befund($stufen, $mitschrift->aufrufe());
        }

        $daten = $antwort->json();

        if (isset($daten['error'])) {
            $stufen[] = Stufe::fehler(
                'Schlüssel',
                'SABnzbd meldet: ' . (string) $daten['error'],
                str_contains(strtolower((string) $daten['error']), 'key')
                    ? 'Der Schlüssel stimmt nicht. Achte darauf, den vollen und nicht den nur lesenden zu nehmen.'
                    : ''
            );

            return new Befund($stufen, $mitschrift->aufrufe());
        }

        $warteschlange = $daten['queue'] ?? null;

        if ($warteschlange === null) {
            $stufen[] = Stufe::fehler(
                'Schlüssel',
                'Die Antwort enthält keine Warteschlange.',
                'Meist wurde der nur lesende Schlüssel eingetragen.'
            );

            return new Befund($stufen, $mitschrift->aufrufe());
        }

        $stufen[] = Stufe::ok('Schlüssel', sprintf(
            'wird angenommen, %d Aufträge in der Warteschlange',
            count($warteschlange['slots'] ?? [])
        ));

        // --- 3  Ist SABnzbd angehalten? -----------------------------------
        if (($warteschlange['paused'] ?? false) === true) {
            $stufen[] = Stufe::hinweis(
                'Betriebszustand',
                'SABnzbd ist angehalten.',
                'Foyer kann Aufträge übergeben, sie werden aber nicht abgearbeitet, solange die Pause läuft.'
            );
        } else {
            $stufen[] = Stufe::ok('Betriebszustand', 'läuft');
        }

        // --- 4  Gibt es die eingestellten Kategorien? --------------------
        try {
            $antwort = $mitschrift->get($basis . '/api', [
                'mode' => 'get_cats', 'output' => 'json', 'apikey' => $schluessel,
            ]);

            $kategorien = array_map('strval', $antwort->json()['categories'] ?? []);
            $gefunden['kategorien'] = $kategorien;

            $fehlend = [];

            foreach (['movie_category' => 'Filme', 'series_category' => 'Serien'] as $feld => $bezeichnung) {
                $wunsch = trim((string) ($e[$feld] ?? ''));

                if ($wunsch !== '' && !in_array($wunsch, $kategorien, true)) {
                    $fehlend[] = "$bezeichnung: «{$wunsch}»";
                }
            }

            if ($fehlend !== []) {
                $stufen[] = Stufe::hinweis(
                    'Kategorien',
                    'Diese Kategorien kennt SABnzbd nicht: ' . implode(', ', $fehlend),
                    'Vorhanden sind: ' . implode(', ', $kategorien)
                    . '. Lege sie in SABnzbd an oder trage hier vorhandene ein. '
                    . 'Ohne passende Kategorie landet alles im Standardordner.'
                );
            } else {
                $stufen[] = Stufe::ok('Kategorien', implode(', ', array_slice($kategorien, 0, 6)));
            }
        } catch (\Throwable $fehler) {
            $stufen[] = Stufe::hinweis('Kategorien', $fehler->getMessage());
        }

        // --- 5  Sieht Foyer den Ablageordner? ----------------------------
        try {
            $antwort = $mitschrift->get($basis . '/api', [
                'mode' => 'get_config', 'output' => 'json', 'apikey' => $schluessel,
                'section' => 'misc', 'keyword' => 'complete_dir',
            ]);

            $ordner = (string) ($antwort->json()['config']['misc']['complete_dir'] ?? '');
            $gefunden['ablageordner'] = $ordner;

            $stufen[] = $this->pruefeOrdner($ordner, 'SABnzbd');
        } catch (\Throwable $fehler) {
            $stufen[] = Stufe::hinweis('Ablageordner', $fehler->getMessage());
        }

        return new Befund($stufen, $mitschrift->aufrufe(), $gefunden);
    }

    // --- NZBGet -------------------------------------------------------------

    /** @param array<string, mixed> $e */
    private function nzbget(array $e): Befund
    {
        $mitschrift = new MitschreibenderHttpClient($this->http);
        $kennwort   = (string) ($e['password'] ?? '');
        $mitschrift->verbirg($kennwort);

        $basis  = $this->basisAdresse($e, 6789);
        $stufen = [];
        $gefunden = [];

        if ($basis === null) {
            return new Befund([Stufe::fehler('Adresse', 'Es ist kein Server eingetragen.')], []);
        }

        // NZBGet nimmt die Zugangsdaten im Adressteil entgegen.
        $benutzer = (string) ($e['username'] ?? 'nzbget');
        $zugang   = rawurlencode($benutzer) . ':' . rawurlencode($kennwort);
        $rpc      = preg_replace('#^(https?://)#i', '$1' . $zugang . '@', $basis) . '/jsonrpc';

        $mitschrift->verbirg($zugang);
        $stufen[] = Stufe::ok('Adresse', $basis);

        try {
            $antwort = $mitschrift->postJson($rpc, ['method' => 'version', 'params' => [], 'id' => 1]);
        } catch (\Throwable $fehler) {
            $stufen[] = Stufe::fehler(
                'Erreichbarkeit',
                $fehler->getMessage(),
                $this->ratZurErreichbarkeit($fehler->getMessage(), $basis)
            );

            return new Befund($stufen, $mitschrift->aufrufe());
        }

        if ($antwort->status === 401) {
            $stufen[] = Stufe::fehler(
                'Zugangsdaten',
                'NZBGet lehnt Benutzer oder Kennwort ab (HTTP 401).',
                'In NZBGet unter Settings, Security: ControlUsername und ControlPassword.'
            );

            return new Befund($stufen, $mitschrift->aufrufe());
        }

        $version = $antwort->json()['result'] ?? null;

        if ($version === null) {
            $stufen[] = Stufe::fehler(
                "Erreichbarkeit",
                "Unter $basis/jsonrpc antwortet kein NZBGet (HTTP {$antwort->status}).",
                'Prüfe Server und Port. NZBGet lauscht üblicherweise auf 6789.'
            );

            return new Befund($stufen, $mitschrift->aufrufe());
        }

        $stufen[] = Stufe::ok('Erreichbarkeit', "NZBGet $version",
            $mitschrift->letzterAufruf()?->dauerMs ?? 0);
        $stufen[] = Stufe::ok('Zugangsdaten', 'werden angenommen');

        // --- Betriebszustand und Ablageordner ----------------------------
        try {
            $antwort = $mitschrift->postJson($rpc, ['method' => 'status', 'params' => [], 'id' => 2]);
            $status  = $antwort->json()['result'] ?? [];

            if (($status['DownloadPaused'] ?? false) === true) {
                $stufen[] = Stufe::hinweis(
                    'Betriebszustand',
                    'NZBGet ist angehalten.',
                    'Übergebene Aufträge bleiben liegen, solange die Pause läuft.'
                );
            } else {
                $stufen[] = Stufe::ok('Betriebszustand', 'läuft');
            }
        } catch (\Throwable $fehler) {
            $stufen[] = Stufe::hinweis('Betriebszustand', $fehler->getMessage());
        }

        try {
            $antwort = $mitschrift->postJson($rpc, ['method' => 'config', 'params' => [], 'id' => 3]);
            $ordner  = '';

            foreach ($antwort->json()['result'] ?? [] as $eintrag) {
                if (strcasecmp((string) ($eintrag['Name'] ?? ''), 'DestDir') === 0) {
                    $ordner = (string) $eintrag['Value'];
                    break;
                }
            }

            $gefunden['ablageordner'] = $ordner;
            $stufen[] = $this->pruefeOrdner($ordner, 'NZBGet');
        } catch (\Throwable $fehler) {
            $stufen[] = Stufe::hinweis('Ablageordner', $fehler->getMessage());
        }

        return new Befund($stufen, $mitschrift->aufrufe(), $gefunden);
    }

    // --- Gemeinsames --------------------------------------------------------

    /**
     * Die Stufe, an der die meisten Einrichtungen scheitern, ohne dass es
     * jemand merkt.
     */
    private function pruefeOrdner(string $ordner, string $programm): Stufe
    {
        if (trim($ordner) === '') {
            return Stufe::hinweis(
                'Ablageordner',
                "$programm hat keinen Ablageordner gemeldet.",
                'Ohne ihn kann Foyer nicht prüfen, ob es die fertigen Dateien erreicht.'
            );
        }

        if (!is_dir($ordner)) {
            return Stufe::fehler(
                'Ablageordner',
                "$programm legt fertige Downloads in «{$ordner}» ab. Diesen Ordner sieht Foyer nicht.",
                'Das ist der häufigste Grund, warum später nichts importiert wird: es sieht alles '
                . 'richtig aus, nur die Datei findet sich nie. Läuft ' . $programm . ' auf einem '
                . 'anderen Rechner oder in einem Container, muss derselbe Ordner auch von hier aus '
                . 'unter einem Pfad erreichbar sein.'
            );
        }

        if (!is_readable($ordner)) {
            return Stufe::fehler(
                'Ablageordner',
                "Der Ordner «{$ordner}» ist vorhanden, aber nicht lesbar.",
                'Der Anwendungspool des Webservers und der Benutzer des Hintergrunddienstes '
                . 'brauchen dort Leserecht.'
            );
        }

        // Zum Verschieben muss Foyer auch löschen dürfen.
        if (!is_writable($ordner)) {
            return Stufe::hinweis(
                'Ablageordner',
                "«{$ordner}» ist lesbar, aber nicht beschreibbar.",
                'Zum Verschieben muss Foyer die Quelldatei löschen dürfen. Ohne Schreibrecht bleibt '
                . 'nach jedem Import eine Kopie liegen.'
            );
        }

        return Stufe::ok('Ablageordner', $ordner);
    }

    /** @param array<string, mixed> $e */
    private function basisAdresse(array $e, int $standardPort = 8080): ?string
    {
        $host = trim((string) ($e['host'] ?? ''));

        if ($host === '') {
            return null;
        }

        // Wer die volle Adresse einträgt, soll nicht bestraft werden.
        $host = (string) preg_replace('#^https?://#i', '', $host);
        $host = rtrim($host, '/');

        $port    = (int) ($e['port'] ?? $standardPort) ?: $standardPort;
        $schema  = ($e['use_ssl'] ?? false) ? 'https' : 'http';
        $unter   = trim((string) ($e['url_base'] ?? ''), '/');

        return sprintf('%s://%s:%d%s', $schema, $host, $port, $unter === '' ? '' : "/$unter");
    }

    private function ratZurErreichbarkeit(string $meldung, string $adresse): string
    {
        $host = (string) parse_url($adresse, PHP_URL_HOST);

        return match (true) {
            str_contains($meldung, 'resolve host')
                => "Der Name $host lässt sich nicht auflösen. Läuft das Programm auf demselben Rechner, "
                   . 'trage 127.0.0.1 ein.',
            str_contains($meldung, 'Connection refused')
                => 'Der Rechner antwortet, auf diesem Port lauscht aber nichts. Prüfe den Port und ob '
                   . 'das Programm überhaupt läuft.',
            str_contains($meldung, 'timed out') || str_contains($meldung, 'Timeout')
                => 'Keine Antwort innerhalb der Wartezeit. Meist eine Firewall dazwischen.',
            \App\Core\TlsProbe::istZertifikatsfehler($meldung)
                => \App\Core\TlsProbe::rat(),
            default => 'Prüfe Server, Port und ob das Programm läuft.',
        };
    }
}
