<?php

declare(strict_types=1);

namespace App\Parser;

use App\Domain\MediaType;

/**
 * Zerlegt einen Release-Namen in Titel, Jahr, Staffel und Folge.
 *
 * Grundlage sind die Glieder des QualityParser samt dem, was er an ihnen
 * erkannt hat. Ein Release-Name hat drei Teile: vorn der Titel, dann eine
 * Folgenangabe oder das Jahr, hinten Technik und Gruppe. Gelesen wird von
 * beiden Enden her:
 *
 * - Hinten fallen zuerst Vermerke weg, die Indexer und Upload-Werkzeuge
 *   anhängen («-r2», «-Obfuscated»), und Klammern ohne Technik darin. Die
 *   Gruppe ist dann, was hinter der letzten Kennung steht.
 * - Vorn steht bei Anime die Untergruppe in eckigen Klammern, bei
 *   Dateinamen mancher Gruppen deren Kürzel: «gruppe-the.odd.sock…».
 * - Dazwischen wird die erste Folgenangabe gesucht: S01E05, 1x05, S01,
 *   «Staffel 2», ein Sendedatum oder bei Anime die laufende Nummer. Gibt es
 *   eine, ist es eine Serie und der Titel endet davor.
 * - Sonst ist es ein Film. Der Titel endet vor dem Erscheinungsjahr, ohne
 *   Jahr vor der ersten eindeutigen Kennung; Sprach- und Fassungsangaben
 *   am Titelende («German.DL», «Extended») fallen weg.
 *
 * @phpstan-import-type Glied from QualityParser
 */
final class ReleaseParser
{
    /** «Staffel» in den Sprachen, die in Release-Namen vorkommen. */
    private const STAFFEL = ['staffel', 'season', 'saison', 'stagione', 'temporada', 'seizoen'];

    /** «Folge», ausgeschrieben oder abgekürzt. */
    private const FOLGE = ['folge', 'episode', 'episodio', 'ep'];

    /** Vermerke, die hinten angehängt werden und weder Titel noch Gruppe sind. */
    private const ANHAENGSEL = ['obfuscated', 'repost', 'rp', 'postbot', 'xpost', 'scrambled', 'asrequested'];

    /** Endungen von Dateinamen. Nur kleingeschrieben: «.TS» am Ende ist eine Quelle. */
    private const ENDUNGEN = ['mkv', 'mp4', 'm4v', 'avi', 'mov', 'wmv', 'mpg', 'mpeg', 'ts', 'm2ts', 'webm', 'iso', 'nzb'];

    /** Wörter, die vorn nie ein Gruppenkürzel sind. */
    private const ARTIKEL = ['the', 'a', 'an', 'der', 'die', 'das', 'le', 'la', 'les', 'el', 'il'];

    public function __construct(private readonly QualityParser $qualityParser = new QualityParser())
    {
    }

    public function parse(string $releaseTitle): ?ParsedRelease
    {
        $name = $this->normalise($releaseTitle);

        if ($name === '') {
            return null;
        }

        $glieder = $this->qualityParser->zerlege($name);
        [$glieder, $klammerGruppe] = $this->ohneAnhang($glieder);

        if ($glieder === []) {
            return null;
        }

        // Vorn: Untergruppe in eckigen Klammern.
        $ab = 0;
        $untergruppe = null;

        if (str_starts_with($name, '[')) {
            $zu = $this->klammerEnde($glieder);

            if ($zu !== null && $zu < count($glieder)) {
                $untergruppe = $this->text($name, $glieder, 0, $zu);
                $ab = $zu;
            }
        }

        $gruppe = $this->gruppeHinten($name, $glieder, $ab);
        $ende   = $gruppe === null ? count($glieder) : $gruppe[1];

        // Vorn: Kürzel einer Gruppe in Dateinamen, sofern hinten keine steht.
        $kuerzel = null;
        if ($gruppe === null && $klammerGruppe === null && $ab === 0 && $this->hatKuerzelVorn($glieder)) {
            $kuerzel = $glieder[0]['text'];
            $ab = 1;
        }

        // Rangfolge: «-Gruppe» hinten, dann «[Gruppe]» am Schluss, dann die
        // letzte Angabe in einer Technik-Klammer, das Kürzel vorn, die Untergruppe.
        $gruppenname = $gruppe !== null && $gruppe[2]
            ? $gruppe[0]
            : $klammerGruppe ?? $gruppe[0] ?? $kuerzel ?? $untergruppe;
        $folge = $this->folgenangabe($glieder, $ab, $ende, $untergruppe !== null);

        if ($folge !== null) {
            return $this->serie($releaseTitle, $name, $glieder, $ab, $folge, $gruppenname);
        }

        return $this->film($releaseTitle, $name, $glieder, $ab, $ende, $gruppenname);
    }

