<?php

declare(strict_types=1);

namespace App\Media;

/**
 * Ruft ffprobe auf und macht aus seiner Antwort ein MediaInfo.
 *
 * Getrennt von MediaInfo, damit sich die Auswertung ohne ffprobe pruefen
 * laesst: der Leser bekommt die Antwort, das Wertobjekt kennt nur Zahlen.
 *
 * Ohne ffprobe faellt alles auf den Dateinamen zurueck. Das ist kein Fehler,
 * nur weniger genau — und die Oberflaeche sagt, woher die Angabe stammt.
 */
final class MediaInfoReader
{
    public function __construct(private readonly Ffprobe $ffprobe)
    {
    }

    public function lies(string $datei): ?MediaInfo
    {
        $programm = $this->ffprobe->pfad();

        if ($programm === null || !is_file($datei)) {
            return null;
        }

        $ausgabe = $this->ffprobe->rufAuf($programm, [
            '-v', 'error',
            '-print_format', 'json',
            '-show_format',
            '-show_streams',
            $datei,
        ]);

        return $ausgabe === null ? null : $this->auswerten($ausgabe);
    }

    /**
     * Die Spuren einer Datei, wie ffprobe sie nennt: Nummer, Art, Sprache,
     * Kennzeichen. Fuer die Spurenwahl, die mit den Nummern arbeitet.
     *
     * @return list<array<string, mixed>>|null
     */
    public function spuren(string $datei): ?array
    {
        $programm = $this->ffprobe->pfad();

        if ($programm === null || !is_file($datei)) {
            return null;
        }

        $ausgabe = $this->ffprobe->rufAuf($programm, ['-v', 'error', '-print_format', 'json', '-show_streams', $datei]);
        $beginn  = $ausgabe === null ? false : strpos($ausgabe, '{');
        $daten   = $beginn === false ? null : json_decode(substr((string) $ausgabe, $beginn), true);

        return is_array($daten) && is_array($daten['streams'] ?? null) ? array_values($daten['streams']) : null;
    }

