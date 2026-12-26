<?php

declare(strict_types=1);

namespace App\Library;

/**
 * Ein Import, der an etwas ausserhalb des Releases haengt.
 *
 * Bis 0.8.12 war jeder solche Fehler gleich: der Auftrag wurde ein Hinweis
 * und kam eine halbe Stunde spaeter wieder dran, ob die Platte voll war, der
 * Zielordner fehlte oder eine Datei nur kurz in Benutzung. Jetzt traegt der
 * Fehler seine Ursache, und nach ihr richtet sich, was geschieht:
 *
 *   ziel         Zielordner fehlt oder ist nicht beschreibbar
 *   platz        auf dem Ziel ist zu wenig frei
 *   quelle       die Ablage des Download-Clients ist nicht erreichbar
 *   einstellung  es fehlt etwas in den Einstellungen (Wurzelordner, unrar)
 *   belegt       eine Datei ist in Benutzung
 *   fehler       alles andere
 *   entpackplatz der Download-Client konnte mangels Platz nicht entpacken
 *
 * Die ersten vier und das letzte liegen an der Umgebung. Sie werden sofort im
 * Zustand gemeldet und jede Minute nachgeprueft; der Import laeuft an, sobald
 * die Ursache behoben ist. «belegt» und «fehler» werden nach 1, 2, 4, 8 und
 * dann alle 15 Minuten wiederholt, ein unbekannter Fehler nach fuenf
 * Fehlversuchen als unbrauchbar behandelt (siehe App\Download\Wiedervorlage).
 *
 * Ein Release, das selbst kaputt ist, ist kein Hindernis: dafuer gibt es
 * EndgueltigGescheitert, und der Abschluss sucht sofort Ersatz.
 */
final class Importhindernis extends \RuntimeException
{
    public const ZIEL         = 'ziel';
    public const PLATZ        = 'platz';
    public const QUELLE       = 'quelle';
    public const EINSTELLUNG  = 'einstellung';
    public const BELEGT       = 'belegt';
    public const FEHLER       = 'fehler';
    public const ENTPACKPLATZ = 'entpackplatz';

    /** Was an der Umgebung liegt und deshalb im Zustand gemeldet wird. */
    public const UMGEBUNG = [self::ZIEL, self::PLATZ, self::QUELLE, self::EINSTELLUNG, self::ENTPACKPLATZ];

    /**
     * @param string   $art    eine der Konstanten
     * @param string|null $pfad was nachgeprueft wird: ein Ordner, oder bei
     *                         einer Einstellung deren Name («unrar»,
     *                         «wurzel:movie»)
     * @param int|null $bedarf so viele Bytes muessen frei sein (bei «platz»)
     */
    public function __construct(
        string $meldung,
        public readonly string $art,
        public readonly ?string $pfad = null,
        public readonly ?int $bedarf = null,
        ?\Throwable $ursache = null,
    ) {
        parent::__construct($meldung, 0, $ursache);
    }

    /** Liegt die Ursache an der Umgebung statt an der Datei? */
    public function anDerUmgebung(): bool
    {
        return in_array($this->art, self::UMGEBUNG, true);
    }

    /** Bytes lesbar: «12,3 GB». */
    public static function groesse(int|float $bytes): string
    {
        return $bytes >= 1024 ** 3
            ? number_format($bytes / 1024 ** 3, 1, ',', '.') . ' GB'
            : number_format($bytes / 1024 ** 2, 0, ',', '.') . ' MB';
    }
}
