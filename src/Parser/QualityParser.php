<?php

declare(strict_types=1);

namespace App\Parser;

use App\Domain\MediaType;
use App\Domain\Quality;

/**
 * Erkennt Quelle, Auflösung und Revision aus einem Release-Namen.
 *
 * Der Name zerfällt zuerst in Glieder: alles, was zwischen Punkten,
 * Leerzeichen, Bindestrichen, Unterstrichen und Klammern steht. Jedes Glied
 * wird im Wörterbuch der Szene-Kennungen nachgeschlagen. Kennungen aus
 * mehreren Gliedern («Blu-Ray», «WEB-DL», «H.264», «DTS-HD.MA») werden
 * wieder zusammengesetzt, zusammengezogene («UHDBDRip», «BDRemux») in ihre
 * Bausteine gelegt. Entschieden wird erst danach: unter mehreren Quellen
 * gewinnt die hochwertigste, die Qualität steht in einer Tabelle aus Quelle
 * und Stufe.
 *
 * Mehrdeutige Kürzel kommen auch in Titeln vor: «PAL», «TS», «CAM», «Web».
 * Sie zählen deshalb erst ab dem Anker, also ab der ersten eindeutigen
 * Kennung, dem Erscheinungsjahr oder der Folgenangabe. So bleibt
 * «Show.S25E21.Pay.Pal.1080p.WEB-DL» ein WEB-DL und wird keine DVD.
 *
 * Fehlt die Auflösung, gilt die Szeneregel: ohne Angabe ist ein Release SD.
 * Ausnahmen sind eine BluRay, die kein Rip ist (720p), und ein Remux (1080p).
 *
 * @phpstan-type Merkmal array{art: string, wert: string|int, eindeutig: bool}
 * @phpstan-type Glied array{text: string, klein: string, ab: int, bis: int, vor: string, merkmale: list<Merkmal>}
 */