    /**
     * Wertet die JSON-Antwort von ffprobe aus.
     *
     * Oeffentlich, damit sich die Auswertung ohne ffprobe pruefen laesst.
     */
    public function auswerten(string $ausgabe): ?MediaInfo
    {
        // ffprobe schreibt Warnungen manchmal vor das JSON. Ab der ersten
        // geschweiften Klammer lesen statt am Anfang zu scheitern.
        $beginn = strpos($ausgabe, '{');

        if ($beginn === false) {
            return null;
        }

        $daten = json_decode(substr($ausgabe, $beginn), true);

        if (!is_array($daten)) {
            return null;
        }

        $video      = null;
        $tonspuren  = [];
        $untertitel = [];
        $untertitelspuren = [];

        foreach ($daten['streams'] ?? [] as $spur) {
            $art = $spur['codec_type'] ?? '';

            if ($art === 'video' && $video === null) {
                // Eingebettete Bilder sind auch Videospuren. Sie haben keine
                // Bildrate und wuerden sonst als Aufloesung des Films gelten.
                if (in_array($spur['codec_name'] ?? '', ['mjpeg', 'png', 'bmp', 'gif'], true)) {
                    continue;
                }

                $video = $spur;
                continue;
            }

            if ($art === 'audio') {
                $tonspuren[] = [
                    'sprache' => $this->sprache($spur),
                    'codec'   => isset($spur['codec_name']) ? (string) $spur['codec_name'] : null,
                    'kanaele' => isset($spur['channels']) ? (int) $spur['channels'] : null,
                    // Ab 0.32.0 mitgelesen. Ohne diese Angaben liess sich
                    // «Deutsch» sagen, aber nicht, ob es Stereo aus einer DVD
                    // oder TrueHD 7.1 ist — und genau das ist die Frage, wenn
                    // man zwei Fassungen desselben Films vergleicht.
                    'profil'  => isset($spur['profile']) ? (string) $spur['profile'] : null,
                    'aufbau'  => isset($spur['channel_layout']) ? (string) $spur['channel_layout'] : null,
                    'bitrate' => isset($spur['bit_rate']) ? (int) $spur['bit_rate'] : null,
                    'takt'    => isset($spur['sample_rate']) ? (int) $spur['sample_rate'] : null,
                    // Der Titel der Spur ist die einzige verlaessliche Quelle
                    // fuer Atmos: ffprobe meldet es bei TrueHD nicht, und die
                    // meisten Veroeffentlichungen schreiben es in den Titel.
                    'titel'   => isset($spur['tags']['title']) ? (string) $spur['tags']['title'] : null,
                    'standard' => (int) ($spur['disposition']['default'] ?? 0) === 1,
                ];

                continue;
            }

            if ($art === 'subtitle') {
                $sprache = $this->sprache($spur);

                if ($sprache !== null) {
                    $untertitel[] = $sprache;
                }

                $untertitelspuren[] = [
                    'sprache'   => $sprache,
                    'codec'     => isset($spur['codec_name']) ? (string) $spur['codec_name'] : null,
                    'erzwungen' => (int) ($spur['disposition']['forced'] ?? 0) === 1,
                ];
            }
        }

        $laufzeit = $daten['format']['duration'] ?? $video['duration'] ?? null;
        $bitrate  = $daten['format']['bit_rate'] ?? null;
        $dv       = $this->dolbyVision($video);

        return new MediaInfo(
            breite:           isset($video['width']) ? (int) $video['width'] : null,
            hoehe:            isset($video['height']) ? (int) $video['height'] : null,
            videoCodec:       isset($video['codec_name']) ? (string) $video['codec_name'] : null,
            laufzeitSekunden: $laufzeit === null ? null : (int) round((float) $laufzeit),
            tonspuren:        $tonspuren,
            untertitel:       array_values(array_unique($untertitel)),
            bitrate:          $bitrate === null ? null : (int) $bitrate,
            videoProfil:      isset($video['profile']) ? (string) $video['profile'] : null,
            // Bei Matroska steht die Bitrate der Videospur oft nicht drin;
            // dann bleibt nur die der ganzen Datei, und die ist eine
            // brauchbare Naeherung, weil das Bild den Loewenanteil ausmacht.
            videoBitrate:     isset($video['bit_rate']) ? (int) $video['bit_rate'] : null,
            bildrate:         $this->bildrate($video),
            farbraum:         isset($video['pix_fmt']) ? (string) $video['pix_fmt'] : null,
            hdr:              $dv === 5 ? 'Dolby Vision 5' : $this->hdr($video),
            untertitelspuren: $untertitelspuren,
            dolbyVision:      $dv,
        );
    }

    /**
     * Das Dolby-Vision-Profil, wie ffprobe es aus dem Konfigurationsdatensatz
     * der Spur liest (Matroska: BlockAdditionMapping, MP4: dvcC/dvvC).
     *
     * Fehlt der Datensatz, verraet sich Profil 5 noch an der Matrix: IPT-PQ-C2
     * statt BT.2020. Neuere ffmpeg-Staende melden sie als «ipt-c2».
     *
     * @param array<string, mixed>|null $video
     */
    private function dolbyVision(?array $video): ?int
    {
        foreach ($video['side_data_list'] ?? [] as $eintrag) {
            if (is_array($eintrag)
                && ($eintrag['side_data_type'] ?? '') === 'DOVI configuration record'
                && isset($eintrag['dv_profile'])) {
                return (int) $eintrag['dv_profile'];
            }
        }

        return str_starts_with((string) ($video['color_space'] ?? ''), 'ipt') ? 5 : null;
    }

    /**
     * Bilder je Sekunde aus dem Bruch, den ffprobe liefert («25/1», «24000/1001»).
     */
    private function bildrate(?array $video): ?float
    {
        $roh = $video['r_frame_rate'] ?? null;

        if (!is_string($roh) || !str_contains($roh, '/')) {
            return null;
        }

        [$zaehler, $nenner] = array_map('floatval', explode('/', $roh, 2));

        return $nenner > 0.0 ? round($zaehler / $nenner, 3) : null;
    }