    /**
     * @param list<Glied> $glieder
     * @param array{start: int, staffel: ?int, folgen: list<int>, absolut: ?int, datum: ?string, ganz: bool} $folge
     */
    private function serie(string $original, string $name, array $glieder, int $ab, array $folge, ?string $gruppe): ParsedRelease
    {
        [$titel, $jahr] = $this->splitYear($this->cleanTitle($this->text($name, $glieder, $ab, $folge['start'])));

        return new ParsedRelease(
            originalTitle:  $original,
            mediaType:      MediaType::Series,
            title:          $titel,
            cleanTitle:     $this->normaliseForMatching($titel),
            year:           $jahr,
            seasonNumber:   $folge['staffel'],
            episodeNumbers: $folge['folgen'],
            absoluteNumber: $folge['absolut'],
            airDate:        $folge['datum'],
            releaseGroup:   $gruppe,
            fullSeason:     $folge['ganz'],
            quality:        $this->qualityParser->ausGliedern($glieder, MediaType::Series, $ab),
        );
    }

    /** @param list<Glied> $glieder */
    private function film(string $original, string $name, array $glieder, int $ab, int $ende, ?string $gruppe): ?ParsedRelease
    {
        // Wo die Technik beginnt: die erste eindeutige Kennung.
        $technik = $ende;
        for ($i = $ab; $i < $ende; $i++) {
            if ($this->eindeutig($glieder[$i])) {
                $technik = $i;
                break;
            }
        }

        // Das Jahr ist die letzte Jahreszahl vor der Technik, aber nie das
        // erste Wort: «1921.2019», «Space.Walker.2049.2017», «2015.2009».
        $jahr = null;
        $bis  = $technik;
        for ($i = $technik - 1; $i > $ab; $i--) {
            if ($this->istJahr($glieder[$i]['klein'])) {
                $jahr = (int) $glieder[$i]['klein'];
                $bis  = $i;
                break;
            }
        }

        // Am Titelende stehen vor dem Jahr allenfalls Fassungen
        // («Movie.EXTENDED.2011»), ohne Jahr auch Sprachen und Vertonung
        // («Cabs.2.German.DL»). «The.Quiet.German.2006» behält sein German.
        while ($bis - $ab > 1 && $this->beiwort($glieder[$bis - 1], $jahr !== null)) {
            $bis--;
        }

        // Ein Jahr erst hinter der Technik zählt noch, nur der Titel endet früher.
        for ($i = $technik; $jahr === null && $i < $ende; $i++) {
            if ($this->istJahr($glieder[$i]['klein'])) {
                $jahr = (int) $glieder[$i]['klein'];
            }
        }

        $titel = $this->cleanTitle($this->text($name, $glieder, $ab, $bis));

        if ($titel === '') {
            return null;
        }

        return new ParsedRelease(
            originalTitle: $original,
            mediaType:     MediaType::Movie,
            title:         $titel,
            cleanTitle:    $this->normaliseForMatching($titel),
            year:          $jahr,
            releaseGroup:  $gruppe,
            quality:       $this->qualityParser->ausGliedern($glieder, MediaType::Movie, $ab),
        );
    }

