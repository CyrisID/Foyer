<?php

declare(strict_types=1);

namespace App\Parser;

/**
 * Erkennt die Tonsprachen aus einem Release-Namen.
 *
 * Bei fertigen Dateien beantwortet ffprobe das genauer, weil es in die Datei
 * sieht. Ein Release, das noch nicht geladen ist, gibt es aber nur als Namen —
 * und wer nach Sprache aussuchen will, muss vor dem Herunterladen entscheiden.
 *
 * Die Kuerzel im deutschsprachigen Raum sind eingespielt: GERMAN heisst
 * deutsche Tonspur, DL heisst "Dual Language" und damit deutsch und original,
 * MULTi mehrere. Fehlt jede Angabe, ist Englisch die uebliche Annahme — aber
 * eben nur eine Annahme, und die wird auch so behandelt.
 */
final class Sprache
{
    /**
     * @return array{sprachen:list<string>, geraten:bool}
     *         geraten sagt, ob im Namen wirklich etwas stand.
     */
    public static function ausNamen(string $titel): array
    {
        $gefunden = [];

        // GERMAN heisst deutsche Tonspur — ausser es folgt SUB/SUBBED: dann
        // sind es deutsche Untertitel zum Originalton. «German.Subbed» galt
        // bis 0.8.10 als deutsche Tonspur und kam durch «Deutsch zwingend».
        if (preg_match('/\b(?:GERMAN|DEUTSCH|GER)\b(?![._ -]?SUB)/i', $titel) === 1) {
            $gefunden[] = 'de';
        }

        // DL steht fuer Dual Language: deutsche Tonspur plus Originalton.
        //
        // Die Lookbehinds sind wesentlich: WEB-DL enthaelt dieselben zwei
        // Buchstaben und hat nichts mit Sprache zu tun. Ein blosses \b greift
        // dort, weil der Bindestrich eine Wortgrenze ist — dann gaelte jedes
        // WEB-DL-Release als deutsch und der Sprachfilter waere wertlos. Und
        // nicht nur mit Bindestrich: «WEB.DL», «WEB DL» und «WEB_DL» sind
        // dieselbe Quelle. Bis 0.8.10 galten sie als deutsch und englisch, und
        // englische Releases kamen durch «Deutsch zwingend».
        if (preg_match('/(?<![A-Za-z-])(?<!WEB[._ ])DL\b/i', $titel) === 1) {
            $gefunden[] = 'de';
            $gefunden[] = 'en';
        }

        if (preg_match('/\bMULTi\b/i', $titel) === 1) {
            $gefunden[] = 'multi';
        }

        foreach ([
            'en' => 'ENGLISH|ENG',
            // VF steht fuer «Version Française» und kommt in einem Dutzend
            // Spielarten: VFF (echte franzoesische), VFQ (Quebec), VFI,
            // VFB (belgisch) — und VF2 fuer die zweite Synchronfassung.
            // Genau die fehlte: «MULTi.VF2» ergab nur «multi», und ohne
            // konkrete Sprache daneben gilt multi als Treffer fuer jede
            // Sprache. Ein franzoesisches Release liefe damit durch den
            // Sprachfilter, und erst ffprobe merkte es nach dem Download. Die
            // Ziffer ist offen gehalten, damit auch VF3 erkannt wird.
            'fr' => 'FRENCH|TRUEFRENCH|VOSTFR|VFSTFR|SUBFRENCH|VF[0-9IFQB]?|VOF',
            'es' => 'SPANISH|CASTELLANO|LATINO',
            'it' => 'ITALIAN|ITA',
            'nl' => 'DUTCH',
            'pl' => 'POLISH|PL',
            'ru' => 'RUSSIAN|RUS',
            'ja' => 'JAPANESE|JAP',
            'ko' => 'KOREAN',
            'da' => 'DANISH',
            'sv' => 'SWEDISH',
            'no' => 'NORWEGIAN',
            'cs' => 'CZECH',
            'tr' => 'TURKISH',
        ] as $kuerzel => $muster) {
            if (preg_match('/\b(?:' . $muster . ')\b/i', $titel) === 1) {
                $gefunden[] = $kuerzel;
            }
        }

        $gefunden = array_values(array_unique($gefunden));

        // Steht nichts im Namen, ist die Sprache unbekannt — und das wird auch
        // so gesagt. Frueher stand hier die Annahme "Englisch". Sie war bequem
        // und falsch: ein "EN?" in der Liste behauptet etwas, was niemand
        // geprueft hat, und ein Sprachfilter, der auf dieser Annahme ablehnt,
        // wirft deutsche Releases weg, die bloss nichts im Namen tragen.
        return $gefunden === []
            ? ['sprachen' => [], 'geraten' => true]
            : ['sprachen' => $gefunden, 'geraten' => false];
    }