final class QualityParser
{
    /**
     * Szene-Kennungen nach Art und Bedeutung. Kennungen aus mehreren Gliedern
     * stehen mit Leerzeichen: «web dl» trifft WEB-DL, WEB.DL und «Web DL».
     */
    private const KENNUNGEN = [
        'quelle' => [
            'bluray'    => ['bluray', 'blu ray', 'mbluray', 'bdmux', 'hddvd', 'hd dvd', 'uhd2bd', 'bd'],
            'bdrip'     => ['bdrip', 'brrip', 'bdlight'],
            'webdl'     => ['webdl', 'web dl', 'webhd', 'web', 'amazonhd', 'amazonsd', 'netflixhd', 'netflixuhd', 'maxdomehd'],
            'webrip'    => ['webrip', 'web rip', 'webmux', 'hdrip'],
            'hdtv'      => ['hdtv', 'hd tv', 'hdtvrip'],
            'sdtv'      => ['pdtv', 'sdtv', 'sd tv', 'tvrip', 'dsrip', 'satrip', 'dvbrip', 'dsr', 'dtv'],
            'dvd'       => ['dvd', 'dvdrip', 'xvidvd', 'ntsc', 'pal'],
            'dvdr'      => ['dvdr', 'dvd r', 'dvd5', 'dvd9'],
            'dvdscr'    => ['dvdscr', 'dvd scr', 'dvdscreener', 'screener', 'scr'],
            'cam'       => ['camrip', 'hdcam', 'hd cam', 'cam'],
            'ts'        => ['telesync', 'hdts', 'hd ts', 'tsrip', 'hdtsrip', 'pdvd', 'ts'],
            'tc'        => ['telecine', 'hdtc', 'hd tc', 'tc'],
            'workprint' => ['workprint', 'wp'],
        ],
        // Streamingdienste: was von dort kommt, ist ein WEB-DL
        'dienst' => [
            'web' => ['amzn', 'nf', 'dsnp', 'hmax', 'atvp', 'pcok', 'pmtp', 'hulu', 'itunes', 'it', 'joyn'],
        ],
        'zusatz' => [
            'remux'    => ['remux', 'rmx'],
            'disc'     => ['bdiso', 'bd25', 'bd50', 'bd66', 'bd100', 'bd 25', 'bd 50', 'bd 66', 'bd 100', 'brdisk', 'br disk', 'iso'],
            'komplett' => ['complete'],
            'rawhd'    => ['rawhd', 'raw hd'],
        ],
        // Stufen ohne Zeilenzahl; Zahlen wie 1080p erkennt deute()
        'stufe' => [
            2160 => ['uhd', '4k', '8k'],
            1080 => ['fhd'],
        ],
        'codec' => [
            'encoder' => ['x264', 'h264', 'x 264', 'h 264', 'x265', 'h265', 'x 265', 'h 265', 'hi10p', 'av1', 'vp9'],
            'sd'      => ['xvid', 'divx'],
            'hevc'    => ['hevc'],
            'scheibe' => ['avc', 'vc1', 'vc 1'],
            'mpeg2'   => ['mpeg2', 'mpeg 2'],
        ],
        // Ton; Kürzel mit Kanalzahl wie DDP5 erkennt deute()
        'ton' => [
            'dts'    => ['dts hd', 'dts hd ma', 'dts ma', 'dts x', 'dts es', 'dtsd'],
            'truehd' => ['true hd'],
            'atmos'  => ['dolby atmos'],
            'ac3'    => ['ac3d'],
            'line'   => ['line'],
        ],
        'sprache' => [
            'de'     => ['german', 'deutsch', 'ger'],
            'dl'     => ['dl', 'ml', 'dual'],
            'dub'    => ['dubbed', 'synced', 'md', 'ld'],
            'sub'    => ['subbed', 'subs', 'multisubs', 'hardsub', 'softsub'],
            'multi'  => ['multi'],
            'en'     => ['english', 'eng'],
            'fr'     => ['french', 'truefrench', 'vostfr', 'vff', 'vfq'],
            'it'     => ['italian', 'ita'],
            'es'     => ['spanish', 'castellano', 'latino'],
            'ja'     => ['japanese', 'jap'],
            'ko'     => ['korean', 'kor'],
            'ru'     => ['russian', 'rus'],
            'andere' => ['ukrainian', 'polish', 'dutch', 'flemish', 'nordic', 'swedish', 'danish', 'norwegian',
                'finnish', 'czech', 'hungarian', 'turkish', 'portuguese', 'chinese', 'hindi'],
        ],
        'fassung' => [
            'extended'   => ['extended', 'extended cut', 'extended edition', 'langfassung'],
            'uncut'      => ['uncut', 'uncensored', 'ungekuerzt', 'unrated'],
            'theatrical' => ['theatrical', 'theatrical cut', 'kinofassung'],
            'besonders'  => ['directors cut', 'director s cut', 'special edition', 'ultimate edition',
                'collectors edition', 'anniversary edition', 'limited edition', 'criterion collection',
                'open matte', 'imax'],
            'bearbeitet' => ['remastered', 'restored', 'regraded', 'upscaled', 'hybrid'],
            'vermerk'    => ['internal', 'retail', 'untouched', 'readnfo', 'nfofix', 'dirfix', 'subfix', 'syncfix', 'ws', 'fs'],
        ],
        'bild' => [
            'hdr' => ['hdr', 'hdr10', 'hdr10plus', 'hlg', 'sdr'],
            'dv'  => ['dovi', 'dolby vision', 'dv', 'fel', 'mel'],
            '3d'  => ['3d', 'sbs', 'hsbs', 'hou'],
            'hfr' => ['hfr'],
        ],
        // Nachbesserungen; «REAL» zählt nur großgeschrieben
        'revision' => [
            'proper' => ['proper'],
            'repack' => ['repack', 'rerip'],
            'real'   => ['real'],
        ],
        // Behälter in eckigen Klammern, vor allem bei Anime
        'behaelter' => [
            'datei' => ['mkv', 'mp4', 'avi'],
        ],
    ];

