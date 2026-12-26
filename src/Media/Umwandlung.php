<?php

declare(strict_types=1);

namespace App\Media;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpClient;
use App\Core\Logger;
use App\Plex\PlexNotifier;

/**
 * Dateien mit Dolby Vision 5 nach HDR10 umwandeln.
 *
 * Profil 5 hat keine HDR10-Grundschicht; das Bild liegt im IPT-Farbraum, und
 * ein Fernseher ohne Dolby-Vision-Decoder zeigt es Gruen-Violett. Ein Remux
 * hilft nicht, es muss neu kodiert werden: libplacebo wendet die RPU an und
 * rechnet nach BT.2020/PQ, NVENC oder x265 kodiert. Die Einstellungen stammen
 * aus einem Skript, das sich zuvor bewaehrt hat.
 *
 * Der Ablauf hat zwei Teile. Die Aufgabe ConvertVideos merkt Dateien vor,
 * prueft ffmpeg und startet den Laeufer bin/umwandeln.php. Der laeuft neben
 * dem Worker, weil eine Umwandlung Stunden dauert und der Worker seine
 * Auftraege nacheinander abarbeitet: RSS, Downloads und Importe stuenden so
 * lange still. Eine Sperrdatei sorgt dafuer, dass nur ein Laeufer rechnet.
 *
 * Gerechnet wird in einen Arbeitsordner ausserhalb der Bibliothek, damit Plex
 * keine halbe Datei sieht. Danach legt Foyer das Original beiseite und das
 * Ergebnis an seinen Platz. Die Einstufung der Datei (Quelle, Aufloesung)
 * bleibt dabei stehen; die Aufwertung vergleicht genau die und holt die
 * Dolby-Vision-Fassung deshalb nicht zurueck. Das Original bleibt dreissig
 * Tage liegen und wird dann geloescht.
 *
 * Durch dieselbe Reihe laufen Auftraege der Art «spuren»: sie entfernen
 * ueberzaehlige Ton- und Untertitelspuren, ohne etwas neu zu kodieren
 * (siehe Spurenwahl). Ist beides eingeschaltet, raeumt die Umwandlung beim
 * Umrechnen gleich mit auf.
 */
final class Umwandlung
{
    public const AUFBEWAHREN_TAGE = 30;

    /**
     * Die Einstellung, die alles einschaltet. Ab Werk aus: umzuwandeln lohnt
     * nur, wenn der Fernseher kein Dolby Vision kann, und das weiss Foyer
     * nicht. Bestehende Installationen mit Auftraegen schaltet Migration 046 ein.
     */
    public const SCHALTER = 'umwandlung_aktiv';

    /**
     * Ueberzaehlige Ton- und Untertitelspuren entfernen (siehe Spurenwahl).
     * Ab Werk aus; dieselbe Reihe, derselbe Laeufer, Auftraege der Art
     * «spuren». Kopiert wird nur, nichts neu kodiert.
     */
    public const SPUREN_SCHALTER = 'spuren_aufraeumen';

    /**
     * So viele GB bleiben beim Aufraeumen frei, fuer Downloads und das
     * Entpacken. Die Originale liegen dreissig Tage; ohne diese Reserve fuellte
     * die erste Durchsicht der Bibliothek die Platte bis auf den letzten Film.
     * Aenderbar ueber die Einstellung «umwandlung_reserve_gb».
     */
    public const RESERVE_GB = 200;

    /** Konstante Qualitaet fuer NVENC (-cq) und x265 (-crf); 19 passt fuer 2160p. */
    public const QUALITAET = 19;

    /** So oft darf ein Auftrag unterbrochen werden, bevor er als gescheitert gilt. */
    private const VERSUCHE = 3;

    /** Eine neue Pruefung von ffmpeg nach so vielen Sekunden. */
    private const PRUEFUNG_GILT = 86400;

    public function __construct(
        private readonly Database $database,
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly string $wurzel,
    ) {
    }

    /** Eingeschaltet unter Einstellungen, Umwandlung? */
    public function aktiv(): bool
    {
        return $this->config->settingBool(self::SCHALTER, false);
    }

    /** Spuren aufraeumen eingeschaltet? */
    public function spurenAktiv(): bool
    {
        return $this->config->settingBool(self::SPUREN_SCHALTER, false);
    }

    /** Wie viele Auftraege einer Art warten. */
    public function wartend(string $art): int
    {
        return (int) $this->database->scalar("SELECT COUNT(*) FROM umwandlung WHERE status = 'wartet' AND art = ?", [$art]);
    }

    // --- Vormerken und Aufraeumen (Aufgabe ConvertVideos) ------------------

    /**
     * Legt fuer jede Datei mit Dolby Vision 5 einen Auftrag an, die noch keinen
     * hat. Eine Datei, deren Auftrag gescheitert ist, wartet auf «Erneut
     * versuchen» und wird nicht still wieder eingereiht.
     */
    public function vormerken(): int
    {
        return $this->database->execute(
            "INSERT INTO umwandlung (file_id, item_id, art, vorrang, groesse_vorher)
             SELECT f.id, f.item_id, 'dv5', IF(f.added_at > NOW() - INTERVAL 1 DAY, 1, 0), f.size
               FROM media_file f
              WHERE JSON_UNQUOTE(JSON_EXTRACT(f.media_info, '$.dv')) = '5'
                AND NOT EXISTS (SELECT 1 FROM umwandlung u WHERE u.file_id = f.id AND u.art = 'dv5')
           ORDER BY f.id"
        )->rowCount();
    }

    /**
     * Legt fuer jede Matroska-Datei mit ueberzaehligen Spuren einen Auftrag an.
     *
     * Entschieden wird nach den gespeicherten Angaben der Datei; der Laeufer
     * fragt vor der Arbeit ffprobe noch einmal. Eine Datei, die schon einen
     * Auftrag dieser Art hatte, kommt nicht wieder dran, ebenso eine, deren
     * Umwandlung noch aussteht: die entfernt die Spuren gleich mit. Die
     * neuesten Dateien zuerst, frisch importierte mit Vorrang.
     */
    public function vormerkenSpuren(): int
    {
        $kandidaten = $this->database->all(
            "SELECT f.id, f.item_id, f.size, f.media_info, f.added_at > NOW() - INTERVAL 1 DAY AS frisch,
                    i.original_language, p.languages
               FROM media_file f
               JOIN media_item i ON i.id = f.item_id
          LEFT JOIN quality_profile p ON p.id = i.quality_profile_id
              WHERE f.media_source = 'ffprobe' AND f.media_info IS NOT NULL AND f.relative_path LIKE '%.mkv'
                AND NOT EXISTS (SELECT 1 FROM umwandlung u WHERE u.file_id = f.id
                                 AND (u.art = 'spuren' OR u.status IN ('wartet', 'laeuft', 'tausch')))
           ORDER BY f.id DESC"
        );
        $neu = 0;

        foreach ($kandidaten as $datei) {
            $behalten = Spurenwahl::behalten(
                \App\Parser\Sprache::ausEingabe($datei['languages'] ?? null),
                $datei['original_language'] ?? null
            );
            $angaben = json_decode((string) $datei['media_info'], true);

            if (!is_array($angaben) || Spurenwahl::ueberzaehlig($angaben, $behalten) === 0) {
                continue;
            }

            $this->database->insert('umwandlung', [
                'file_id'        => (int) $datei['id'],
                'item_id'        => (int) $datei['item_id'],
                'art'            => 'spuren',
                'vorrang'        => (int) $datei['frisch'],
                'groesse_vorher' => (int) $datei['size'],
            ]);
            $neu++;
        }

        return $neu;
    }

    /** Rechnet gerade ein Laeufer? Die Sperre faellt mit dem Prozess. */
    public function laeuft(): bool
    {
        $griff = @fopen($this->sperrdatei(), 'c');

        if ($griff === false) {
            return false;
        }

        $frei = flock($griff, LOCK_EX | LOCK_NB);

        if ($frei) {
            flock($griff, LOCK_UN);
        }

        fclose($griff);

        return !$frei;
    }