    /**
     * Sucht von vorn die erste Folgenangabe.
     *
     * @param list<Glied> $glieder
     * @return array{start: int, staffel: ?int, folgen: list<int>, absolut: ?int, datum: ?string, ganz: bool}|null
     */
    private function folgenangabe(array $glieder, int $ab, int $ende, bool $anime): ?array
    {
        // Eine laufende Nummer mit « - » davor hängt sich an eine spätere
        // Staffelangabe an («[Gruppe] Titel - 07 (S01E07)»); die beste
        // Kandidatin überhaupt gilt, wenn sonst nichts kommt.
        $absolut  = null;
        $kandidat = null;

        for ($i = $ab; $i < $ende; $i++) {
            $k = $glieder[$i]['klein'];
            $naechstes = $glieder[$i + 1]['klein'] ?? '';

            // S01E05, S01E05E06, S01E05-E07
            if (preg_match('/^s(\d{1,4})e(\d{1,4})((?:e\d{1,4})*)(?:v\d)?$/', $k, $m) === 1) {
                $folgen = [(int) $m[2]];
                preg_match_all('/e(\d{1,4})/', $m[3], $weitere);
                foreach ($weitere[1] as $n) {
                    $folgen[] = (int) $n;
                }

                return $this->treffer($i, (int) $m[1], $this->fortsetzung($glieder, $i + 1, $ende, $folgen, (int) $m[1]), $absolut);
            }

            // 1x05, 1x05-1x06
            if (preg_match('/^(\d{1,2})x(\d{2,3})$/', $k, $m) === 1) {
                return $this->treffer($i, (int) $m[1], $this->fortsetzung($glieder, $i + 1, $ende, [(int) $m[2]], (int) $m[1]), $absolut);
            }

            // S01 allein: ganze Staffel, es sei denn, die Folge steht im nächsten Glied (S01.E05).
            if (preg_match('/^s(\d{1,2}|(?:19|20)\d\d)$/', $k, $m) === 1
                || ($k === 's' && preg_match('/^\d{1,2}$/', $naechstes) === 1 && $glieder[$i + 1]['vor'] === ' ')) {
                $staffel = (int) ($m[1] ?? $naechstes);
                $weiter  = $i + (isset($m[1]) ? 1 : 2);

                if (isset($glieder[$weiter]) && $weiter < $ende
                    && preg_match('/^e(\d{1,4})((?:e\d{1,4})*)$/', $glieder[$weiter]['klein'], $e) === 1) {
                    $folgen = [(int) $e[1]];
                    preg_match_all('/e(\d{1,4})/', $e[2], $weitere);
                    foreach ($weitere[1] as $n) {
                        $folgen[] = (int) $n;
                    }

                    return $this->treffer($i, $staffel, $this->fortsetzung($glieder, $weiter + 1, $ende, $folgen, $staffel), $absolut);
                }

                return $this->treffer($i, $staffel, [], $absolut);
            }

            // «Staffel 2», «Season.1», «Saison 3», auch «Season4»
            $staffel = null;
            $weiter  = $i + 1;
            if (in_array($k, self::STAFFEL, true) && preg_match('/^\d{1,2}$/', $naechstes) === 1 && $i > $ab) {
                $staffel = (int) $naechstes;
                $weiter  = $i + 2;
            } elseif (preg_match('/^(' . implode('|', self::STAFFEL) . ')(\d{1,2})$/', $k, $m) === 1 && $i > $ab) {
                $staffel = (int) $m[2];
            }

            if ($staffel !== null) {
                $folgen = [];
                $wort   = $glieder[$weiter]['klein'] ?? '';

                if ($weiter + 1 < $ende && in_array($wort, self::FOLGE, true)
                    && preg_match('/^\d{1,3}$/', $glieder[$weiter + 1]['klein']) === 1) {
                    $folgen = $this->fortsetzung($glieder, $weiter + 2, $ende, [(int) $glieder[$weiter + 1]['klein']], $staffel);
                } elseif ($weiter < $ende && preg_match('/^e(\d{1,3})$/', $wort, $e) === 1) {
                    $folgen = $this->fortsetzung($glieder, $weiter + 1, $ende, [(int) $e[1]], $staffel);
                }

                return $this->treffer($i, $staffel, $folgen, $absolut);
            }

            // Sendedatum: 2024.03.14, 2024-03-14, 2024 03 14 oder 14.03.2024
            $datum = $this->datum($glieder, $i, $ende);
            if ($datum !== null && $i > $ab) {
                return ['start' => $absolut['start'] ?? $i, 'staffel' => null, 'folgen' => [],
                    'absolut' => $absolut['nummer'] ?? null, 'datum' => $datum, 'ganz' => false];
            }

            // Laufende Nummer: «[Gruppe] Titel - 07», «Titel - 101 - Episodentitel», «Episode 69»
            $wert = $i > $ab ? $this->laufendeNummer($glieder, $i, $ende, $anime) : -1;
            $nummer = (int) $k;

            if ($i > $ab && in_array($k, self::FOLGE, true) && preg_match('/^\d{1,4}$/', $naechstes) === 1 && $i + 1 < $ende) {
                $wert   = 2;
                $nummer = (int) $naechstes;
            }

            if ($wert >= 0 && ($kandidat === null || $wert > $kandidat['wert'])) {
                $kandidat = ['start' => $i, 'nummer' => $nummer, 'wert' => $wert];

                if ($wert >= 2) {
                    $absolut ??= ['start' => $i, 'nummer' => $nummer];
                }
            }
        }

        if ($kandidat !== null) {
            return ['start' => $kandidat['start'], 'staffel' => null, 'folgen' => [], 'absolut' => $kandidat['nummer'],
                'datum' => null, 'ganz' => false];
        }

        return null;
    }

