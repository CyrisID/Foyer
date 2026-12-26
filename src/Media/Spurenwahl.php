<?php

declare(strict_types=1);

namespace App\Media;

use App\Core\Database;

/**
 * Welche Ton- und Untertitelspuren einer Datei bleiben.
 *
 * Bleiben sollen die Sprachen des Qualitaetsprofils und die Originalsprache
 * des Films oder der Serie, dazu jede Spur ohne Sprachangabe: bei ihr weiss
 * niemand, was sie ist. Alles andere ist ueberzaehlig und kommt weg, ohne
 * dass etwas neu kodiert wird.
 *
 * Der Grund: Plex reicht einem Fernseher oft die ganze Datei. Stecken darin
 * Dutzende Ton- und Untertitelspuren, kommt er an einer datenreichen Stelle
 * nicht mehr hinterher und zeigt ab da Kaestchen.
 *
 * Bilder, Schriften und andere Anhaenge bleiben, wie sie sind. Wuerde vom
 * Ton nichts uebrig bleiben, bleibt aller Ton: lieber eine fremde Sprache
 * als ein stummer Film.
 */
final class Spurenwahl
{
    /** Sprachangaben, die keine Sprache benennen. */
    private const OHNE_SPRACHE = ['', 'und', 'unknown', 'mul', 'zxx', 'mis'];

    /**
     * Die Sprachen, die bleiben, als Kuerzel wie «de». Leer heisst: nicht
     * aufraeumen, weil unklar ist, was gewuenscht ist.
     *
     * @param list<string> $profil Die Sprachen des Qualitaetsprofils
     * @return list<string>
     */
    public static function behalten(array $profil, ?string $original): array
    {
        $original = mb_strtolower(trim((string) $original));
        $profil   = array_values(array_filter(
            array_map(static fn (string $s): string => mb_strtolower(trim($s)), $profil),
            static fn (string $s): bool => preg_match('/^[a-z]{2}$/', $s) === 1
        ));

        if ($profil === [] || preg_match('/^[a-z]{2}$/', $original) !== 1 || $original === 'xx') {
            return [];
        }

        // TMDB nennt Kantonesisch «cn»; in Dateien steht es als Chinesisch.
        return array_values(array_unique([...$profil, $original, ...($original === 'cn' ? ['zh'] : [])]));
    }

    /**
     * Die Sprachen, die bei einem Eintrag bleiben: Profil und Originalsprache.
     *
     * @return list<string>
     */
    public static function fuerEintrag(Database $database, int $itemId): array
    {
        $zeile = $database->one(
            'SELECT i.original_language, p.languages
               FROM media_item i
          LEFT JOIN quality_profile p ON p.id = i.quality_profile_id
              WHERE i.id = ?',
            [$itemId]
        );

        if ($zeile === null) {
            return [];
        }

        return self::behalten(
            \App\Parser\Sprache::ausEingabe($zeile['languages'] ?? null),
            $zeile['original_language'] ?? null
        );
    }