    /**
     * Auftraege, die als laufend dastehen, ohne dass ein Laeufer rechnet.
     *
     * Passiert, wenn der Dienst beendet wird oder der Rechner neu startet: der
     * Dienstmanager raeumt den Laeufer mit ab. Begonnen wird von vorn; nach
     * drei Unterbrechungen gilt der Auftrag als gescheitert.
     */
    public function verwaisteZuruecksetzen(): int
    {
        $auftraege = $this->database->all("SELECT * FROM umwandlung WHERE status = 'laeuft'");

        foreach ($auftraege as $auftrag) {
            $this->arbeitsdateienWeg($auftrag);
            $gescheitert = (int) $auftrag['versuche'] >= self::VERSUCHE;

            $this->database->update('umwandlung', [
                'status'       => $gescheitert ? 'fehler' : 'wartet',
                'arbeitsdatei' => null,
                'meldung'      => $gescheitert
                    ? sprintf('%d-mal unterbrochen, zuletzt %s. Der Dienst oder der Rechner wurde währenddessen beendet.',
                        self::VERSUCHE, $this->zeitpunkt($auftrag['lebenszeichen'] ?? null))
                    : 'Unterbrochen; die Umwandlung beginnt von vorn.',
                'finished_at'  => $gescheitert ? date('Y-m-d H:i:s') : null,
            ], 'id = ?', [(int) $auftrag['id']]);
        }

        return count($auftraege);
    }

    /** Fertige Umwandlungen, deren Austausch an einer Datei in Benutzung scheiterte. */
    public function tauscheWartende(): int
    {
        $getauscht = 0;

        foreach ($this->database->all("SELECT * FROM umwandlung WHERE status = 'tausch' ORDER BY id") as $auftrag) {
            if ($this->tausche($auftrag)) {
                $getauscht++;
            }
        }

        return $getauscht;
    }

    /** Loescht Originale, deren Frist abgelaufen ist. */
    public function originaleLoeschen(): int
    {
        $faellig = $this->database->all(
            "SELECT id, original FROM umwandlung
              WHERE status = 'fertig' AND original_geloescht = 0 AND original IS NOT NULL
                AND original_bis <= NOW()"
        );
        $geloescht = 0;

        foreach ($faellig as $zeile) {
            $pfad = (string) $zeile['original'];

            if (is_file($pfad) && !@unlink($pfad)) {
                $this->logger->warn('Original ließ sich nicht löschen: ' . $pfad);
                continue;
            }

            $this->database->update('umwandlung', ['original_geloescht' => 1], 'id = ?', [(int) $zeile['id']]);
            $geloescht++;
        }

        return $geloescht;
    }

    /**
     * Startet den Laeufer als eigenen Prozess.
     *
     * Unter Windows ueber «start»: NSSM raeumt beim Ende des Workers dessen
     * ganzen Prozessbaum ab, und der Worker endet jeden Tag einmal und nach
     * jedem Update. Gestartet ueber cmd, das sofort wieder endet, gehoert der
     * Laeufer nicht mehr zu diesem Baum und rechnet weiter.
     *
     * Bewusst ohne proc_close: das wartete auf sein Ende. Die Ausgabe landet in
     * var/log/umwandlung.log; was zaehlt, schreibt er ohnehin ins Protokoll.
     */
    public function starte(): bool
    {
        $protokoll = $this->wurzel . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'log';
        $skript    = $this->wurzel . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'umwandeln.php';

        if (!is_dir($protokoll)) {
            @mkdir($protokoll, 0775, true);
        }

        $prozess = @proc_open(
            DIRECTORY_SEPARATOR === '\\'
                ? self::startbefehl((string) (getenv('ComSpec') ?: 'cmd.exe'), PHP_BINARY, $skript)
                : [PHP_BINARY, $skript],
            [
                0 => ['null'],
                1 => ['file', $protokoll . DIRECTORY_SEPARATOR . 'umwandlung.log', 'a'],
                2 => ['file', $protokoll . DIRECTORY_SEPARATOR . 'umwandlung.log', 'a'],
            ],
            $rohre,
            $this->wurzel,
            null,
            ['bypass_shell' => true]
        );

        return is_resource($prozess);
    }

    /**
     * Die Befehlszeile fuer den Start unter Windows, als fertige Zeichenkette.
     *
     * Als Liste uebergeben, setzt PHP jedes Argument in Anfuehrungszeichen,
     * sobald cmd.exe das Programm ist (so seit der Korrektur zu CVE-2024-1874).
     * cmd nimmt dann vom Rest hinter /c das erste und das letzte
     * Anfuehrungszeichen weg, liest «start"» und startet nichts; so war es in
     * 0.8.31. Eine Zeichenkette reicht PHP mit bypass_shell unveraendert durch.
     *
     * Ein Prozent- oder Anfuehrungszeichen in einem Pfad deutete cmd anders.
     * Dann startet der Laeufer ohne cmd, als Kind des Workers.
     *
     * @return string|list<string>
     */
    public static function startbefehl(string $comspec, string $php, string $skript): string|array
    {
        if (preg_match('/["%]/', $comspec . $php . $skript) === 1) {
            return [$php, $skript];
        }

        return sprintf('"%s" /c start "" /b "%s" "%s"', $comspec, $php, $skript);
    }

    /**
     * Ist der Laeufer nach dem Start angelaufen? Er haelt dann die Sperre,
     * oder er hat schon einen Auftrag genommen.
     *
     * Ohne diese Frage scheiterte ein Start still: die Aufgabe meldete
     * «gestartet», und die Auftraege warteten weiter.
     */
    public function angelaufen(int $wartend, float $sekunden = 15.0): bool
    {
        $ende = microtime(true) + $sekunden;

        do {
            if ($this->laeuft() || (int) $this->database->scalar(
                "SELECT COUNT(*) FROM umwandlung WHERE status = 'wartet'"
            ) < $wartend) {
                return true;
            }

            usleep(250_000);
        } while (microtime(true) < $ende);

        return false;
    }

    // --- ffmpeg pruefen ----------------------------------------------------

    /**
     * Kann dieses ffmpeg Dolby Vision umrechnen, und womit kodiert es?
     *
     * Gefragt wird im Dienst selbst, nicht nur nach der Liste: hevc_nvenc steht
     * darin, sobald ffmpeg damit gebaut wurde, ob Karte und Treiber die
     * verlangte Schnittstelle koennen, zeigt erst ein Probebild. Ebenso Vulkan:
     * ein Dienst laeuft in einer eigenen Sitzung, und ob sich das Geraet dort
     * oeffnen laesst, sagt nur der Versuch.
     *
     * Das Ergebnis haelt einen Tag, solange ffmpeg dasselbe bleibt.
     *
     * @return array<string, mixed>
     */
    public function pruefung(bool $erzwingen = false): array
    {
        $ffmpeg = $this->ffmpeg();
        $alt    = json_decode((string) $this->config->setting('umwandlung_pruefung', ''), true);
        $stand  = $ffmpeg === null ? null : (int) @filemtime($ffmpeg);

        if (!$erzwingen && is_array($alt)
            && ($alt['ffmpeg'] ?? null) === $ffmpeg && ($alt['stand'] ?? null) === $stand
            && time() - (int) strtotime((string) ($alt['zeit'] ?? '')) < self::PRUEFUNG_GILT) {
            return $alt;
        }

        $ergebnis = $this->pruefe($ffmpeg);
        $ergebnis['stand'] = $stand;
        $this->config->saveSetting('umwandlung_pruefung', (string) json_encode($ergebnis, JSON_UNESCAPED_UNICODE));

        return $ergebnis;
    }

    /** ffmpeg liegt neben ffprobe; dort sucht Foyer ohnehin. */
    public function ffmpeg(): ?string
    {
        $ffprobe = Ffprobe::nachEinstellung($this->wurzel, $this->config)->pfad();

        if ($ffprobe === null) {
            return null;
        }

        $pfad = dirname($ffprobe) . DIRECTORY_SEPARATOR . (DIRECTORY_SEPARATOR === '\\' ? 'ffmpeg.exe' : 'ffmpeg');

        return is_file($pfad) ? $pfad : null;
    }

