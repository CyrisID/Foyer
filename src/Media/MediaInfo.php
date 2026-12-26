<?php

declare(strict_types=1);

namespace App\Media;

/**
 * Liest, was wirklich in einer Datei steckt.
 *
 * Bis hierher stammte alles aus dem Dateinamen. Das geht erstaunlich weit,
 * aber Namen luegen: eine Datei heisst "1080p" und ist eine hochskalierte DVD,
 * oder sie heisst gar nichts und ist 4K. Wer seine Sammlung nach dem Muster
 * "Film (2024).mkv" ablegt — so macht es Plex — hat im Namen ueberhaupt keine
 * Angabe.
 *
 * ffprobe beantwortet das aus der Datei selbst: Aufloesung, Codec, Laufzeit,
 * und welche Tonspuren in welcher Sprache vorliegen. Letzteres ist die
 * Voraussetzung dafuer, ueberhaupt nach Sprache aussuchen zu koennen.
 */
final class MediaInfo
{
    /**
     * Wie viel aus einer Datei gelesen wird, waechst mit den Versionen.
     *
     * Diese Nummer steht in jedem gespeicherten Satz mit drin. «Medienangaben
     * auffrischen» nimmt sich dann genau die Dateien vor, deren Satz aelter
     * ist — ohne dass jemand die Abfrage bei jeder Erweiterung nachziehen
     * muss. Vorher stand dort «wo die Bildrate fehlt»; beim naechsten neuen
     * Feld waere das stillschweigend falsch geworden.
     *
     * 1 = Aufloesung, Codec, Laufzeit, Tonsprachen (0.24)
     * 2 = Tonformat, Kanalaufbau, Bitraten, Bildrate, Farbraum, HDR (0.32)
     * 3 = Dolby-Vision-Profil (0.8.31)
     */
    public const LESERSTAND = 3;

    /**
     * @param list<array<string, mixed>> $tonspuren
     * @param list<string> $untertitel Sprachkuerzel, fuer den Sprachfilter
     * @param list<array<string, mixed>> $untertitelspuren mit Codec und Zwang
     */
    public function __construct(
        public readonly ?int $breite,
        public readonly ?int $hoehe,
        public readonly ?string $videoCodec,
        public readonly ?int $laufzeitSekunden,
        public readonly array $tonspuren = [],
        public readonly array $untertitel = [],
        public readonly ?int $bitrate = null,
        public readonly ?string $videoProfil = null,
        public readonly ?int $videoBitrate = null,
        public readonly ?float $bildrate = null,
        public readonly ?string $farbraum = null,
        public readonly ?string $hdr = null,
        public readonly array $untertitelspuren = [],
        // Das Dolby-Vision-Profil der Videospur, null ohne Dolby Vision.
        public readonly ?int $dolbyVision = null,
    ) {
    }

    /**
     * Dolby Vision ohne HDR10-Grundschicht: Profil 5.
     *
     * Das Bild liegt im IPT-Farbraum, nur ein Dolby-Vision-Decoder rechnet es
     * zurueck. Ein Fernseher ohne einen zeigt Gruen-Violett. Profil 7 und 8
     * tragen dagegen eine HDR10-Grundschicht, die jeder HDR-Fernseher
     * richtig zeigt.
     */
    public function nurDolbyVision(): bool
    {
        return $this->dolbyVision === 5;
    }