    /**
     * Die Sprachangabe des Indexers auswerten.
     *
     * Newznab liefert zu Filmen und Serien das Merkmal "language" mit
     * ausgeschriebenen Namen, oft mehrere durch Komma oder Schraegstrich
     * getrennt: "German", "German, English", "Deutsch/Englisch". Pflicht ist
     * das Merkmal nicht — nur Groesse und Kategorie sind es —, aber wo es
     * kommt, weiss es der Indexer besser als jeder Name.
     *
     * @return list<string> leer, wenn nichts Brauchbares darinsteht
     */
    public static function ausIndexer(?string $roh): array
    {
        if ($roh === null || trim($roh) === '') {
            return [];
        }

        $namen = [
            // Zwei Kuerzel je Sprache sind normal: ffprobe schreibt meist die
            // ISO-639-2-Form, und die gibt es in zwei Varianten — «ger» aus
            // dem Englischen, «deu» aus der Sprache selbst. Fehlt eine davon,
            // erkennt Foyer die eigene Tonspur nicht wieder.
            'de' => ['german', 'deutsch', 'ger', 'deu', 'de'],
            'en' => ['english', 'englisch', 'eng', 'en'],
            'fr' => ['french', 'französisch', 'franzoesisch', 'fre', 'fra', 'fr'],
            'es' => ['spanish', 'spanisch', 'castellano', 'spa', 'es'],
            'it' => ['italian', 'italienisch', 'ita', 'it'],
            'nl' => ['dutch', 'niederländisch', 'niederlaendisch', 'nld', 'dut', 'nl'],
            'pl' => ['polish', 'polnisch', 'pol', 'pl'],
            'ru' => ['russian', 'russisch', 'rus', 'ru'],
            'ja' => ['japanese', 'japanisch', 'jpn', 'jap', 'ja'],
            'ko' => ['korean', 'koreanisch', 'kor', 'ko'],
            'da' => ['danish', 'dänisch', 'daenisch', 'dan', 'da'],
            'sv' => ['swedish', 'schwedisch', 'swe', 'sv'],
            'no' => ['norwegian', 'norwegisch', 'nor', 'no'],
            'cs' => ['czech', 'tschechisch', 'cze', 'ces', 'cs'],
            'el' => ['greek', 'griechisch', 'gre', 'ell', 'el'],
            'tr' => ['turkish', 'türkisch', 'tuerkisch', 'tur', 'tr'],
            'zh' => ['chinese', 'chinesisch', 'mandarin', 'chi', 'zho', 'zh'],
            'pt' => ['portuguese', 'portugiesisch', 'por', 'pt'],
        ];

        $gefunden = [];

        foreach (preg_split('#[,/|;+&]+#', $roh) ?: [] as $teil) {
            $teil = mb_strtolower(trim($teil), 'UTF-8');

            /*
             * Landesangaben in Klammern abschneiden.
             *
             * Manche Indexer liefern «English (United Kingdom),French (France)».
             * Der Vergleich lief ueber den ganzen Teil, also gegen
             * «english (united kingdom)» — das steht in keiner Liste, und die
             * Sprache galt als unbekannt. Dann zaehlte nur noch der Name, und
             * dort stand «MULTi»: ohne konkrete Sprache daneben ein Treffer
             * fuer alles. Ein englisch-franzoesisches Release kaeme so als
             * deutsch durch.
             */
            $teil = trim((string) preg_replace('/\s*\([^)]*\)\s*/u', ' ', $teil));

            if ($teil === '') {
                continue;
            }

            // "multi" und "dual" sind Sammelangaben und keine Sprache.
            if (str_contains($teil, 'multi') || str_contains($teil, 'dual')) {
                $gefunden[] = 'multi';
                continue;
            }

            foreach ($namen as $kuerzel => $schreibweisen) {
                if (in_array($teil, $schreibweisen, true)) {
                    $gefunden[] = $kuerzel;
                    break;
                }
            }
        }

        return array_values(array_unique($gefunden));
    }