    /** @return array<string, mixed> */
    private function pruefe(?string $ffmpeg): array
    {
        $ergebnis = [
            'zeit' => date('Y-m-d H:i:s'), 'ffmpeg' => $ffmpeg, 'version' => null,
            'placebo' => false, 'vulkan' => false, 'vulkan_laeuft' => false,
            'nvenc_gelistet' => false, 'nvenc_laeuft' => false, 'apply_dovi' => false,
            'ok' => false, 'meldung' => '',
        ];

        if ($ffmpeg === null) {
            $ffprobe = Ffprobe::nachEinstellung($this->wurzel, $this->config)->pfad();
            $ergebnis['meldung'] = $ffprobe === null
                ? 'ffprobe ist nicht eingerichtet, und ffmpeg sucht Foyer daneben.'
                : 'Neben ffprobe liegt kein ffmpeg (' . dirname($ffprobe) . ').';

            return $ergebnis;
        }

        $banner = $this->kurz([$ffmpeg, '-hide_banner', '-version'])['text'];
        $ergebnis['version'] = preg_match('/^ffmpeg version (\S+)/m', $banner, $t) === 1 ? $t[1] : null;
        $ergebnis['placebo'] = str_contains($banner, '--enable-libplacebo');
        $ergebnis['vulkan']  = str_contains($banner, '--enable-vulkan');
        $ergebnis['nvenc_gelistet'] = str_contains(
            $this->kurz([$ffmpeg, '-hide_banner', '-encoders'])['text'],
            'hevc_nvenc'
        );

        if (!$ergebnis['placebo'] || !$ergebnis['vulkan']) {
            $ergebnis['meldung'] = 'Diese ffmpeg-Fassung kann kein Dolby Vision umrechnen: es fehlt '
                . implode(' und ', array_keys(array_filter(['libplacebo' => !$ergebnis['placebo'],
                    'Vulkan' => !$ergebnis['vulkan']])))
                . '. Nötig ist der Build von BtbN, ffmpeg-n8.1-latest-win64-gpl-8.1.';

            return $ergebnis;
        }

        // In aelteren Staenden musste man die RPU mit apply_dovi ausdruecklich
        // anwenden lassen; neuere tun es selbst und kennen die Option nicht
        // mehr. Mitgegeben gaebe es dann «Option not found» und keine Ausgabe.
        $ergebnis['apply_dovi'] = preg_match(
            '/\bapply_dovi\b/',
            $this->kurz([$ffmpeg, '-hide_banner', '-h', 'filter=libplacebo'])['text']
        ) === 1;

        $vulkan = $this->kurz([$ffmpeg, '-hide_banner', '-nostdin', '-loglevel', 'error',
            '-init_hw_device', 'vulkan=vk:0', '-filter_hw_device', 'vk',
            '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=1:duration=1',
            '-vf', self::filter(false),
            '-frames:v', '1', '-f', 'null', '-'], 60);
        $ergebnis['vulkan_laeuft'] = $vulkan['code'] === 0;

        if (!$ergebnis['vulkan_laeuft']) {
            $ergebnis['meldung'] = 'Vulkan lässt sich im Dienst nicht öffnen'
                . ($vulkan['letzte'] === '' ? '.' : ': ' . $vulkan['letzte']);

            return $ergebnis;
        }

        if ($ergebnis['nvenc_gelistet']) {
            $ergebnis['nvenc_laeuft'] = $this->kurz([$ffmpeg, '-hide_banner', '-nostdin', '-loglevel', 'error',
                '-f', 'lavfi', '-i', 'testsrc=size=256x256:rate=1:duration=1',
                '-c:v', 'hevc_nvenc', '-pix_fmt', 'p010le', '-profile:v', 'main10',
                '-frames:v', '1', '-f', 'null', '-'], 60)['code'] === 0;
        }

        $ergebnis['ok'] = true;
        $ergebnis['meldung'] = 'Bereit: libplacebo über Vulkan, kodiert mit ' . match (true) {
            $ergebnis['nvenc_laeuft']   => 'NVENC auf der Grafikkarte.',
            $ergebnis['nvenc_gelistet'] => 'x265 auf der CPU; NVENC ist aufgeführt, aber nicht lauffähig.',
            default                     => 'x265 auf der CPU; dieses ffmpeg kennt kein NVENC.',
        };

        return $ergebnis;
    }

    /**
     * Die Filterkette: Vulkan-Bild hoch, libplacebo rechnet nach BT.2020/PQ im
     * begrenzten Wertebereich, zurueck in den Hauptspeicher.
     *
     * Profil 5 liegt im vollen Wertebereich vor, und libplacebo behielte ihn.
     * HDR10 ist aber begrenzt; ein Fernseher, der den Vollbereich nicht
     * auswertet, zeigte abgesoffene Schatten und ausgefressene Lichter.
     */
    private static function filter(bool $applyDovi): string
    {
        return 'format=yuv420p10le,hwupload,'
            . 'libplacebo=colorspace=bt2020nc:color_primaries=bt2020:color_trc=smpte2084:range=tv:format=yuv420p10le'
            . ($applyDovi ? ':apply_dovi=true' : '') . ','
            . 'hwdownload,format=yuv420p10le';
    }

    // --- Der Laeufer -------------------------------------------------------

    /**
     * Arbeitet die wartenden Auftraege nacheinander ab, bis keiner mehr da ist.
     * Ein zweiter Laeufer bekommt die Sperre nicht und endet sofort.
     */
    public function arbeite(): int
    {
        $griff = @fopen($this->sperrdatei(), 'c');

        if ($griff === false || !flock($griff, LOCK_EX | LOCK_NB)) {
            return 0;
        }

        try {
            $pruefung = $this->pruefung();
            $dv5      = (bool) ($pruefung['ok'] ?? false);

            // Spuren entfernen braucht nur ffmpeg, kein Vulkan und kein
            // libplacebo. Geht das Umwandeln nicht, wird trotzdem aufgeraeumt.
            if (!$dv5) {
                if (!$this->spurenAktiv() || $this->wartend('dv5') > 0) {
                    $this->logger->warn('Umwandeln geht so nicht: ' . $pruefung['meldung']);
                }

                if (!$this->spurenAktiv() || ($pruefung['ffmpeg'] ?? null) === null) {
                    return 0;
                }
            }

            // Ein Paketupdate kann waehrend einer Umwandlung neue Dateien
            // bringen. Was der Laeufer erst am Ende braucht, laedt er deshalb
            // jetzt, sonst mischte er alten und neuen Code.
            foreach ([PlexNotifier::class, \App\Plex\PlexServerClient::class, \App\Plex\PlexSettings::class,
                HttpClient::class, MediaInfo::class, MediaInfoReader::class, Ffprobe::class, Spurenwahl::class,
                \App\Parser\Sprache::class] as $klasse) {
                class_exists($klasse);
            }

            while (($auftrag = $this->naechster($dv5)) !== null) {
                try {
                    $weiter = ($auftrag['art'] ?? 'dv5') === 'spuren'
                        ? $this->raeume($auftrag, (string) $pruefung['ffmpeg'])
                        : $this->wandle($auftrag, $pruefung);
                } catch (\Throwable $fehler) {
                    $this->arbeitsdateienWeg($auftrag);
                    $this->scheitert((int) $auftrag['id'], 'Abgebrochen mit einem Fehler: ' . $fehler->getMessage());
                    $weiter = true;
                }

                if (!$weiter) {
                    break;
                }
            }
        } finally {
            flock($griff, LOCK_UN);
            fclose($griff);
        }

        return 0;
    }

    /**
     * Der naechste wartende Auftrag. Ausgeschaltet wird zwischen zwei Dateien
     * wirksam: was gerade rechnet, rechnet zu Ende, danach nimmt der Laeufer
     * nichts mehr. Die Einstellung wird dafuer jedes Mal neu gelesen, der
     * Laeufer arbeitet oft Stunden.
     *
     * @return array<string, mixed>|null
     */
    private function naechster(bool $dv5Moeglich = true): ?array
    {
        $this->config->neuLaden();

        $arten = array_keys(array_filter([
            'dv5'    => $dv5Moeglich && $this->aktiv(),
            'spuren' => $this->spurenAktiv(),
        ]));

        if ($arten === []) {
            return null;
        }

        $platzhalter = implode(', ', array_fill(0, count($arten), '?'));

        // Frisch importierte Dateien zuerst, sonst der Reihe nach.
        while (($auftrag = $this->database->one(
            "SELECT * FROM umwandlung WHERE status = 'wartet' AND art IN ($platzhalter) ORDER BY vorrang DESC, id LIMIT 1",
            $arten
        )) !== null) {
            $genommen = $this->database->execute(
                "UPDATE umwandlung
                    SET status = 'laeuft', versuche = versuche + 1, abbrechen = 0, meldung = NULL,
                        sekunden_fertig = NULL, fps = NULL, tempo = NULL,
                        started_at = NOW(), lebenszeichen = NOW()
                  WHERE id = ? AND status = 'wartet'",
                [(int) $auftrag['id']]
            )->rowCount();

            if ($genommen === 1) {
                return $this->database->one('SELECT * FROM umwandlung WHERE id = ?', [(int) $auftrag['id']]);
            }
        }

        return null;
    }

