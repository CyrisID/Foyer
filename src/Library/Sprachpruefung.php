<?php

declare(strict_types=1);

namespace App\Library;

use App\Core\Database;
use App\Parser\Sprache;

/**
 * Stimmt die Sprache der Datei mit dem ueberein, was das Profil verlangt?
 *
 * Vor dem Download hat Foyer nur einen Namen. «MULTi» im Namen galt bisher als
 * Treffer fuer jede geforderte Sprache — mit der Begruendung, ein
 * Multi-Release enthalte in aller Regel auch die gesuchte. In aller Regel
 * stimmt das auch. Wenn nicht, liegen sechzig Gigabyte im Regal, die niemand
 * anschauen kann, und niemand merkt es, bis er es abspielt.
 *
 * Nach dem Import ist die Lage anders: ffprobe hat die Tonspuren gelesen, und
 * damit steht fest, was wirklich drin ist. Das ist der Moment, in dem sich die
 * Annahme pruefen laesst — und der einzige, in dem eine Antwort etwas wert ist.
 */
final class Sprachpruefung
{
    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Fehlt der Datei eine der geforderten Sprachen?
     *
     * Null heisst: alles in Ordnung, oder es laesst sich nicht beurteilen.
     * Ohne Sprachforderung im Profil, ohne gelesene Tonspuren und bei Dateien,
     * deren Angaben nur aus dem Namen stammen, wird nichts beanstandet — eine
     * Beanstandung, die auf einer Vermutung steht, waere schlimmer als keine.
     *
     * @param array<string, mixed> $datei Zeile aus media_file
     * @return array{verlangt: list<string>, gefunden: list<string>}|null
     */
    public function beanstandung(array $datei, int $itemId): ?array
    {
        // Nur was ffprobe gelesen hat, zaehlt. «name» heisst: aus dem
        // Dateinamen geraten, und darauf laesst sich kein Urteil gruenden.
        if (($datei['media_source'] ?? '') !== 'ffprobe') {
            return null;
        }

        $profil = $this->database->one(
            'SELECT p.* FROM quality_profile p
               JOIN media_item i ON i.quality_profile_id = p.id
              WHERE i.id = ?',
            [$itemId]
        );

        if ($profil === null || (int) ($profil['language_required'] ?? 0) !== 1) {
            return null;
        }

        $verlangt = Sprache::ausEingabe((string) ($profil['languages'] ?? ''));

        if ($verlangt === []) {
            return null;
        }

        // ffprobe schreibt die dreibuchstabigen Kuerzel der Tonspur: «deu»,
        // «ger», «eng». Das Profil fuehrt zweibuchstabige. Ohne Umrechnung
        // waere «deu» kein Deutsch, und die Pruefung wuerde jede Datei
        // beanstanden — der teuerste Fehler, den eine Pruefung machen kann.
        $gefunden = Sprache::ausIndexer((string) ($datei['languages'] ?? ''));

        // Keine Tonspur erkannt: dann weiss Foyer es nicht, und Nichtwissen ist
        // kein Grund, eine vorhandene Datei wegzuwerfen.
        if ($gefunden === []) {
            return null;
        }

        // Hier gilt «multi» NICHT als Treffer: die Tonspuren stehen einzeln in
        // der Datei, ein «multi» kann darunter gar nicht vorkommen.
        if (array_intersect($gefunden, array_map('mb_strtolower', $verlangt)) !== []) {
            return null;
        }

        return ['verlangt' => $verlangt, 'gefunden' => $gefunden];
    }

    /**
     * Der Satz dazu, fuer Protokoll und Anzeige.
     *
     * @param array{verlangt: list<string>, gefunden: list<string>} $befund
     */
    public static function satz(array $befund): string
    {
        return sprintf(
            'verlangt %s, die Datei hat %s',
            implode(' oder ', array_map(
                static fn (string $k): string => Sprache::name($k),
                $befund['verlangt']
            )),
            Sprache::anzeige($befund['gefunden'])
        );
    }
}