    /**
     * Der Handelsname einer Tonspur: «Dolby Digital Plus», «DTS-HD MA».
     *
     * ffprobe nennt den Codec technisch — eac3, truehd, dts. Damit kann
     * umgehen, wer die Kuerzel kennt; auf einer Seite, die den Film zeigt,
     * gehoert der Name hin, unter dem er verkauft wird.
     *
     * @param array<string, mixed> $spur
     */
    public static function tonName(array $spur): string
    {
        $codec  = mb_strtolower((string) ($spur['codec'] ?? ''));
        $profil = (string) ($spur['profil'] ?? '');

        $name = match ($codec) {
            'ac3'     => 'Dolby Digital',
            'eac3'    => 'Dolby Digital Plus',
            'truehd'  => 'Dolby TrueHD',
            'mlp'     => 'Dolby TrueHD',
            'dts'     => match (true) {
                str_contains($profil, 'MA')  => 'DTS-HD MA',
                str_contains($profil, 'HRA') => 'DTS-HD HR',
                str_contains($profil, 'ES')  => 'DTS-ES',
                str_contains($profil, 'X')   => 'DTS:X',
                default                      => 'DTS',
            },
            'aac'     => 'AAC',
            'flac'    => 'FLAC',
            'opus'    => 'Opus',
            'vorbis'  => 'Vorbis',
            'mp3'     => 'MP3',
            'mp2'     => 'MP2',
            default   => $codec === '' ? 'unbekannt' : strtoupper($codec),
        };

        if (str_starts_with($codec, 'pcm')) {
            $name = 'PCM';
        }

        // Atmos meldet ffprobe bei TrueHD nicht. Die meisten
        // Veroeffentlichungen schreiben es in den Spurtitel — das ist die
        // einzige Quelle, die es gibt, und deshalb wird sie benutzt.
        $hinweis  = $profil . ' ' . (string) ($spur['titel'] ?? '');
        $kanaele  = (int) ($spur['kanaele'] ?? 0);

        // Der Titel ist eine Behauptung, kein Befund. Uebernommen wird sie nur,
        // wenn sie technisch moeglich ist: Atmos gibt es bei TrueHD und
        // Dolby Digital Plus und nicht unter sechs Kanaelen. Ohne diese Sperre
        // wird aus einer Stereospur mit dem Titel «English Atmos» prompt
        // «Dolby Digital Atmos Stereo».
        $atmosMoeglich = in_array($codec, ['truehd', 'mlp', 'eac3'], true) && $kanaele >= 6;
        $dtsxMoeglich  = $codec === 'dts' && $kanaele >= 6;

        if ($atmosMoeglich && stripos($hinweis, 'atmos') !== false) {
            $name .= ' Atmos';
        } elseif ($dtsxMoeglich && (stripos($hinweis, 'dts:x') !== false || stripos($hinweis, 'dts-x') !== false)) {
            $name = 'DTS:X';
        }

        return $name;
    }

    /**
     * Aus sechs Kanaelen wird «5.1», aus «5.1(side)» ebenfalls.
     *
     * @param array<string, mixed> $spur
     */
    public static function kanalName(array $spur): ?string
    {
        $aufbau = (string) ($spur['aufbau'] ?? '');

        if ($aufbau !== '') {
            // ffprobe haengt die Anordnung an: «5.1(side)». Fuer die Anzeige
            // ist sie belanglos.
            $kurz = preg_replace('/\(.*\)$/', '', $aufbau) ?? $aufbau;

            return match (mb_strtolower($kurz)) {
                'mono'   => 'Mono',
                'stereo' => 'Stereo',
                default  => $kurz,
            };
        }

        return match ((int) ($spur['kanaele'] ?? 0)) {
            1       => 'Mono',
            2       => 'Stereo',
            6       => '5.1',
            7       => '6.1',
            8       => '7.1',
            0       => null,
            default => ((int) $spur['kanaele']) . ' Kanäle',
        };
    }

    /**
     * Eine Tonspur in einer Zeile: «Deutsch · Dolby Digital Plus 5.1 · 448 kbit/s».
     *
     * @param array<string, mixed> $spur
     */
    public static function tonZeile(array $spur): string
    {
        $teile = [];

        $sprache = (string) ($spur['sprache'] ?? '');
        $teile[] = $sprache === '' ? 'ohne Sprachangabe' : \App\Parser\Sprache::name($sprache);

        $format = self::tonName($spur);
        $kanal  = self::kanalName($spur);
        $teile[] = $kanal === null ? $format : $format . ' ' . $kanal;

        if (($spur['bitrate'] ?? null) !== null && (int) $spur['bitrate'] > 0) {
            $teile[] = round((int) $spur['bitrate'] / 1000) . ' kbit/s';
        }

        return implode(' · ', $teile);
    }