    /**
     * Ein Auftrag von vorn bis hinten.
     *
     * @param array<string, mixed> $auftrag
     * @param array<string, mixed> $pruefung
     * @return bool false: der Laeufer soll aufhoeren (zu wenig Platz)
     */
    private function wandle(array $auftrag, array $pruefung): bool
    {
        $id    = (int) $auftrag['id'];
        $datei = $this->datei($auftrag['file_id'] === null ? null : (int) $auftrag['file_id']);

        if ($datei === null) {
            $this->beende($id, 'entfallen', 'Die Datei gibt es in Foyer nicht mehr.');

            return true;
        }

        $quelle = $datei['pfad'];

        if (!is_file($quelle)) {
            $this->scheitert($id, 'Die Datei fehlt: ' . $quelle);

            return true;
        }

        $leser  = new MediaInfoReader(Ffprobe::nachEinstellung($this->wurzel, $this->config));
        $vorher = $leser->lies($quelle);

        if ($vorher === null) {
            $this->scheitert($id, 'ffprobe kann die Datei nicht lesen.');

            return true;
        }

        if (!$vorher->nurDolbyVision()) {
            // Die Datei hat sich geaendert. Die neuen Angaben gleich
            // mitschreiben, sonst merkte der naechste Lauf sie wieder vor.
            $this->database->update('media_file', MediaInfo::spalten($vorher), 'id = ?', [(int) $datei['id']]);
            $this->beende($id, 'entfallen', 'Die Datei hat kein Dolby Vision 5 mehr.');

            return true;
        }

        $ordner = $this->arbeitsordner($quelle);

        foreach (['Arbeit', 'Originale'] as $unter) {
            $pfad = $ordner . DIRECTORY_SEPARATOR . $unter;

            if (!is_dir($pfad) && !@mkdir($pfad, 0775, true) && !is_dir($pfad)) {
                $this->scheitert($id, 'Der Arbeitsordner ließ sich nicht anlegen: ' . $pfad);

                return true;
            }
        }

        // Das Ergebnis ist oft groesser als die Quelle; doppelt so viel Platz
        // reicht sicher. Fehlt er, wartet der Auftrag und der Laeufer hoert
        // auf, statt die Platte vollzuschreiben.
        $noetig = 2 * (int) filesize($quelle);
        $frei   = @disk_free_space($ordner);

        if ($frei !== false && $frei < $noetig) {
            $this->database->update('umwandlung', [
                'status'   => 'wartet',
                'versuche' => max(0, (int) $auftrag['versuche'] - 1),
                'meldung'  => sprintf('Zu wenig Platz unter %s: frei %s, nötig %s.',
                    $ordner, self::gb((float) $frei), self::gb((float) $noetig)),
            ], 'id = ?', [$id]);

            return false;
        }

        $arbeit = $ordner . DIRECTORY_SEPARATOR . 'Arbeit' . DIRECTORY_SEPARATOR . $id;
        $ziel   = $arbeit . '.mkv';
        $gesamt = (float) ($vorher->laufzeitSekunden ?? 0);

        // Wird ohnehin neu geschrieben, kommen ueberzaehlige Spuren gleich mit
        // weg; ein zweiter Durchgang ueber dieselbe grosse Datei entfaellt.
        $wahl = $this->spurenAktiv() ? $this->spurenwahl($leser, $quelle, (int) $datei['item_id']) : null;

        $this->database->update('umwandlung', [
            'datei'           => $quelle,
            'arbeitsdatei'    => $ziel,
            'encoder'         => $pruefung['nvenc_laeuft'] ? 'nvenc' : 'x265',
            'sekunden_gesamt' => $gesamt > 0 ? $gesamt : null,
            'groesse_vorher'  => (int) filesize($quelle),
            'entfernt'        => $wahl === null ? null : Spurenwahl::satz($wahl['ton_weg'], $wahl['untertitel_weg']),
        ], 'id = ?', [$id]);

        $this->logger->info(sprintf('Wandle um: %s (Dolby Vision 5 → HDR10, %s%s).',
            $quelle, $pruefung['nvenc_laeuft'] ? 'NVENC' : 'x265',
            $wahl === null ? '' : ', ohne ' . Spurenwahl::satz($wahl['ton_weg'], $wahl['untertitel_weg'])));

        $code = $this->rechne($id, (string) $pruefung['ffmpeg'],
            self::argumente($pruefung, $quelle, $ziel, $arbeit . '.fortschritt', $wahl), $arbeit,
            $vorher->bildrate, $gesamt);

        if ($code === null) {
            $this->arbeitsdateienWeg(['id' => $id, 'arbeitsdatei' => $ziel]);
            $this->beende($id, 'abgebrochen', 'Von Hand abgebrochen.');
            $this->logger->info('Umwandlung abgebrochen: ' . $quelle);

            return true;
        }

        if ($code !== 0) {
            $letzte = self::letzteZeilen($arbeit . '.log');
            $this->arbeitsdateienWeg(['id' => $id, 'arbeitsdatei' => $ziel]);
            $this->scheitert($id, sprintf('ffmpeg ist mit Code %d abgebrochen.%s', $code,
                $letzte === '' ? '' : ' ' . $letzte));

            return true;
        }

        $mangel = self::mangel($vorher, $leser->lies($ziel), $wahl);

        if ($mangel !== null) {
            $this->arbeitsdateienWeg(['id' => $id, 'arbeitsdatei' => $ziel]);
            $this->scheitert($id, 'Das Ergebnis taugt nicht: ' . $mangel);

            return true;
        }

        @unlink($arbeit . '.fortschritt');
        @unlink($arbeit . '.log');

        $this->database->update('umwandlung', [
            'groesse_nachher' => (int) filesize($ziel),
            'sekunden_fertig' => $gesamt > 0 ? $gesamt : null,
        ], 'id = ?', [$id]);

        $this->tausche((array) $this->database->one('SELECT * FROM umwandlung WHERE id = ?', [$id]));

        return true;
    }