    /**
     * @param list<int> $folgen
     * @param array{start: int, nummer: int}|null $absolut
     * @return array{start: int, staffel: ?int, folgen: list<int>, absolut: ?int, datum: ?string, ganz: bool}
     */
    private function treffer(int $start, int $staffel, array $folgen, ?array $absolut): array
    {
        return [
            'start'   => $absolut['start'] ?? $start,
            'staffel' => $staffel,
            'folgen'  => $folgen,
            'absolut' => $absolut['nummer'] ?? null,
            'datum'   => null,
            'ganz'    => $folgen === [],
        ];
    }

    /**
     * Weitere Folgen hinter der ersten. Ein Bindestrich heißt «bis»
     * (E01-E03 sind drei Folgen), sonst wird aufgezählt (E01E02, 2x04.2x05).
     *
     * @param list<Glied> $glieder
     * @param list<int> $folgen
     * @return list<int>
     */
    private function fortsetzung(array $glieder, int $i, int $ende, array $folgen, int $staffel): array
    {
        for (; $i < $ende; $i++) {
            $k   = $glieder[$i]['klein'];
            $vor = $glieder[$i]['vor'];
            $bis = str_contains($vor, '-');

            if (preg_match('/^(?:s(\d{1,4}))?e(\d{1,4})(?:v\d)?$/', $k, $m) === 1
                || preg_match('/^(?:(\d{1,2})x|x)(\d{2,3})$/', $k, $m) === 1) {
                if ($m[1] !== '' && (int) $m[1] !== $staffel) {
                    break;
                }
                $n = (int) $m[2];
            } elseif ($vor === '-' && preg_match('/^\d{1,4}$/', $k) === 1) {
                // Nur «E01-03», nicht «S02E21 - 94 Treffen»: dort beginnt der Folgentitel.
                $n = (int) $k;
            } else {
                break;
            }

            $letzte = $folgen[count($folgen) - 1];

            if ($bis && $n > $letzte && $n - $letzte <= 100) {
                for ($f = $letzte + 1; $f <= $n; $f++) {
                    $folgen[] = $f;
                }
            } elseif ($n > $letzte) {
                $folgen[] = $n;
            } else {
                break;
            }
        }

        return $folgen;
    }