    /**
     * HDR erkennt man an der Uebertragungsfunktion, nicht am Dateinamen.
     * smpte2084 ist HDR10 und Dolby Vision, arib-std-b67 ist HLG.
     */
    private function hdr(?array $video): ?string
    {
        return match ($video['color_transfer'] ?? null) {
            'smpte2084'     => 'HDR10',
            'arib-std-b67'  => 'HLG',
            default         => null,
        };
    }

    /**
     * Die Sprache einer Spur.
     *
     * ffprobe liefert sie meist dreibuchstabig nach ISO 639-2 ("ger"), Foyer
     * rechnet zweibuchstabig ("de"). Umgesetzt werden die haeufigen; alles
     * andere bleibt, wie es ist, statt verloren zu gehen.
     *
     * @param array<string, mixed> $spur
     */
    private function sprache(array $spur): ?string
    {
        $roh = mb_strtolower(trim((string) ($spur['tags']['language'] ?? '')));

        if ($roh === '' || $roh === 'und' || $roh === 'unknown') {
            return null;
        }

        return self::kuerzel($roh);
    }

    /**
     * Ein Sprachkuerzel nach ISO 639-2 als das zweibuchstabige, mit dem Foyer
     * rechnet und das TMDB als Originalsprache nennt. Auch fuer die
     * Spurenwahl, damit beide dasselbe meinen.
     *
     * Aufgefuehrt sind die Sprachen, bei denen die ersten beiden Buchstaben
     * nicht das Kuerzel sind: «gre» ist «el», nicht «gr», und «est» ist
     * Estnisch, nicht Spanisch. Sonst entfernte die Spurenwahl die Tonspur in
     * der Originalsprache, weil sie sie nicht wiedererkennt.
     */
    public static function kuerzel(string $roh): string
    {
        $roh = mb_strtolower(trim($roh));

        return [
            'ger' => 'de', 'deu' => 'de',
            'eng' => 'en',
            'fre' => 'fr', 'fra' => 'fr',
            'spa' => 'es', 'ita' => 'it', 'jpn' => 'ja', 'kor' => 'ko',
            'dut' => 'nl', 'nld' => 'nl', 'dan' => 'da', 'swe' => 'sv',
            'nor' => 'no', 'nob' => 'no', 'nno' => 'no', 'pol' => 'pl', 'rus' => 'ru', 'por' => 'pt',
            'cze' => 'cs', 'ces' => 'cs', 'tur' => 'tr', 'chi' => 'zh', 'zho' => 'zh', 'yue' => 'zh',
            'gre' => 'el', 'ell' => 'el', 'est' => 'et', 'rum' => 'ro', 'ron' => 'ro',
            'slo' => 'sk', 'slk' => 'sk', 'bul' => 'bg', 'per' => 'fa', 'fas' => 'fa',
            'ice' => 'is', 'isl' => 'is', 'ind' => 'id', 'lav' => 'lv', 'lit' => 'lt',
            'alb' => 'sq', 'sqi' => 'sq', 'arm' => 'hy', 'hye' => 'hy', 'baq' => 'eu', 'eus' => 'eu',
            'geo' => 'ka', 'kat' => 'ka', 'mac' => 'mk', 'mkd' => 'mk', 'may' => 'ms', 'msa' => 'ms',
            'wel' => 'cy', 'cym' => 'cy', 'bur' => 'my', 'mya' => 'my', 'tib' => 'bo', 'bod' => 'bo',
            'gle' => 'ga', 'mal' => 'ml', 'mar' => 'mr', 'kan' => 'kn', 'ben' => 'bn', 'bos' => 'bs',
            'kaz' => 'kk', 'khm' => 'km', 'lao' => 'lo', 'mon' => 'mn', 'tgl' => 'tl', 'fil' => 'tl',
        ][$roh] ?? (mb_strlen($roh) === 2 ? $roh : mb_substr($roh, 0, 2));
    }
}