    /**
     * Entfernt ueberzaehlige Spuren einer Datei, ohne etwas neu zu kodieren.
     *
     * Wie die Umwandlung: in den Arbeitsordner schreiben, pruefen, dann das
     * Original beiseite und das Ergebnis an seinen Platz. Kopieren geht so
     * schnell, wie die Platte liest und schreibt.
     *
     * @param array<string, mixed> $auftrag
     * @return bool false: der Laeufer soll aufhoeren (zu wenig Platz)
     */
    private function raeume(array $auftrag, string $ffmpeg): bool
    {
        $id    = (int) $auftrag['id'];
        $datei = $this->datei($auftrag['file_id'] === null ? null : (int) $auftrag['file_id']);

        if ($datei === null) {
            $this->beende($id, 'entfallen', 'Die Datei gibt es in Foyer nicht mehr.');

            return true;
        }

        $quelle = $datei['pfad'];

        if (!is_file($quelle)) {
            $this->scheitert($id, 'Die Datei fehlt: ' . $quelle);

            return true;
        }

        $leser  = new MediaInfoReader(Ffprobe::nachEinstellung($this->wurzel, $this->config));
        $vorher = $leser->lies($quelle);

        if ($vorher === null) {
            $this->scheitert($id, 'ffprobe kann die Datei nicht lesen.');

            return true;
        }

        $wahl = $this->spurenwahl($leser, $quelle, (int) $datei['item_id']);

        if ($wahl === null) {
            $this->database->update('media_file', MediaInfo::spalten($vorher), 'id = ?', [(int) $datei['id']]);
            $this->beende($id, 'entfallen', 'Keine überzähligen Spuren.');

            return true;
        }

        $ordner = $this->arbeitsordner($quelle);

        foreach (['Arbeit', 'Originale'] as $unter) {
            $pfad = $ordner . DIRECTORY_SEPARATOR . $unter;

            if (!is_dir($pfad) && !@mkdir($pfad, 0775, true) && !is_dir($pfad)) {
                $this->scheitert($id, 'Der Arbeitsordner ließ sich nicht anlegen: ' . $pfad);

                return true;
            }
        }

        // Das Ergebnis ist kleiner als die Quelle. Frei bleiben muss dazu die
        // Reserve fuer Downloads; reicht es nicht, wartet der Auftrag.
        $reserve = max(0, $this->config->settingInt('umwandlung_reserve_gb', self::RESERVE_GB)) * 1024 ** 3;
        $noetig  = (int) filesize($quelle) + $reserve;
        $frei    = @disk_free_space($ordner);

        if ($frei !== false && $frei < $noetig) {
            $this->database->update('umwandlung', [
                'status'   => 'wartet',
                'versuche' => max(0, (int) $auftrag['versuche'] - 1),
                'meldung'  => sprintf('Zu wenig Platz unter %s: frei %s, nötig %s, die Datei und %s Reserve für Downloads.',
                    $ordner, self::gb((float) $frei), self::gb((float) $noetig), self::gb((float) $reserve)),
            ], 'id = ?', [$id]);

            return false;
        }

        $arbeit   = $ordner . DIRECTORY_SEPARATOR . 'Arbeit' . DIRECTORY_SEPARATOR . $id;
        $ziel     = $arbeit . '.mkv';
        $gesamt   = (float) ($vorher->laufzeitSekunden ?? 0);
        $entfernt = Spurenwahl::satz($wahl['ton_weg'], $wahl['untertitel_weg']);

        $this->database->update('umwandlung', [
            'datei'           => $quelle,
            'arbeitsdatei'    => $ziel,
            'encoder'         => 'kopie',
            'sekunden_gesamt' => $gesamt > 0 ? $gesamt : null,
            'groesse_vorher'  => (int) filesize($quelle),
            'entfernt'        => $entfernt,
        ], 'id = ?', [$id]);

        $this->logger->info(sprintf('Räume auf: %s (ohne %s).', $quelle, $entfernt));

        $code = $this->rechne($id, $ffmpeg, self::argumenteSpuren($quelle, $ziel, $arbeit . '.fortschritt', $wahl), $arbeit,
            $vorher->bildrate, $gesamt);

        if ($code === null) {
            $this->arbeitsdateienWeg(['id' => $id, 'arbeitsdatei' => $ziel]);
            $this->beende($id, 'abgebrochen', 'Von Hand abgebrochen.');
            $this->logger->info('Aufräumen abgebrochen: ' . $quelle);

            return true;
        }

        if ($code !== 0) {
            $letzte = self::letzteZeilen($arbeit . '.log');
            $this->arbeitsdateienWeg(['id' => $id, 'arbeitsdatei' => $ziel]);
            $this->scheitert($id, sprintf('ffmpeg ist mit Code %d abgebrochen.%s', $code, $letzte === '' ? '' : ' ' . $letzte));

            return true;
        }

        $mangel = self::mangelSpuren($vorher, $leser->lies($ziel), $wahl);

        if ($mangel !== null) {
            $this->arbeitsdateienWeg(['id' => $id, 'arbeitsdatei' => $ziel]);
            $this->scheitert($id, 'Das Ergebnis taugt nicht: ' . $mangel);

            return true;
        }

        @unlink($arbeit . '.fortschritt');
        @unlink($arbeit . '.log');

        $this->database->update('umwandlung', [
            'groesse_nachher' => (int) filesize($ziel),
            'sekunden_fertig' => $gesamt > 0 ? $gesamt : null,
        ], 'id = ?', [$id]);

        $this->tausche((array) $this->database->one('SELECT * FROM umwandlung WHERE id = ?', [$id]));

        return true;
    }

    /**
     * Die Spurenwahl fuer eine Datei, nach frischer Auskunft von ffprobe.
     *
     * @return array<string, mixed>|null
     */
    private function spurenwahl(MediaInfoReader $leser, string $quelle, int $itemId): ?array
    {
        $spuren = $leser->spuren($quelle);

        return $spuren === null ? null : Spurenwahl::auswahl($spuren, Spurenwahl::fuerEintrag($this->database, $itemId));
    }

    /**
     * Die Spuren fuer ffmpeg: alle, oder nur die aus der Spurenwahl, dazu die
     * Tonspur, die Standard wird, wenn die bisherige wegfaellt.
     *
     * @param array<string, mixed>|null $wahl
     * @return list<string>
     */
    private static function karten(?array $wahl): array
    {
        if ($wahl === null) {
            return ['-map', '0'];
        }

        $karten = [];

        foreach ($wahl['karten'] as $nummer) {
            array_push($karten, '-map', '0:' . $nummer);
        }

        if ($wahl['standard'] !== null) {
            array_push($karten, '-disposition:a:' . $wahl['standard'], '+default');
        }

        return $karten;
    }

    /**
     * Die ffmpeg-Argumente zum Aufraeumen: alles kopiert, nur die Spuren der
     * Wahl. Kapitel und die Angaben der Datei bleiben.
     *
     * @param array<string, mixed> $wahl
     * @return list<string>
     */
    public static function argumenteSpuren(string $quelle, string $ziel, string $fortschritt, array $wahl): array
    {
        return [
            '-hide_banner', '-nostdin', '-y', '-nostats', '-loglevel', 'warning',
            '-progress', $fortschritt, '-stats_period', '5',
            '-analyzeduration', '100M', '-probesize', '100M',
            '-i', $quelle, ...self::karten($wahl),
            '-map_metadata', '0', '-map_chapters', '0',
            '-c', 'copy', '-max_muxing_queue_size', '4096',
            $ziel,
        ];
    }

    /**
     * Die ffmpeg-Argumente, wie sie sich im Skript bewaehrt haben.
     *
     * Ton und Untertitel werden unveraendert mitgenommen, mit einer
     * Spurenwahl nur die, die bleiben. Die Statistik-Tags von mkvmerge
     * gehoeren zur alten Videospur; ein leerer Wert loescht sie.
     *
     * @param array<string, mixed>      $pruefung
     * @param array<string, mixed>|null $wahl     aus Spurenwahl::auswahl()
     * @return list<string>
     */
    public static function argumente(array $pruefung, string $quelle, string $ziel, string $fortschritt,
        ?array $wahl = null): array
    {
        $encoder = ($pruefung['nvenc_laeuft'] ?? false)
            ? ['-c:v', 'hevc_nvenc', '-preset', 'p7', '-tune', 'hq', '-rc', 'vbr',
               '-cq', (string) self::QUALITAET, '-b:v', '0', '-profile:v', 'main10', '-pix_fmt', 'p010le']
            : ['-c:v', 'libx265', '-preset', 'medium', '-crf', (string) self::QUALITAET, '-pix_fmt', 'yuv420p10le'];

        $statistik = [];

        foreach (['BPS', 'DURATION', 'NUMBER_OF_FRAMES', 'NUMBER_OF_BYTES', '_STATISTICS_WRITING_APP',
            '_STATISTICS_TAGS'] as $tag) {
            array_push($statistik, '-metadata:s:v:0', $tag . '=');
        }

        return [
            '-hide_banner', '-nostdin', '-y', '-nostats', '-loglevel', 'warning',
            '-progress', $fortschritt, '-stats_period', '5',
            '-init_hw_device', 'vulkan=vk:0', '-filter_hw_device', 'vk',
            '-i', $quelle, ...self::karten($wahl),
            '-vf', self::filter((bool) ($pruefung['apply_dovi'] ?? false)),
            ...$encoder,
            '-c:a', 'copy', '-c:s', 'copy', '-max_muxing_queue_size', '2048',
            ...$statistik,
            $ziel,
        ];
    }