    /** Arten, deren Kennungen auch Wörter eines Titels sein können. */
    private const NIE_EINDEUTIG = ['dienst', 'sprache', 'fassung', 'revision', 'behaelter'];

    /** Einzelne Kennungen der übrigen Arten, die ebenso als gewöhnliches Wort vorkommen. */
    private const MEHRDEUTIG = [
        'bd', 'web', 'dsr', 'dtv', 'ntsc', 'pal', 'scr', 'cam', 'ts', 'tc', 'wp', 'rmx', 'iso', 'complete',
        '4k', '8k', 'line', 'dv', 'hlg', 'sdr', 'fel', 'mel', '3d', 'sbs', 'hsbs', 'hou', 'hfr',
    ];

    /** @var array<string, array{0: string, 1: string|int, 2: bool}>|null */
    private static ?array $woerterbuch = null;

    /** Bausteine zusammengezogener Kennungen; die Zahl mit p davor oder danach erkennt verbund(). */
    private const BAUSTEINE = ['bluray', 'remux', 'hddvd', 'hdtv', 'uhd', 'web', 'dvd', 'mux', 'iso', 'rip', 'bd', 'dl', 'hd', 'tv'];

    /** Bausteine, die nur in Kennungen vorkommen. Ein Verbund braucht mindestens einen davon. */
    private const NUR_TECHNIK = ['uhd', 'remux', 'mux', 'iso', 'rip', 'bd', 'dl'];

    /** Je höher, desto wertvoller die Quelle. Bei mehreren Angaben gewinnt die höchste. */
    private const RANG = [
        'bluray' => 12, 'bdrip' => 11, 'webdl' => 10, 'webrip' => 9, 'hdtv' => 8, 'dvdr' => 7,
        'dvd' => 6, 'sdtv' => 5, 'dvdscr' => 4, 'regional' => 3, 'tc' => 2, 'ts' => 1, 'cam' => 0,
        'workprint' => 0,
    ];

    /** Vorabfassungen und was aus ihnen bei Filmen wird. Bei Serien bleibt es SDTV. */
    private const VORAB = [
        'workprint' => Quality::Workprint, 'cam' => Quality::Cam, 'ts' => Quality::Telesync,
        'tc' => Quality::Telecine, 'dvdscr' => Quality::Dvdscr, 'regional' => Quality::Regional,
    ];

    /** Qualität je Quelle und Stufe. */
    private const TABELLE = [
        'bluray' => [2160 => Quality::Bluray2160p, 1080 => Quality::Bluray1080p, 720 => Quality::Bluray720p,
            576 => Quality::Bluray576p, 480 => Quality::Bluray480p],
        'remux'  => [2160 => Quality::Remux2160p, 1080 => Quality::Remux1080p, 720 => Quality::Bluray720p,
            576 => Quality::Bluray576p, 480 => Quality::Bluray480p],
        'webdl'  => [2160 => Quality::Webdl2160p, 1080 => Quality::Webdl1080p, 720 => Quality::Webdl720p,
            576 => Quality::Webdl480p, 480 => Quality::Webdl480p],
        'webrip' => [2160 => Quality::Webrip2160p, 1080 => Quality::Webrip1080p, 720 => Quality::Webrip720p,
            576 => Quality::Webrip480p, 480 => Quality::Webrip480p],
        'hdtv'   => [2160 => Quality::Hdtv2160p, 1080 => Quality::Hdtv1080p, 720 => Quality::Hdtv720p,
            576 => Quality::Hdtv480p, 480 => Quality::Hdtv480p],
    ];

    /**
     * Zerlegt einen Namen in Glieder und vermerkt an jedem, wofür es steht.
     *
     * @return list<Glied>
     */
    public function zerlege(string $name): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', $name, $treffer, PREG_OFFSET_CAPTURE);