    /** @param list<Glied> $glieder */
    private function datum(array $glieder, int $i, int $ende): ?string
    {
        // Zusammengeschrieben: 20201013
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $glieder[$i]['klein'], $m) === 1) {
            return $this->gueltigesDatum((int) $m[1], (int) $m[2], (int) $m[3]);
        }

        if ($i + 2 >= $ende) {
            return null;
        }

        $a = $glieder[$i]['klein'];
        $b = $glieder[$i + 1]['klein'];
        $c = $glieder[$i + 2]['klein'];

        foreach ([$i + 1, $i + 2] as $k) {
            if (!in_array($glieder[$k]['vor'], ['.', '-', '_', ' '], true)) {
                return null;
            }
        }

        // Monat und Tag zweistellig, sonst wäre «2019.5.1» ein Datum statt Jahr und Tonformat.
        if (preg_match('/^\d{4}$/', $a) === 1 && preg_match('/^\d{2}$/', $b) === 1 && preg_match('/^\d{2}$/', $c) === 1) {
            [$jahr, $monat, $tag] = [(int) $a, (int) $b, (int) $c];
        } elseif (preg_match('/^\d{2}$/', $a) === 1 && preg_match('/^\d{2}$/', $b) === 1 && preg_match('/^\d{4}$/', $c) === 1) {
            [$tag, $monat, $jahr] = [(int) $a, (int) $b, (int) $c];
        } else {
            return null;
        }

        return $this->gueltigesDatum($jahr, $monat, $tag);
    }

    private function gueltigesDatum(int $jahr, int $monat, int $tag): ?string
    {
        if ($jahr < 1950 || $jahr > (int) date('Y') + 1 || !checkdate($monat, $tag, $jahr)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $jahr, $monat, $tag);
    }

    /**
     * Wie sehr ein Glied nach laufender Nummer aussieht: zwei bis vier
     * Ziffern, keine Jahreszahl. 2 mit « - » davor und dahinter nur noch
     * Technik, Klammern oder ein weiterer Gedankenstrich; bei Anime 1 ohne
     * Gedankenstrich und 0, wenn danach der Folgentitel kommt. -1 heißt nein.
     *
     * @param list<Glied> $glieder
     */
    private function laufendeNummer(array $glieder, int $i, int $ende, bool $anime): int
    {
        $k = $glieder[$i]['klein'];

        if (preg_match('/^\d{2,4}(?:v\d)?$/', $k) !== 1 || $this->istJahr(substr($k, 0, 4))) {
            return -1;
        }

        $vor = str_replace(['_', '.'], ' ', $glieder[$i]['vor']);

        if (strpbrk($vor, '([') !== false) {
            return -1;
        }

        $strich = str_contains($vor, ' - ');

        if (!$strich && !$anime) {
            return -1;
        }

        $danach = $glieder[$i + 1] ?? null;
        $schluss = $danach === null || $i + 1 >= $ende
            || $danach['merkmale'] !== []
            || strpbrk($danach['vor'], '([') !== false
            || str_contains(str_replace(['_', '.'], ' ', $danach['vor']), ' - ')
            || preg_match('/^s\d{1,2}e\d{1,4}$/', $danach['klein']) === 1;

        return match (true) {
            $strich && $schluss => 2,
            $anime && $schluss  => 1,
            $anime              => 0,
            default             => -1,
        };
    }

    /**
     * Schneidet hinten ab, was nicht zum Release gehört: angehängte Vermerke
     * und Klammern ohne Technik darin («[ABCD1234]», «(Blue Lock, Multi-Sub)»).
     * Steht in der letzten eckigen Klammer nur ein Name, ist er die Gruppe.
     *
     * @param list<Glied> $glieder
     * @return array{0: list<Glied>, 1: ?string}
     */
    private function ohneAnhang(array $glieder): array
    {
        $klammerGruppe = null;

        while (count($glieder) > 1) {
            $letztes = $glieder[count($glieder) - 1];
            $k = $letztes['klein'];

            if ((in_array($k, self::ANHAENGSEL, true) || preg_match('/^r\d$|^rakuv\d*$/', $k) === 1)
                && strpbrk($letztes['vor'], '-.') !== false) {
                array_pop($glieder);
                continue;
            }

            // Klammer am Ende: von hinten bis zum Glied, das sie öffnet.
            $auf = null;
            for ($i = count($glieder) - 1; $i > 0; $i--) {
                if (strpbrk($glieder[$i]['vor'], '([') !== false) {
                    $auf = $i;
                    break;
                }
                if (strpbrk($glieder[$i]['vor'], ')]') !== false) {
                    break;
                }
            }

            if ($auf === null || !$this->angabeIn(array_slice($glieder, 0, $auf)) || $this->angabeIn(array_slice($glieder, $auf))) {
                break;
            }

            $inhalt = array_slice($glieder, $auf);
            if (count($inhalt) === 1 && str_contains($inhalt[0]['vor'], '[') && $inhalt[0]['merkmale'] === []
                && !$this->istPruefsumme($inhalt[0]['text'])) {
                $klammerGruppe ??= $inhalt[0]['text'];
            }

            $glieder = array_slice($glieder, 0, $auf);
        }

        return [$glieder, $klammerGruppe];
    }

    /**
     * Die Gruppe: was hinter der letzten Kennung steht, mit einem
     * Bindestrich davor oder darin («-GrA», «.B-R0T7», «MULTi-Tom.And.Tim»),
     * oder als letztes Wort einer Technik-Klammer («(… x265 Tigole)»).
     * Liefert den Namen, das erste Glied der Gruppe und ob ein Bindestrich
     * sie ausweist.
     *
     * @param list<Glied> $glieder
     * @return array{0: string, 1: int, 2: bool}|null
     */
    private function gruppeHinten(string $name, array $glieder, int $ab): ?array
    {
        $anzahl = count($glieder);
        $letzte = null;
        $stark  = false;

        for ($i = $ab; $i < $anzahl; $i++) {
            if ($glieder[$i]['merkmale'] !== []) {
                $letzte = $i;
            }
            $stark = $stark || $this->eindeutig($glieder[$i]);
        }

        if (!$stark || $letzte === null) {
            return null;
        }

        // Kanalzahl oder Codec-Rest ohne Kennung davor: «DTS-X.264.-B-R0T7»
        $erstes = $letzte + 1;
        while ($erstes < $anzahl - 1 && preg_match('/^\d{1,4}$/', $glieder[$erstes]['klein']) === 1) {
            $erstes++;
        }

        if ($erstes >= $anzahl || $anzahl - $erstes > 4) {
            return null;
        }

        $text  = $this->text($name, $glieder, $erstes, $anzahl);
        $vor   = $glieder[$erstes]['vor'];
        $folgt = substr($name, $glieder[$anzahl - 1]['bis'], 1);

        $strich = str_contains($vor, '-') || str_contains($text, '-');
        $klammer = str_contains($vor, ' ') && !str_contains($text, ' ') && ($folgt === ')' || $folgt === ']');

        $ohneBuchstaben = preg_match('/\p{L}/u', $text) !== 1;

        if ((!$strich && !$klammer)
            || ($ohneBuchstaben && (preg_match('/^\d{5,}$/', $text) !== 1))
            || $this->istPruefsumme($text)
            || preg_match('/^s\d+(?:e\d+)*$/i', $text) === 1) {
            return null;
        }

        return [$text, $erstes, $strich];
    }

    /**
     * Ein Kürzel vorn, wie es manche Gruppen ihren Dateinamen voranstellen:
     * «sow-briefe.an.klara», «tm-shutter-2160p». Klein geschrieben oder
     * klein beginnend, ohne Kennung, mit Bindestrich dahinter, und danach
     * kommt noch Technik.
     *
     * @param list<Glied> $glieder
     */
    private function hatKuerzelVorn(array $glieder): bool
    {
        if (count($glieder) < 3 || $glieder[1]['vor'] !== '-' || $glieder[0]['merkmale'] !== []) {
            return false;
        }

        $text = $glieder[0]['text'];

        if (preg_match('/^[a-z][a-z0-9]{1,11}$|^[a-z]+[A-Z0-9][A-Za-z0-9]*$/', $text) !== 1
            || in_array($text, self::ARTIKEL, true)) {
            return false;
        }

        foreach (array_slice($glieder, 2) as $g) {
            if ($this->eindeutig($g) || preg_match('/^s\d{1,2}e\d{1,3}$/', $g['klein']) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hinter welchem Glied die öffnende eckige Klammer am Anfang schließt.
     *
     * @param list<Glied> $glieder
     */
    private function klammerEnde(array $glieder): ?int
    {
        foreach ($glieder as $i => $g) {
            if ($i > 0 && str_contains($g['vor'], ']')) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Enthalten die Glieder eine Angabe, die zum Release gehört: eine
     * eindeutige Kennung, ein Jahr oder eine Folgenangabe?
     *
     * @param list<Glied> $glieder
     */
    private function angabeIn(array $glieder): bool
    {
        foreach ($glieder as $g) {
            if ($this->eindeutig($g) || $this->istJahr($g['klein'])
                || preg_match('/^s\d{1,4}(?:e\d{1,4})*$|^\d{1,2}x\d{2,3}$/', $g['klein']) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @param Glied $glied */
    private function eindeutig(array $glied): bool
    {
        foreach ($glied['merkmale'] as $m) {
            if ($m['eindeutig']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Angaben, die am Ende eines Filmtitels stehen können, aber nicht zum
     * Titel gehören. Vor einem Jahr nur Fassungen und Nachbesserungen, sonst
     * auch Sprache, Bild- und Tonvermerke.
     *
     * @param Glied $glied
     */
    private function beiwort(array $glied, bool $vorJahr): bool
    {
        $arten = $vorJahr
            ? ['fassung', 'revision']
            : ['sprache', 'fassung', 'revision', 'bild', 'ton', 'dienst', 'zusatz', 'stufe', 'behaelter'];

        foreach ($glied['merkmale'] as $m) {
            if (in_array($m['art'], $arten, true) || (!$vorJahr && $m['art'] === 'quelle' && !$m['eindeutig'])) {
                return true;
            }
        }

        return false;
    }

    /** Eine CRC32 in Hex, wie sie Anime-Dateinamen tragen: «[6B7FD717]». */
    private function istPruefsumme(string $text): bool
    {
        return strlen($text) === 8 && ctype_xdigit($text);
    }

    private function istJahr(string $klein): bool
    {
        return preg_match('/^\d{4}$/', $klein) === 1 && (int) $klein >= 1880 && (int) $klein <= (int) date('Y') + 1;
    }

    /**
     * Der Originaltext von Glied $von bis vor Glied $bis, samt den Trennern dazwischen.
     *
     * @param list<Glied> $glieder
     */
    private function text(string $name, array $glieder, int $von, int $bis): string
    {
        if ($bis <= $von || !isset($glieder[$von], $glieder[$bis - 1])) {
            return '';
        }

        return substr($name, $glieder[$von]['ab'], $glieder[$bis - 1]['bis'] - $glieder[$von]['ab']);
    }

    /**
     * Webseiten-Vorspann und Dateiendung ab. Die Endung nur kleingeschrieben,
     * denn «Film.2009.TS» endet auf eine Quelle, nicht auf eine Endung.
     */
    private function normalise(string $title): string
    {
        $clean = trim($title);
        $clean = preg_replace('/^\[\s*www\.[^\]]*\]\s*-?\s*|^www\.\S+\s+-\s+/i', '', $clean) ?? $clean;

        $punkt = strrpos($clean, '.');
        if ($punkt !== false && in_array(substr($clean, $punkt + 1), self::ENDUNGEN, true)) {
            $clean = substr($clean, 0, $punkt);
        }

        return trim($clean);
    }

    /**
     * Trennt ein angehaengtes Jahr vom Serientitel: "Doctor Fox 2005" -> ["Doctor Fox", 2005]
     *
     * @return array{0: string, 1: ?int}
     */
    private function splitYear(string $title): array
    {
        if (preg_match('/^(?<title>.+?)[-_. (\[]+(?<year>(?:1[89]|20)\d{2})[\)\]]?$/', $title, $m) === 1) {
            return [trim($m['title']), (int) $m['year']];
        }

        return [$title, null];
    }

    private function cleanTitle(string $raw): string
    {
        $clean = str_replace(['_', '.'], ' ', $raw);
        $clean = preg_replace('/\s{2,}/', ' ', $clean) ?? $clean;

        return trim($clean, " -[](){}");
    }

    /**
     * Normalform fuer den Abgleich mit media_item.clean_title: nur
     * Kleinbuchstaben und Ziffern, fuehrende Artikel entfallen.
     */
    public function normaliseForMatching(string $title): string
    {
        $clean = mb_strtolower($title, 'UTF-8');
        $clean = strtr($clean, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', '&' => 'and']);
        $clean = preg_replace('/^(?:a|an|the|der|die|das)\s+/u', '', $clean) ?? $clean;
        $clean = preg_replace('/[^a-z0-9]/u', '', $clean) ?? $clean;

        return $clean;
    }

    /**
     * Die einzelnen Woerter eines Titels in derselben Normalform, ohne
     * Artikel. Fuer ReleaseMatcher::gleicherFilm().
     *
     * @return list<string>
     */
    public function woerter(string $title): array
    {
        $title   = str_replace(["'", '’', '´', '`', '&'], ['', '', '', '', ' and '], $title);
        $woerter = preg_split('/[^\p{L}\p{N}]+/u', $title, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $woerter = array_values(array_filter(
            array_map($this->normaliseForMatching(...), $woerter),
            static fn (string $wort): bool => $wort !== ''
        ));

        $ohneArtikel = array_values(array_diff($woerter, ['a', 'an', 'the', 'der', 'die', 'das']));

        return $ohneArtikel === [] ? $woerter : $ohneArtikel;
    }
}