    /**
     * Laesst ffmpeg rechnen, schreibt alle fuenf Sekunden den Stand in den
     * Auftrag und sieht nach, ob abgebrochen werden soll.
     *
     * Der Fortschritt kommt aus der Datei von -progress, nicht aus der
     * Fehlerausgabe: unter Windows lassen sich Rohre nicht ohne Blockieren
     * lesen, und ffmpeg ueberschreibt seine Zeile dort mit \r.
     *
     * @param list<string> $argumente
     * @return int|null Rueckgabewert von ffmpeg, null nach einem Abbruch
     */
    private function rechne(int $id, string $ffmpeg, array $argumente, string $arbeit, ?float $bildrate = null,
        ?float $gesamt = null): ?int
    {
        $prozess = @proc_open(
            [$ffmpeg, ...$argumente],
            [0 => ['null'], 1 => ['null'], 2 => ['file', $arbeit . '.log', 'w']],
            $rohre,
            null,
            null,
            ['bypass_shell' => true]
        );

        if (!is_resource($prozess)) {
            throw new \RuntimeException('ffmpeg ließ sich nicht starten.');
        }

        $naechsterBlick = 0.0;

        while (true) {
            $stand = proc_get_status($prozess);

            if (!$stand['running']) {
                $code = (int) $stand['exitcode'];
                proc_close($prozess);

                return $code;
            }

            if (microtime(true) >= $naechsterBlick) {
                $naechsterBlick = microtime(true) + 5;
                $werte = self::nachBildern(self::fortschritt($arbeit . '.fortschritt'), $bildrate, $gesamt);

                $this->database->update('umwandlung', [
                    'sekunden_fertig' => $werte['sekunden'] ?? null,
                    'fps'             => $werte['fps'] ?? null,
                    'tempo'           => $werte['tempo'] ?? null,
                    'lebenszeichen'   => date('Y-m-d H:i:s'),
                ], 'id = ?', [$id]);

                if ((int) $this->database->scalar('SELECT abbrechen FROM umwandlung WHERE id = ?', [$id]) === 1) {
                    proc_terminate($prozess);

                    for ($i = 0; $i < 100 && proc_get_status($prozess)['running']; $i++) {
                        usleep(100_000);
                    }

                    proc_close($prozess);

                    return null;
                }
            }

            usleep(250_000);
        }
    }

    /**
     * Der letzte vollstaendige Block der Fortschrittsdatei.
     *
     * ffmpeg haengt alle paar Sekunden einen an, jeder endet mit
     * «progress=continue», der letzte mit «progress=end».
     *
     * @return array{sekunden?: float, fps?: float, tempo?: float, bilder?: int}
     */
    public static function fortschritt(string $datei): array
    {
        $groesse = @filesize($datei);
        $griff   = $groesse === false ? false : @fopen($datei, 'rb');

        if ($griff === false) {
            return [];
        }

        fseek($griff, max(0, $groesse - 4096));
        $text = (string) stream_get_contents($griff);
        fclose($griff);

        $ende = strrpos($text, 'progress=');

        if ($ende === false) {
            return [];
        }

        $block  = substr($text, 0, $ende);
        $vorher = strrpos($block, 'progress=');

        if ($vorher !== false) {
            $block = substr($block, (int) strpos($block, "\n", $vorher) + 1);
        }

        $werte = [];

        foreach (explode("\n", $block) as $zeile) {
            [$name, $wert] = array_pad(explode('=', trim($zeile), 2), 2, '');
            $wert = trim($wert);

            if ($name === 'out_time_us' && is_numeric($wert)) {
                $werte['sekunden'] = round((float) $wert / 1_000_000, 1);
            } elseif ($name === 'fps' && is_numeric($wert)) {
                $werte['fps'] = (float) $wert;
            } elseif ($name === 'speed' && is_numeric(rtrim($wert, 'x'))) {
                $werte['tempo'] = (float) rtrim($wert, 'x');
            } elseif ($name === 'frame' && ctype_digit($wert)) {
                $werte['bilder'] = (int) $wert;
            }
        }

        return $werte;
    }

    /**
     * Der Stand nach der Zahl der Bilder, wo ffmpegs Zeitangabe hinterherhinkt.
     *
     * Seit ffmpeg 7 nennt -progress die Zeit der Spur, die am weitesten
     * zurueckliegt. Ein Titelbild ist eine Spur mit einem einzigen Bild bei
     * 0:00; mit ihm blieb die Anzeige beim Aufraeumen die ganze Zeit auf
     * «0,0 % · 00:00:00», obwohl ffmpeg mit 476 Bildern je Sekunde kopierte.
     * Die Bilder zaehlt ffmpeg fuer die erste Videospur, und das ist der Film.
     *
     * @param array{sekunden?: float, fps?: float, tempo?: float, bilder?: int} $werte
     * @return array{sekunden?: float, fps?: float, tempo?: float, bilder?: int}
     */
    public static function nachBildern(array $werte, ?float $bildrate, ?float $gesamt = null): array
    {
        if ($bildrate === null || $bildrate <= 0 || ($werte['bilder'] ?? 0) <= 0) {
            return $werte;
        }

        $ausBildern = round($werte['bilder'] / $bildrate, 1);

        if ($ausBildern > ($werte['sekunden'] ?? 0.0)) {
            $werte['sekunden'] = $gesamt !== null && $gesamt > 0 ? min($ausBildern, $gesamt) : $ausBildern;

            // Das Tempo rechnet ffmpeg aus derselben Zeit; es stuende auf null.
            if (($werte['fps'] ?? 0.0) > 0) {
                $werte['tempo'] = round($werte['fps'] / $bildrate, 2);
            }
        }

        return $werte;
    }

    /**
     * Was am Ergebnis nicht stimmt, oder null.
     *
     * Ein ffmpeg, das mit 0 endet, hat noch nicht unbedingt alles geschrieben:
     * eine volle Platte oder ein Abbruch des Treibers kann eine kurze Datei
     * hinterlassen. Getauscht wird erst, wenn Laufzeit und Spuren stimmen.
     */
    public static function mangel(MediaInfo $vorher, ?MediaInfo $nachher, ?array $wahl = null): ?string
    {
        if ($nachher === null) {
            return 'ffprobe kann es nicht lesen.';
        }

        if ($nachher->videoCodec !== 'hevc') {
            return 'die Videospur ist ' . ($nachher->videoCodec ?? 'unbekannt') . ' statt HEVC.';
        }

        if ($nachher->dolbyVision !== null) {
            return 'es trägt noch Dolby Vision.';
        }

        $soll = (int) $vorher->laufzeitSekunden;
        $ist  = (int) $nachher->laufzeitSekunden;

        // Kopierter Ton bleibt gleich lang; mehr als ein Promille oder zwei
        // Sekunden Unterschied heisst, dass etwas fehlt.
        if ($soll > 0 && abs($soll - $ist) > max(2, (int) round($soll / 1000))) {
            return sprintf('die Laufzeit ist %d s statt %d s.', $ist, $soll);
        }

        return self::spurenMangel($nachher, (int) ($wahl['ton'] ?? count($vorher->tonspuren)),
            (int) ($wahl['untertitel'] ?? count($vorher->untertitelspuren)));
    }

    /** Stimmt die Zahl der Ton- und Untertitelspuren? */
    private static function spurenMangel(MediaInfo $nachher, int $ton, int $untertitel): ?string
    {
        if (count($nachher->tonspuren) !== $ton) {
            return sprintf('%d Tonspuren statt %d.', count($nachher->tonspuren), $ton);
        }

        if (count($nachher->untertitelspuren) !== $untertitel) {
            return sprintf('%d Untertitel statt %d.', count($nachher->untertitelspuren), $untertitel);
        }

        return null;
    }

    /**
     * Was am Ergebnis des Aufraeumens nicht stimmt, oder null. Das Bild ist
     * kopiert und muss dasselbe sein wie vorher, Dolby Vision eingeschlossen.
     *
     * @param array<string, mixed> $wahl
     */
    public static function mangelSpuren(MediaInfo $vorher, ?MediaInfo $nachher, array $wahl): ?string
    {
        if ($nachher === null) {
            return 'ffprobe kann es nicht lesen.';
        }

        if ($nachher->videoCodec !== $vorher->videoCodec || $nachher->breite !== $vorher->breite
            || $nachher->hoehe !== $vorher->hoehe) {
            return sprintf('das Bild ist %s %dx%d statt %s %dx%d.', $nachher->videoCodec ?? '?', $nachher->breite ?? 0,
                $nachher->hoehe ?? 0, $vorher->videoCodec ?? '?', $vorher->breite ?? 0, $vorher->hoehe ?? 0);
        }

        if ($nachher->dolbyVision !== $vorher->dolbyVision) {
            return sprintf('Dolby Vision ist %s statt %s.', $nachher->dolbyVision === null ? 'weg' : 'Profil ' . $nachher->dolbyVision,
                $vorher->dolbyVision === null ? 'keins' : 'Profil ' . $vorher->dolbyVision);
        }

        $soll = (int) $vorher->laufzeitSekunden;
        $ist  = (int) $nachher->laufzeitSekunden;

        if ($soll > 0 && abs($soll - $ist) > max(2, (int) round($soll / 1000))) {
            return sprintf('die Laufzeit ist %d s statt %d s.', $ist, $soll);
        }

        return self::spurenMangel($nachher, (int) $wahl['ton'], (int) $wahl['untertitel']);
    }