        $glieder = [];
        $ende    = 0;

        foreach ($treffer[0] as [$text, $ab]) {
            $glieder[] = [
                'text'     => $text,
                'klein'    => mb_strtolower($text, 'UTF-8'),
                'ab'       => $ab,
                'bis'      => $ab + strlen($text),
                'vor'      => substr($name, $ende, $ab - $ende),
                'merkmale' => [],
            ];
            $ende = $ab + strlen($text);
        }

        $anzahl = count($glieder);
        $i      = 0;

        while ($i < $anzahl) {
            $laenge = 1;

            // Längste Folge zuerst: «DTS-HD.MA» vor «DTS-HD» vor «DTS».
            for ($l = min(3, $anzahl - $i); $l >= 2; $l--) {
                $wort = $this->folge($glieder, $i, $l);

                if ($wort !== null && isset(self::woerterbuch()[$wort])) {
                    $laenge = $l;
                    break;
                }
            }

            $merkmale = $laenge > 1
                ? [self::merkmal(self::woerterbuch()[(string) $this->folge($glieder, $i, $laenge)])]
                : $this->deute($glieder[$i]['klein']);

            for ($k = $i; $k < $i + $laenge; $k++) {
                $glieder[$k]['merkmale'] = $merkmale;
            }

            $i += $laenge;

            // Kanalzahlen hinter einer Tonangabe: «DDP5.1», «TrueHD.7.1», «AAC 2 0».
            if (($merkmale[0]['art'] ?? '') === 'ton') {
                while ($i < $anzahl && preg_match('/^\d$/', $glieder[$i]['klein']) === 1
                    && self::verbindbar($glieder[$i]['vor'])) {
                    $glieder[$i++]['merkmale'] = [['art' => 'ton', 'wert' => 'kanaele', 'eindeutig' => true]];
                }
            }
        }