    /**
     * Beide Quellen zusammennehmen: was der Indexer sagt und was im Namen
     * steht.
     *
     * Bisher hatte der Indexer Vorrang und der Name kam nur zum Zug, wenn er
     * schwieg. Das ist an der Wirklichkeit vorbei: manche Indexer tragen bei
     * sehr vielen Beitraegen "English" ein — die Sprache des Originals —, waehrend
     * der Name "German.DL" sagt, also eine deutsche Tonspur dazu. Wer im
     * Profil Deutsch zwingend verlangte, bekam damit gar nichts mehr: der
     * Indexer sagte Englisch, der Name wurde nicht mehr gefragt, und jedes
     * Release flog raus, bevor es in der Liste ankam.
     *
     * Keine der beiden Quellen luegt, sie sagen nur verschiedene Dinge: der
     * Indexer kennt oft die Originalsprache, der Name die zusaetzlichen
     * Tonspuren. Die Vereinigung beider ist die ehrliche Antwort.
     *
     * @param list<string> $ausIndexer
     * @return array{sprachen: list<string>, herkunft: string}
     */
    public static function zusammen(array $ausIndexer, string $name): array
    {
        $ausNamen = self::ausNamen($name);

        /*
         * Sagt der Indexer etwas Konkretes, zaehlt das mehr als «MULTi».
         *
         * «MULTi» ist eine Behauptung ueber den Inhalt, keine Angabe: es
         * heisst nur «mehrere Sprachen», und ohne konkrete Sprache daneben
         * gilt es als Treffer fuer jede. Wenn der Indexer aber weiss, WELCHE
         * mehreren es sind — «English, French» —, ist die Behauptung
         * beantwortet, und das Sammelwort hat nichts mehr beizutragen.
         *
         * Ohne diesen Vorrang stand «multi» neben «en, fr» in derselben
         * Liste, und die Sprachpruefung liess es durch.
         *
         * Nur echte Sprachen verdraengen: steht beim Indexer selbst nur
         * «multi», bleibt alles beim Alten.
         */
        $konkretVomIndexer = array_values(array_filter(
            $ausIndexer,
            static fn (string $k): bool => $k !== 'multi'
        ));

        $ausDemNamen = $konkretVomIndexer !== []
            ? array_values(array_filter(
                $ausNamen['sprachen'],
                static fn (string $k): bool => $k !== 'multi'
            ))
            : $ausNamen['sprachen'];

        $vereint = array_values(array_unique([...$ausIndexer, ...$ausDemNamen]));

        if ($konkretVomIndexer !== []) {
            $vereint = array_values(array_filter(
                $vereint,
                static fn (string $k): bool => $k !== 'multi'
            ));
        }

        $herkunft = match (true) {
            $ausIndexer !== [] && $ausNamen['sprachen'] !== [] => 'beide',
            $ausIndexer !== []                                 => 'indexer',
            $ausNamen['sprachen'] !== []                       => 'name',
            default                                            => 'unbekannt',
        };

        return ['sprachen' => $vereint, 'herkunft' => $herkunft];
    }

    /**
     * Fuer die Anzeige in einer Liste: "Deutsch/Englisch" oder "unbekannt".
     *
     * @param list<string> $sprachen
     */
    public static function anzeige(array $sprachen): string
    {
        if ($sprachen === []) {
            return 'unbekannt';
        }

        return implode('/', array_map(
            static fn (string $k): string => self::name($k),
            $sprachen
        ));
    }

    /**
     * Passt eine der gewuenschten Sprachen?
     *
     * "multi" gilt als Treffer fuer alles: ein Multi-Release enthaelt in aller
     * Regel auch die gesuchte Sprache, und es abzulehnen waere strenger als
     * hilfreich.
     *
     * @param list<string> $vorhanden
     * @param list<string> $gewuenscht
     */
    public static function passt(array $vorhanden, array $gewuenscht, bool $multiGilt = true): bool
    {
        if ($gewuenscht === []) {
            return true;
        }

        // «multi» ist eine Sammelangabe, keine Sprache. Ob sie als Treffer
        // zaehlt, entscheidet das Profil: meistens ist die gesuchte Sprache
        // dabei, aber eben nicht immer — und dann liegen sechzig Gigabyte im
        // Regal, die niemand anschauen kann.
        //
        // Sie rettet aber nur, was sonst gar nichts sagt. Steht im Namen eine
        // KONKRETE Sprache daneben, gilt die: «multi.truefrench» ist
        // franzoesisch mit Originalton, nicht deutsch mit Beiwerk. Wer eine
        // Sprache nennt, nennt die, auf die es ankommt.
        $konkret = array_values(array_diff(array_map('mb_strtolower', $vorhanden), ['multi']));

        if ($multiGilt && $konkret === [] && in_array('multi', $vorhanden, true)) {
            return true;
        }

        return array_intersect($konkret, array_map('mb_strtolower', $gewuenscht)) !== [];
    }

    /**
     * Aus dem Eingabefeld eine Liste machen.
     *
     * @return list<string>
     */
    public static function ausEingabe(?string $roh): array
    {
        return array_values(array_filter(array_map(
            static fn (string $teil): string => mb_strtolower(trim($teil)),
            explode(',', (string) $roh)
        )));
    }

    /** Fuer die Anzeige: aus «de» wird «Deutsch». */
    public static function name(string $kuerzel): string
    {
        return [
            'de' => 'Deutsch', 'en' => 'Englisch', 'fr' => 'Französisch',
            'es' => 'Spanisch', 'it' => 'Italienisch', 'nl' => 'Niederländisch',
            'pl' => 'Polnisch', 'ru' => 'Russisch', 'ja' => 'Japanisch',
            'ko' => 'Koreanisch', 'da' => 'Dänisch', 'sv' => 'Schwedisch',
            'no' => 'Norwegisch', 'cs' => 'Tschechisch', 'tr' => 'Türkisch',
            'zh' => 'Chinesisch', 'pt' => 'Portugiesisch',
            'multi' => 'mehrsprachig',
        ][mb_strtolower($kuerzel)] ?? strtoupper($kuerzel);
    }
}