    /**
     * Was von den Spuren einer Datei bleibt, nach der Antwort von ffprobe.
     *
     * Null, wenn nichts wegkommt. Sonst die Nummern der Spuren, die bleiben,
     * in ihrer Reihenfolge, und wie viele Ton- und Untertitelspuren es sind.
     *
     * @param list<array<string, mixed>> $spuren   «streams» aus ffprobe
     * @param list<string>               $behalten
     * @return array{karten: list<int>, ton: int, untertitel: int, ton_weg: int, untertitel_weg: int,
     *               standard: ?int}|null standard: die Stelle der Tonspur unter den bleibenden, die
     *               Standard werden soll, weil keine bleibende es ist; sonst null
     */
    public static function auswahl(array $spuren, array $behalten): ?array
    {
        if ($behalten === []) {
            return null;
        }

        $ton = $untertitel = $sonst = [];

        foreach ($spuren as $stelle => $spur) {
            $nummer = (int) ($spur['index'] ?? $stelle);

            match ($spur['codec_type'] ?? '') {
                'audio'    => $ton[$nummer] = $spur,
                'subtitle' => $untertitel[$nummer] = $spur,
                // Datenspuren kann Matroska oft nicht aufnehmen; sie tragen
                // nichts, was ein Abspielgeraet braucht.
                'data'     => null,
                default    => $sonst[$nummer] = $spur,
            };
        }

        $passt = static fn (array $spur): bool => self::passt($spur['tags']['language'] ?? null, $behalten);
        $tonBleibt        = array_filter($ton, $passt);
        $untertitelBleibt = array_filter($untertitel, $passt);

        if ($tonBleibt === []) {
            $tonBleibt = $ton;
        }

        $tonWeg        = count($ton) - count($tonBleibt);
        $untertitelWeg = count($untertitel) - count($untertitelBleibt);

        if ($tonWeg === 0 && $untertitelWeg === 0) {
            return null;
        }

        $karten = array_keys($sonst + $tonBleibt + $untertitelBleibt);
        sort($karten);

        // War die Standardspur eine der entfernten, wird es die erste Spur in
        // der Sprache des Profils, sonst die erste, die bleibt. Hatte keine
        // das Kennzeichen, bekommt es auch keine.
        $standard   = null;
        $istStandard = static fn (array $s): bool => (int) ($s['disposition']['default'] ?? 0) === 1;

        if (array_filter($ton, $istStandard) !== [] && array_filter($tonBleibt, $istStandard) === []) {
            $reihe    = array_values($tonBleibt);
            $standard = 0;

            foreach ($reihe as $stelle => $spur) {
                if (self::kuerzel($spur['tags']['language'] ?? null) === $behalten[0]) {
                    $standard = $stelle;
                    break;
                }
            }
        }

        return [
            'karten'         => $karten,
            'ton'            => count($tonBleibt),
            'untertitel'     => count($untertitelBleibt),
            'ton_weg'        => $tonWeg,
            'untertitel_weg' => $untertitelWeg,
            'standard'       => $standard,
        ];
    }

    /**
     * Wie viele Spuren ueberzaehlig sind, nach den gespeicherten Angaben einer
     * Datei (media_info). Zum Vormerken, ohne die Datei zu oeffnen.
     *
     * @param array<string, mixed> $angaben
     * @param list<string>         $behalten
     */
    public static function ueberzaehlig(array $angaben, array $behalten): int
    {
        if ($behalten === []) {
            return 0;
        }

        $zaehle = static function (array $spuren) use ($behalten): array {
            $weg = 0;

            foreach ($spuren as $spur) {
                $sprache = is_array($spur) ? ($spur['sprache'] ?? null) : $spur;

                if (!self::passtKuerzel($sprache === null ? null : (string) $sprache, $behalten)) {
                    $weg++;
                }
            }

            return [count($spuren), $weg];
        };

        [$ton, $tonWeg] = $zaehle((array) ($angaben['tonspuren'] ?? []));
        [, $untertitelWeg] = $zaehle((array) ($angaben['untertitelspuren'] ?? []));

        return ($tonWeg < $ton ? $tonWeg : 0) + $untertitelWeg;
    }

    /** Für die Anzeige: «21 Tonspuren und 40 Untertitel». */
    public static function satz(int $tonWeg, int $untertitelWeg): string
    {
        $teile = [];

        if ($tonWeg > 0) {
            $teile[] = $tonWeg . ($tonWeg === 1 ? ' Tonspur' : ' Tonspuren');
        }

        if ($untertitelWeg > 0) {
            $teile[] = $untertitelWeg . ' Untertitel';
        }

        return implode(' und ', $teile);
    }

    /**
     * Das Kuerzel einer Sprachangabe aus ffprobe, wie Foyer rechnet: «ger»
     * und «deu» werden «de». Null, wenn sie keine Sprache benennt.
     */
    public static function kuerzel(?string $roh): ?string
    {
        $roh = mb_strtolower(trim((string) $roh));

        if (in_array($roh, self::OHNE_SPRACHE, true)) {
            return null;
        }

        return MediaInfoReader::kuerzel($roh);
    }

    /** @param list<string> $behalten */
    private static function passt(?string $roh, array $behalten): bool
    {
        return self::passtKuerzel(self::kuerzel($roh), $behalten);
    }

    /**
     * Ohne Sprache bleibt eine Spur immer. «mu» und «zx» sind, was aus «mul»
     * und «zxx» wird, wenn sie in media_info gekuerzt stehen.
     *
     * @param list<string> $behalten
     */
    private static function passtKuerzel(?string $kuerzel, array $behalten): bool
    {
        return $kuerzel === null || in_array($kuerzel, ['mu', 'zx'], true) || in_array($kuerzel, $behalten, true);
    }
}