    // --- Austausch ---------------------------------------------------------

    /**
     * Legt das Original beiseite und das Ergebnis an seinen Platz.
     *
     * Spielt Plex die Datei gerade ab, laesst Windows sie nicht verschieben.
     * Dann bleibt der Auftrag auf «tausch», und die Aufgabe versucht es bei
     * ihrem naechsten Lauf wieder.
     *
     * @param array<string, mixed> $auftrag
     * @return bool true, wenn der Auftrag erledigt ist, gleich wie
     */
    private function tausche(array $auftrag): bool
    {
        $id    = (int) $auftrag['id'];
        $neu   = (string) $auftrag['arbeitsdatei'];
        $datei = $this->datei($auftrag['file_id'] === null ? null : (int) $auftrag['file_id']);

        if ($datei === null) {
            @unlink($neu);
            $this->beende($id, 'entfallen', 'Die Datei gibt es in Foyer nicht mehr; das Ergebnis ist verworfen.');

            return true;
        }

        if (!is_file($neu)) {
            $this->scheitert($id, 'Das Ergebnis der Umwandlung fehlt: ' . $neu);

            return true;
        }

        $quelle   = $datei['pfad'];
        $beiseite = $this->arbeitsordner($quelle) . DIRECTORY_SEPARATOR . 'Originale' . DIRECTORY_SEPARATOR
            . $id . ' - ' . basename($quelle);
        $ziel     = dirname($quelle) . DIRECTORY_SEPARATOR . pathinfo($quelle, PATHINFO_FILENAME) . '.mkv';

        // Unter Windows ist «Film.MKV» dieselbe Datei wie «Film.mkv».
        if (strcasecmp($ziel, $quelle) !== 0 && file_exists($ziel)) {
            $this->arbeitsdateienWeg($auftrag);
            $this->scheitert($id, 'Neben der Datei liegt schon ' . basename($ziel) . '; Foyer überschreibt sie nicht.');

            return true;
        }

        if (!is_dir(dirname($beiseite))) {
            @mkdir(dirname($beiseite), 0775, true);
        }

        $spuren = ($auftrag['art'] ?? 'dv5') === 'spuren';

        if (!@rename($quelle, $beiseite)) {
            $this->database->update('umwandlung', [
                'status'  => 'tausch',
                'meldung' => ($spuren ? 'Fertig aufgeräumt.' : 'Fertig umgewandelt.')
                    . ' Die Datei ist gerade in Benutzung; Foyer tauscht sie beim nächsten Lauf aus.',
            ], 'id = ?', [$id]);

            return false;
        }

        if (!@rename($neu, $ziel)) {
            $grund = (string) (error_get_last()['message'] ?? '');
            @rename($beiseite, $quelle);
            $this->arbeitsdateienWeg($auftrag);
            $this->scheitert($id, 'Das Ergebnis ließ sich nicht an den Platz der Datei legen.'
                . ($grund === '' ? '' : ' ' . $grund));

            return true;
        }

        $info     = (new MediaInfoReader(Ffprobe::nachEinstellung($this->wurzel, $this->config)))->lies($ziel);
        $relativ  = (string) preg_replace('~\.[^./\\\\]+$~', '', (string) $datei['relative_path']) . '.mkv';
        $groesse  = (int) filesize($ziel);

        $this->database->update('media_file', [
            'relative_path' => $relativ,
            'size'          => $groesse,
            ...($info === null ? [] : MediaInfo::spalten($info)),
        ], 'id = ?', [(int) $datei['id']]);

        $this->database->execute(
            "UPDATE umwandlung
                SET status = 'fertig', original = ?, arbeitsdatei = NULL, meldung = NULL,
                    groesse_nachher = ?, original_bis = NOW() + INTERVAL ? DAY, finished_at = NOW()
              WHERE id = ?",
            [$beiseite, $groesse, self::AUFBEWAHREN_TAGE, $id]
        );

        (new PlexNotifier($this->config, $this->logger, new HttpClient()))->bibliothekAktualisiert([dirname($ziel)]);

        $this->logger->info(sprintf(
            $spuren ? 'Aufgeräumt: %s (ohne %s, %s → %s). Das Original liegt %d Tage unter %s.'
                : 'Umgewandelt: %s (Dolby Vision 5 → HDR10%s, %s → %s). Das Original liegt %d Tage unter %s.',
            $ziel,
            $spuren ? (string) $auftrag['entfernt']
                : (empty($auftrag['entfernt']) ? '' : ', ohne ' . $auftrag['entfernt']),
            self::gb((float) $datei['size']), self::gb((float) $groesse), self::AUFBEWAHREN_TAGE, $beiseite
        ));

        return true;
    }

    // --- Oberflaeche -------------------------------------------------------

    /**
     * Was die Systemseite zeigt.
     *
     * @return array{aktiv: bool, spuren: bool, pruefung: ?array<string, mixed>, auftraege: list<array<string, mixed>>,
     *               zahlen: array<string, int>}
     */
    public function stand(): array
    {
        $pruefung  = json_decode((string) $this->config->setting('umwandlung_pruefung', ''), true);
        $auftraege = $this->database->all(
            "SELECT u.*, i.title, i.year, f.relative_path
               FROM umwandlung u
          LEFT JOIN media_item i ON i.id = u.item_id
          LEFT JOIN media_file f ON f.id = u.file_id
              WHERE u.status <> 'fertig' OR u.finished_at > NOW() - INTERVAL 60 DAY
           ORDER BY FIELD(u.status, 'laeuft', 'tausch', 'wartet', 'fehler', 'abgebrochen', 'fertig', 'entfallen'),
                    IF(u.status = 'wartet', -u.vorrang, 0), IF(u.status = 'wartet', u.id, -u.id)
              LIMIT 200"
        );

        return [
            'aktiv'     => $this->aktiv(),
            'spuren'    => $this->spurenAktiv(),
            'pruefung'  => is_array($pruefung) ? $pruefung : null,
            'auftraege' => array_map(self::aufbereitet(...), $auftraege),
            'zahlen'    => array_map('intval', $this->database->keyValue(
                'SELECT status, COUNT(*) FROM umwandlung GROUP BY status'
            )),
        ];
    }

    /**
     * Der juengste Auftrag einer Art je Datei, fuer die Eintragsseite.
     *
     * @param list<int> $dateien
     * @return array<int, array<string, mixed>>
     */
    public static function zuDateien(Database $database, array $dateien, string $art = 'dv5'): array
    {
        $dateien = array_values(array_unique(array_filter($dateien)));

        if ($dateien === []) {
            return [];
        }

        $platzhalter = implode(',', array_fill(0, count($dateien), '?'));
        $zeilen      = $database->all(
            "SELECT u.*,
                    (SELECT COUNT(*) FROM umwandlung w
                      WHERE w.status = 'wartet'
                        AND (w.vorrang > u.vorrang OR (w.vorrang = u.vorrang AND w.id < u.id))) + 1 AS platz
               FROM umwandlung u
              WHERE u.id IN (SELECT MAX(id) FROM umwandlung WHERE file_id IN ($platzhalter) AND art = ? GROUP BY file_id)",
            [...$dateien, $art]
        );
        $ergebnis = [];

        foreach ($zeilen as $zeile) {
            $ergebnis[(int) $zeile['file_id']] = self::aufbereitet($zeile);
        }

        return $ergebnis;
    }