    /**
     * Die Aufloesung als Hoehe, wie sie die Qualitaetsstufen benutzen.
     *
     * Massgeblich ist die Hoehe, aber nicht blind: ein Breitbildfilm in 4K ist
     * oft 3840x1600, also nur 1600 hoch. Nach der Hoehe allein waere das
     * schlechter als 1080p, was offensichtlich falsch ist. Deshalb entscheidet
     * die Breite mit.
     */
    public function normierteHoehe(): ?int
    {
        if ($this->hoehe === null && $this->breite === null) {
            return null;
        }

        $hoehe  = $this->hoehe ?? 0;
        $breite = $this->breite ?? 0;

        return match (true) {
            $breite >= 3200 || $hoehe >= 2000 => 2160,
            $breite >= 1800 || $hoehe >= 1000 => 1080,
            $breite >= 1200 || $hoehe >= 700  => 720,
            $breite >= 900  || $hoehe >= 540  => 576,
            $breite > 0     || $hoehe > 0     => 480,
            default                           => null,
        };
    }

    /**
     * Alle Sprachen, die als Tonspur vorliegen.
     *
     * @return list<string>
     */
    public function sprachen(): array
    {
        $gefunden = [];

        foreach ($this->tonspuren as $spur) {
            if ($spur['sprache'] !== null && $spur['sprache'] !== '') {
                $gefunden[$spur['sprache']] = true;
            }
        }

        return array_keys($gefunden);
    }

    /**
     * Die drei Spalten, die eine Dateizeile aus den Angaben mitbekommt.
     *
     * Sie standen an zwei Stellen gleich: beim Einlesen eines Ordners und beim
     * Import eines Downloads. Zwei Fassungen derselben Umrechnung laufen
     * frueher oder spaeter auseinander, und dann steht in der Datenbank je
     * nach Herkunft etwas anderes.
     *
     * @return array{media_source: string, media_info: string|null, languages: string|null}
     */
    public static function spalten(?self $angaben): array
    {
        return [
            // Woher die Angaben stammen, gehoert dazu: aus dem Namen geraten
            // ist etwas anderes als aus der Datei gelesen.
            'media_source' => $angaben === null ? 'name' : 'ffprobe',
            'media_info'   => $angaben === null
                ? null
                : json_encode($angaben->alsArray(), JSON_UNESCAPED_UNICODE),
            'languages'    => $angaben === null || $angaben->sprachen() === []
                ? null
                : implode(',', $angaben->sprachen()),
        ];
    }

    /** @return array<string, mixed> */
    public function alsArray(): array
    {
        return [
            'breite'     => $this->breite,
            'hoehe'      => $this->hoehe,
            'codec'      => $this->videoCodec,
            'laufzeit'   => $this->laufzeitSekunden,
            'bitrate'    => $this->bitrate,
            'tonspuren'  => $this->tonspuren,
            'untertitel' => $this->untertitel,
            'videoprofil'      => $this->videoProfil,
            'videobitrate'     => $this->videoBitrate,
            'bildrate'         => $this->bildrate,
            'farbraum'         => $this->farbraum,
            'hdr'              => $this->hdr,
            'untertitelspuren' => $this->untertitelspuren,
            'dv'               => $this->dolbyVision,
            'leser'            => self::LESERSTAND,
        ];
    }

    /** @param array<string, mixed> $daten */
    public static function ausArray(array $daten): self
    {
        return new self(
            breite:           isset($daten['breite']) ? (int) $daten['breite'] : null,
            hoehe:            isset($daten['hoehe']) ? (int) $daten['hoehe'] : null,
            videoCodec:       isset($daten['codec']) ? (string) $daten['codec'] : null,
            laufzeitSekunden: isset($daten['laufzeit']) ? (int) $daten['laufzeit'] : null,
            tonspuren:        $daten['tonspuren'] ?? [],
            untertitel:       $daten['untertitel'] ?? [],
            bitrate:          isset($daten['bitrate']) ? (int) $daten['bitrate'] : null,
            videoProfil:      isset($daten['videoprofil']) ? (string) $daten['videoprofil'] : null,
            videoBitrate:     isset($daten['videobitrate']) ? (int) $daten['videobitrate'] : null,
            bildrate:         isset($daten['bildrate']) ? (float) $daten['bildrate'] : null,
            farbraum:         isset($daten['farbraum']) ? (string) $daten['farbraum'] : null,
            hdr:              isset($daten['hdr']) ? (string) $daten['hdr'] : null,
            untertitelspuren: $daten['untertitelspuren'] ?? [],
            dolbyVision:      isset($daten['dv']) ? (int) $daten['dv'] : null,
        );
    }
}