        return $glieder;
    }

    /**
     * Ab welchem Glied mehrdeutige Kennungen zählen: die erste eindeutige
     * Kennung, eine Jahreszahl nach dem ersten Glied oder eine Folgenangabe.
     *
     * @param list<Glied> $glieder
     */
    public function anker(array $glieder, int $ab = 0): int
    {
        $anzahl = count($glieder);

        for ($i = $ab; $i < $anzahl; $i++) {
            $g = $glieder[$i];

            foreach ($g['merkmale'] as $m) {
                if ($m['eindeutig']) {
                    return $i;
                }
            }

            if ($i > $ab && preg_match('/^(?:18|19|20)\d\d$/', $g['klein']) === 1) {
                return $i;
            }

            if (preg_match('/^s\d{1,4}(?:e\d{1,4})*(?:v\d)?$|^\d{1,2}x\d{2,3}$/', $g['klein']) === 1
                || in_array($g['klein'], ['season', 'staffel', 'saison', 'stagione', 'temporada'], true)) {
                return $i;
            }
        }

        return $anzahl;
    }

    /**
     * Die Qualität aus bereits zerlegten Gliedern. Der ReleaseParser ruft das
     * mit den Gliedern ohne angehängte Repost-Vermerke auf.
     *
     * @param list<Glied> $glieder
     */
    public function ausGliedern(array $glieder, MediaType $mediaType, int $ab = 0): ParsedQuality
    {
        $anker = $this->anker($glieder, $ab);

        $eindeutig = [];
        $schwach   = [];
        $zusaetze  = [];
        $codecs    = [];
        $dienst    = false;
        $hoehe     = null;
        $stufe     = null;
        $version   = 1;
        $nachbesserung = 0;

        $letztes = count($glieder) - 1;
        $klammer = $this->klammern($glieder);

        foreach ($glieder as $i => $g) {
            if ($i < $ab) {
                continue;
            }

            // Versionen hängen oft an der Folgenangabe: S01E05v2, 07v2.
            if (preg_match('/^(?:s\d+e\d+|\d{1,4})v([2-9])$/', $g['klein'], $v) === 1) {
                $version = max($version, (int) $v[1]);
            }

            foreach ($g['merkmale'] as $m) {
                if (!$m['eindeutig'] && $i < $anker && !$klammer[$i]) {
                    continue;
                }

                switch ($m['art']) {
                    case 'quelle':
                        // «R5» ist eine Kinofassung, «-r2» am Schluss der Vermerk eines erneuten Uploads.
                        if ($m['wert'] === 'regional' && $i === $letztes) {
                            break;
                        }

                        if ($m['eindeutig']) {
                            $eindeutig[] = (string) $m['wert'];
                        } else {
                            $schwach[] = (string) $m['wert'];
                        }
                        break;
                    case 'dienst':
                        $dienst = true;
                        break;
                    case 'hoehe':
                        $hoehe ??= (int) $m['wert'];
                        break;
                    case 'stufe':
                        $stufe ??= (int) $m['wert'];
                        break;
                    case 'zusatz':
                        $zusaetze[(string) $m['wert']] = true;
                        break;
                    case 'codec':
                        $codecs[(string) $m['wert']] = true;
                        break;
                    case 'version':
                        $version = max($version, (int) $m['wert']);
                        break;
                    case 'revision':
                        if ($m['wert'] === 'real') {
                            $nachbesserung += $g['text'] === 'REAL' ? 1 : 0;
                        } elseif (is_int($m['wert'])) {
                            $version = max($version, $m['wert']);
                            $zusaetze['repack'] = true;
                        } else {
                            $zusaetze[(string) $m['wert']] = true;
                        }
                        break;
                }
            }
        }

        $revision = $version + $nachbesserung
            + (isset($zusaetze['proper']) ? 1 : 0)
            + (isset($zusaetze['repack']) ? 1 : 0);

        $quelle = self::hoechste($eindeutig) ?? self::hoechste($schwach) ?? ($dienst ? 'webdl' : null);
        $rip    = $quelle === 'bdrip';
        $quelle = $rip ? 'bluray' : $quelle;

        // Eine Scheibengröße oder ein Abbild sagt auch, woher es kommt.
        if ($quelle === null && isset($zusaetze['disc'])) {
            $quelle = 'bluray';
        }

        $encoder = isset($codecs['encoder']) || isset($codecs['sd']);

        // Ein Remux kommt immer von der Scheibe; ein DVD-Remux bleibt eine DVD.
        // Ohne das Wort ist es ebenfalls einer, wenn der Bildstrom unberührt
        // ist: «BluRay.AVC» oder «BluRay.HEVC» statt x264 oder x265.
        $remux = ($quelle === null || $quelle === 'bluray')
            && (isset($zusaetze['remux'])
                || ($quelle === 'bluray' && !$rip && !$encoder && !isset($zusaetze['disc'])
                    && !isset($zusaetze['komplett'])
                    && (isset($codecs['scheibe']) || isset($codecs['mpeg2']) || isset($codecs['hevc']))));
        if ($remux) {
            $quelle = 'bluray';
        }

        $erkannt = $hoehe ?? $stufe ?? 0;

        // Rohes Fernsehsignal: MPEG-2 so, wie es gesendet wurde.
        if (isset($zusaetze['rawhd']) || ($quelle === 'hdtv' && isset($codecs['mpeg2']) && !$encoder)) {
            return new ParsedQuality(Quality::RawHd, $revision, 'rawhd', 1080);
        }

        // Die ganze Scheibe: als Abbild oder Scheibengröße, oder «COMPLETE» ohne Encoder.
        if ($mediaType === MediaType::Movie && $quelle === 'bluray' && !$remux && !$rip
            && (isset($zusaetze['disc']) || (isset($zusaetze['komplett']) && !$encoder))) {
            return new ParsedQuality(Quality::BrDisk, $revision, 'bluray', 1080);
        }

        if ($quelle !== null && isset(self::VORAB[$quelle])) {
            $id = $mediaType === MediaType::Movie ? self::VORAB[$quelle] : Quality::Sdtv;

            return new ParsedQuality($id, $revision, $quelle, $erkannt);
        }

        if ($quelle === null && $erkannt > 0) {
            $quelle = 'webdl';
        }

        $id = match ($quelle) {
            null     => Quality::Unknown,
            'dvdr'   => Quality::DvdR,
            'dvd'    => Quality::Dvd,
            'sdtv'   => $erkannt >= 720 ? self::TABELLE['hdtv'][self::stufe($erkannt)] : Quality::Sdtv,
            'hdtv'   => $this->fernsehen($erkannt, $mediaType),
            default  => self::TABELLE[$remux ? 'remux' : $quelle][self::stufe(
                $erkannt > 0 ? $erkannt : $this->ohneAngabe($quelle, $remux, $rip, $codecs)
            )],
        };

        return new ParsedQuality($id, $revision, $quelle ?? 'unknown', $erkannt);
    }

    /**
     * Steht ein Glied in einer Klammer voller Technik? Das ist sie, wenn sie
     * eine eindeutige Kennung enthält («[BD 1080p FLAC]») oder nur aus
     * Kennungen besteht («[BD]»), auch wenn der Titel davor kein Jahr hat.
     *
     * @param list<Glied> $glieder
     * @return array<int, bool>
     */
    private function klammern(array $glieder): array
    {
        $block   = [];
        $stark   = [];
        $fremd   = [];
        $offen   = -1;
        $zaehler = 0;

        foreach ($glieder as $i => $g) {
            $vor = $g['vor'];

            if (strpbrk($vor, ')]}') !== false) {
                $offen = -1;
            }

            if (strpbrk($vor, '([{') !== false) {
                $offen = ++$zaehler;
            }

            $block[$i] = $offen;

            if ($offen < 0) {
                continue;
            }

            if ($g['merkmale'] === []) {
                $fremd[$offen] = true;
            }

            foreach ($g['merkmale'] as $m) {
                if ($m['eindeutig']) {
                    $stark[$offen] = true;
                }
            }
        }

        $ergebnis = [];

        foreach ($block as $i => $b) {
            $ergebnis[$i] = $b >= 0 && (isset($stark[$b]) || !isset($fremd[$b]));
        }

        return $ergebnis;
    }

    /**
     * HDTV ohne Zeilenzahl ist nach der Szeneregel SD. Mit 480p gibt es bei
     * Serien eine eigene Stufe, bei Filmen bleibt es SDTV.
     */
    private function fernsehen(int $hoehe, MediaType $mediaType): int
    {
        if ($hoehe === 0 || ($hoehe < 720 && $mediaType === MediaType::Movie)) {
            return Quality::Sdtv;
        }

        return self::TABELLE['hdtv'][self::stufe($hoehe)];
    }

    /** @param array<string, true> $codecs */
    private function ohneAngabe(string $quelle, bool $remux, bool $rip, array $codecs): int
    {
        return match (true) {
            $remux                  => 1080,
            isset($codecs['sd'])    => 480,
            $quelle === 'bluray'    => $rip ? 480 : 720,
            default                 => 480,
        };
    }

    /** Größte Stufe, die die Zeilenzahl erreicht; darunter bleibt es bei 480. */
    private static function stufe(int $hoehe): int
    {
        foreach ([2160, 1080, 720, 576] as $stufe) {
            if ($hoehe >= $stufe) {
                return $stufe;
            }
        }

        return 480;
    }

    /** @param list<string> $quellen */
    private static function hoechste(array $quellen): ?string
    {
        $beste = null;

        foreach ($quellen as $q) {
            if ($beste === null || self::RANG[$q] > self::RANG[$beste]) {
                $beste = $q;
            }
        }

        return $beste;
    }

    /**
     * Das Wörterbuch als Nachschlagetabelle: Kennung => [Art, Bedeutung, eindeutig].
     *
     * @return array<string, array{0: string, 1: string|int, 2: bool}>
     */
    private static function woerterbuch(): array
    {
        if (self::$woerterbuch === null) {
            $buch = [];

            foreach (self::KENNUNGEN as $art => $bedeutungen) {
                foreach ($bedeutungen as $wert => $woerter) {
                    foreach ($woerter as $wort) {
                        $buch[$wort] = [$art, $wert, !in_array($art, self::NIE_EINDEUTIG, true)
                            && !in_array($wort, self::MEHRDEUTIG, true)];
                    }
                }
            }

            self::$woerterbuch = $buch;
        }

        return self::$woerterbuch;
    }

    /**
     * Deutet ein einzelnes Glied: Wörterbuch, dann Zahlenformen, dann
     * zusammengezogene Kennungen.
     *
     * @return list<Merkmal>
     */
    private function deute(string $klein): array
    {
        if (isset(self::woerterbuch()[$klein])) {
            return [self::merkmal(self::woerterbuch()[$klein])];
        }

        // «1080p», «1080i», «2160p60», auch heruntergerechnet: «4Kto1080p».
        if (preg_match('/^(?:(?:4k|2160p)to)?(\d{3,4})[pi](?:\d{2,3})?$/', $klein, $m) === 1 && (int) $m[1] >= 240) {
            return [['art' => 'hoehe', 'wert' => (int) $m[1], 'eindeutig' => true]];
        }

        // Bildmaße: nach der Breite, denn 1920x800 ist ein 1080p-Film im Breitbild.
        if (preg_match('/^(\d{3,4})x(\d{3,4})$/', $klein, $m) === 1) {
            $breite = (int) $m[1];
            $hoehe  = match (true) {
                $breite >= 3000 => 2160,
                $breite >= 1600 => 1080,
                $breite >= 1100 => 720,
                default         => (int) $m[2],
            };

            return [['art' => 'hoehe', 'wert' => $hoehe, 'eindeutig' => true]];
        }

        if (preg_match('/^(?:ddp?|e?ac3|aac|dts|truehd|atmos|flac|opus|l?pcm|mp3)(\d{1,2})?$/', $klein, $m) === 1) {
            return [['art' => 'ton', 'wert' => $klein, 'eindeutig' => $klein !== 'dd']];
        }

        if (preg_match('/^(?:repack|rerip)([2-9])$/', $klein, $m) === 1) {
            return [['art' => 'revision', 'wert' => (int) $m[1], 'eindeutig' => false]];
        }

        if (preg_match('/^v([2-9])$/', $klein, $m) === 1) {
            return [['art' => 'version', 'wert' => (int) $m[1], 'eindeutig' => false]];
        }

        if (preg_match('/^(?:8|10|12)bits?$/', $klein) === 1 || preg_match('/^p[578]$/', $klein) === 1) {
            return [['art' => 'bild', 'wert' => $klein, 'eindeutig' => false]];
        }

        // Mehrere Scheiben als Abbild: «2xDVD9», «2DVD5», «MDVDR».
        if (preg_match('/^(?:\d+x?)?m?dvd(?:r|5|9)$/', $klein) === 1) {
            return [['art' => 'quelle', 'wert' => 'dvdr', 'eindeutig' => true]];
        }

        if (preg_match('/^r[1-9]$/', $klein) === 1) {
            return [['art' => 'quelle', 'wert' => 'regional', 'eindeutig' => false]];
        }

        return $this->verbund($klein);
    }

    /**
     * Zusammengezogene Kennungen wie «UHDBDRip», «BDRemux» oder «BD2160p».
     * Nur wenn das Glied restlos aus Bausteinen besteht und mindestens einer
     * davon nur in Kennungen vorkommt; «Webcam» bleibt ein Wort.
     *
     * @return list<Merkmal>
     */
    private function verbund(string $klein): array
    {
        if (strlen($klein) < 4 || preg_match('/^[a-z0-9]+$/', $klein) !== 1) {
            return [];
        }

        $teile = self::bausteine($klein);

        if ($teile === null || count($teile) < 2 || array_intersect($teile, self::NUR_TECHNIK) === []
            && preg_grep('/^\d{3,4}p$/', $teile) === []) {
            return [];
        }

        $hat = static fn (string $t): bool => in_array($t, $teile, true);
        $merkmale = [];

        $quelle = match (true) {
            $hat('bd') || $hat('bluray') || $hat('hddvd') => $hat('rip') ? 'bdrip' : 'bluray',
            $hat('web')                  => $hat('rip') ? 'webrip' : 'webdl',
            $hat('hdtv') || ($hat('tv') && ($hat('hd') || $hat('uhd'))) => 'hdtv',
            $hat('dvd')                  => 'dvd',
            $hat('hd') && $hat('rip')    => 'webrip',
            default                      => null,
        };

        if ($quelle !== null) {
            $merkmale[] = ['art' => 'quelle', 'wert' => $quelle, 'eindeutig' => true];
        }

        if ($hat('remux')) {
            $merkmale[] = ['art' => 'zusatz', 'wert' => 'remux', 'eindeutig' => true];
        }

        if ($hat('iso')) {
            $merkmale[] = ['art' => 'zusatz', 'wert' => 'disc', 'eindeutig' => true];
        }

        foreach ($teile as $t) {
            if (preg_match('/^(\d{3,4})p$/', $t, $m) === 1) {
                $merkmale[] = ['art' => 'hoehe', 'wert' => (int) $m[1], 'eindeutig' => true];
            }
        }

        if ($hat('uhd')) {
            $merkmale[] = ['art' => 'stufe', 'wert' => 2160, 'eindeutig' => true];
        }

        return $merkmale;
    }

    /**
     * Zerlegt ein Glied restlos in Bausteine, längste zuerst.
     *
     * @return list<string>|null
     */
    private static function bausteine(string $rest): ?array
    {
        if ($rest === '') {
            return [];
        }

        if (preg_match('/^\d{3,4}p/', $rest, $m) === 1) {
            $weiter = self::bausteine(substr($rest, strlen($m[0])));

            return $weiter === null ? null : [$m[0], ...$weiter];
        }

        foreach (self::BAUSTEINE as $b) {
            if (str_starts_with($rest, $b)) {
                $weiter = self::bausteine(substr($rest, strlen($b)));

                if ($weiter !== null) {
                    return [$b, ...$weiter];
                }
            }
        }

        return null;
    }

    /**
     * Die Glieder $i bis $i+$laenge-1 als Wort mit Leerzeichen, sofern sie
     * nur durch Punkt, Bindestrich, Leerzeichen oder Unterstrich getrennt sind.
     *
     * @param list<Glied> $glieder
     */
    private function folge(array $glieder, int $i, int $laenge): ?string
    {
        $teile = [$glieder[$i]['klein']];

        for ($k = $i + 1; $k < $i + $laenge; $k++) {
            if (!self::verbindbar($glieder[$k]['vor'])) {
                return null;
            }
            $teile[] = $glieder[$k]['klein'];
        }

        return implode(' ', $teile);
    }

    private static function verbindbar(string $trenner): bool
    {
        return $trenner !== '' && strlen($trenner) <= 2 && strspn($trenner, '.-_ \'+') === strlen($trenner);
    }

    /**
     * @param array{0: string, 1: string|int, 2: bool} $eintrag
     * @return Merkmal
     */
    private static function merkmal(array $eintrag): array
    {
        return ['art' => $eintrag[0], 'wert' => $eintrag[1], 'eindeutig' => $eintrag[2]];
    }
}