    /**
     * Rechnet fuer die Anzeige vor: Anteil, Restzeit.
     *
     * @param array<string, mixed> $zeile
     * @return array<string, mixed>
     */
    public static function aufbereitet(array $zeile): array
    {
        $gesamt = (float) ($zeile['sekunden_gesamt'] ?? 0);
        $fertig = (float) ($zeile['sekunden_fertig'] ?? 0);
        $tempo  = (float) ($zeile['tempo'] ?? 0);

        $zeile['anteil'] = $gesamt > 0 ? min(1.0, max(0.0, $fertig / $gesamt)) : null;
        $zeile['rest']   = $gesamt > 0 && $tempo > 0 && $fertig < $gesamt
            ? (int) round(($gesamt - $fertig) / $tempo)
            : null;

        // Die Zeile, wie sie die Systemseite zeigt, beim Aufbau und beim
        // Nachfragen alle paar Sekunden. Einmal hier, nicht in Vorlage und
        // Skript je eine Fassung.
        $teile = [match ($zeile['encoder'] ?? null) {
            'nvenc' => 'NVENC', 'x265' => 'x265', 'kopie' => 'kopiert', default => null,
        }];

        if ($zeile['anteil'] !== null) {
            $teile[] = number_format($zeile['anteil'] * 100, 1, ',', '.') . ' %';
            $teile[] = self::dauer($fertig) . ' von ' . self::dauer($gesamt);
        } elseif ($fertig > 0) {
            $teile[] = self::dauer($fertig);
        }

        if ((float) ($zeile['fps'] ?? 0) > 0) {
            $teile[] = number_format((float) $zeile['fps'], 0, ',', '.') . ' fps';
        }

        if ($tempo > 0) {
            $teile[] = number_format($tempo, 2, ',', '') . '×';
        }

        if ($zeile['rest'] !== null) {
            $teile[] = 'noch etwa ' . self::dauer((float) $zeile['rest']);
        }

        $teile = array_values(array_filter($teile));
        $zeile['fortschritt'] = count($teile) <= 1 ? 'beginnt …' : implode(' · ', $teile);

        return $zeile;
    }

    private static function dauer(float $sekunden): string
    {
        $s = (int) round(max(0.0, $sekunden));

        return sprintf('%02d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);
    }

    /** Ein Auftrag soll aufhoeren. Wartet er nur, ist er sofort erledigt. */
    public function abbrechen(int $id): bool
    {
        if ($this->database->execute(
            "UPDATE umwandlung SET status = 'abgebrochen', meldung = 'Von Hand abgebrochen, bevor er begann.',
                    finished_at = NOW()
              WHERE id = ? AND status = 'wartet'",
            [$id]
        )->rowCount() === 1) {
            return true;
        }

        return $this->database->execute(
            "UPDATE umwandlung SET abbrechen = 1 WHERE id = ? AND status = 'laeuft'",
            [$id]
        )->rowCount() === 1;
    }

    /** Ein gescheiterter oder abgebrochener Auftrag kommt wieder in die Reihe. */
    public function wiederholen(int $id): bool
    {
        return $this->database->execute(
            "UPDATE umwandlung
                SET status = 'wartet', versuche = 0, abbrechen = 0, meldung = NULL,
                    sekunden_fertig = NULL, fps = NULL, tempo = NULL, finished_at = NULL
              WHERE id = ? AND status IN ('fehler', 'abgebrochen')",
            [$id]
        )->rowCount() === 1;
    }

    // --- Hilfen ------------------------------------------------------------

    /**
     * Wohin gerechnet und das Original gelegt wird: auf dasselbe Laufwerk wie
     * die Datei, damit das Verschieben ein Umbenennen ist, und ausserhalb der
     * Bibliothek, damit Plex nichts davon sieht.
     */
    public function arbeitsordner(string $quelle): string
    {
        $eigen = trim((string) $this->config->setting('umwandlung_ordner', ''));

        if ($eigen !== '') {
            return rtrim($eigen, '/\\');
        }

        if (preg_match('~^([A-Za-z]:)[\\\\/]~', $quelle, $t) === 1) {
            return $t[1] . '\\Foyer-Umwandlung';
        }

        if (preg_match('~^(\\\\\\\\[^\\\\]+\\\\[^\\\\]+)\\\\~', $quelle, $t) === 1) {
            return $t[1] . '\\Foyer-Umwandlung';
        }

        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'foyer-umwandlung';
    }

    /** @return array<string, mixed>|null die Dateizeile samt vollem Pfad */
    private function datei(?int $id): ?array
    {
        if ($id === null) {
            return null;
        }

        $datei = $this->database->one(
            'SELECT f.*, i.path AS eintrag_pfad
               FROM media_file f
               JOIN media_item i ON i.id = f.item_id
              WHERE f.id = ? AND i.path IS NOT NULL',
            [$id]
        );

        if ($datei === null) {
            return null;
        }

        $datei['pfad'] = rtrim((string) $datei['eintrag_pfad'], '/\\') . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, (string) $datei['relative_path']);

        return $datei;
    }

    /** @param array<string, mixed> $auftrag */
    private function arbeitsdateienWeg(array $auftrag): void
    {
        $ziel = (string) ($auftrag['arbeitsdatei'] ?? '');

        if ($ziel === '') {
            return;
        }

        $arbeit = substr($ziel, 0, -4);

        foreach ([$ziel, $arbeit . '.fortschritt', $arbeit . '.log'] as $pfad) {
            if (is_file($pfad)) {
                @unlink($pfad);
            }
        }
    }

    private function scheitert(int $id, string $meldung): void
    {
        $this->beende($id, 'fehler', $meldung);
        $this->logger->warn('Umwandlung gescheitert: ' . $meldung);
    }

    private function beende(int $id, string $status, string $meldung): void
    {
        $this->database->update('umwandlung', [
            'status'       => $status,
            'meldung'      => mb_substr($meldung, 0, 2000),
            'arbeitsdatei' => null,
            'finished_at'  => date('Y-m-d H:i:s'),
        ], 'id = ?', [$id]);
    }

    /**
     * Kurze Aufrufe: Fassung, Encoderliste, Probebilder.
     *
     * Die Ausgabe geht in eine Datei statt in ein Rohr: unter Windows lassen
     * sich Rohre nicht ohne Blockieren lesen, und ein volles haelt ffmpeg an.
     *
     * @param list<string> $befehl
     * @return array{code: int, text: string, letzte: string}
     */
    private function kurz(array $befehl, int $sekunden = 20): array
    {
        $ablage  = (string) tempnam(sys_get_temp_dir(), 'foyer-ffmpeg');
        $prozess = @proc_open($befehl, [0 => ['null'], 1 => ['file', $ablage, 'w'],
            2 => ['file', $ablage . '.fehler', 'w']], $rohre, null, null, ['bypass_shell' => true]);

        if (!is_resource($prozess)) {
            @unlink($ablage);
            @unlink($ablage . '.fehler');

            return ['code' => -1, 'text' => '', 'letzte' => 'ffmpeg ließ sich nicht starten.'];
        }

        $ende = microtime(true) + $sekunden;
        $code = -1;

        while (true) {
            $stand = proc_get_status($prozess);

            if (!$stand['running']) {
                $code = (int) $stand['exitcode'];
                break;
            }

            if (microtime(true) > $ende) {
                proc_terminate($prozess);
                break;
            }

            usleep(50_000);
        }

        proc_close($prozess);
        $text = (string) @file_get_contents($ablage) . (string) @file_get_contents($ablage . '.fehler');
        @unlink($ablage);
        @unlink($ablage . '.fehler');

        return ['code' => $code, 'text' => $text, 'letzte' => self::letzteZeilen(null, $text)];
    }

    /** Die letzten aussagekraeftigen Zeilen einer Ausgabe, fuer die Meldung. */
    private static function letzteZeilen(?string $datei, ?string $text = null): string
    {
        $text   ??= (string) @file_get_contents((string) $datei);
        $zeilen = array_values(array_filter(array_map('trim', preg_split('/\R/', $text) ?: [])));

        return mb_substr(implode(' | ', array_slice($zeilen, -3)), 0, 600);
    }

    private function sperrdatei(): string
    {
        return $this->wurzel . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'umwandlung.lock';
    }

    private static function gb(float $bytes): string
    {
        return number_format($bytes / 1024 ** 3, 1, ',', '.') . ' GB';
    }

    private function zeitpunkt(mixed $wert): string
    {
        $zeit = $wert === null ? false : strtotime((string) $wert);

        return $zeit === false ? 'zu unbekannter Zeit' : date('d.m. H:i', $zeit);
    }
}
