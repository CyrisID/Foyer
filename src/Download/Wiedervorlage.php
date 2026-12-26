<?php

declare(strict_types=1);

namespace App\Download;

use App\Core\Config;
use App\Core\Database;
use App\Library\Entpacker;
use App\Library\FileMover;
use App\Library\Importhindernis;

/**
 * Wann ein Auftrag, der an einem Hindernis haengt, wieder drankommt.
 *
 * Zwei Regeln, beide billig nachzupruefen:
 *
 * 1. Liegt es an der Umgebung (Zielordner, Platz, Ablage, Einstellung), geht
 *    es weiter, sobald die Ursache behoben ist. Geprueft wird jede Minute im
 *    Downloadabgleich, mit einem Blick auf das Dateisystem und nicht mit
 *    einem ganzen Importversuch.
 * 2. Zwischen zwei Versuchen liegen 1, 2, 4, 8 und danach 15 Minuten. Das
 *    gilt auch fuer Regel 1: meldet die Pruefung «behoben» und der Import
 *    scheitert trotzdem, dreht sich nichts im Minutentakt.
 *
 * Bis 0.8.12 lag zwischen zwei Versuchen stets eine halbe Stunde, gleich ob
 * eine Datei nur einen Augenblick in Benutzung war oder die Platte voll.
 */
final class Wiedervorlage
{
    /** Minuten bis zum naechsten Versuch, nach Zahl der Fehlversuche in Folge. */
    public const STAFFEL = [1, 2, 4, 8, 15];

    /** Ein unbekannter Fehler gilt nach so vielen Fehlversuchen als unbrauchbar. */
    public const UNBEKANNT_HOECHSTENS = 5;

    /** Abstand in Minuten nach dem n-ten Fehlversuch. */
    public static function abstand(int $versuche): int
    {
        $stufe = max(1, min($versuche, count(self::STAFFEL)));

        return self::STAFFEL[$stufe - 1];
    }

    /**
     * Ist die Ursache behoben?
     *
     * Was sich nicht pruefen laesst — die Datei war belegt, der Fehler ist
     * unbekannt, das Dateisystem gibt keine Auskunft —, gilt als behoben:
     * dann entscheidet allein der Abstand, und der naechste Versuch zeigt es.
     * Ebenso ein Laufwerk, das wieder da ist: in seine Wurzel darf das
     * Dienstkonto oft nicht schreiben, in den Ordner darunter schon.
     *
     * @param array<string, mixed> $auftrag Zeile aus queue_item
     */
    public static function behoben(array $auftrag, Database $database, Config $config): bool
    {
        $pfad   = (string) ($auftrag['hindernis_pfad'] ?? '');
        $bedarf = (int) ($auftrag['hindernis_bedarf'] ?? 0);

        return match ((string) ($auftrag['hindernis'] ?? '')) {
            Importhindernis::ZIEL   => $pfad === '' || (is_dir($pfad) && (FileMover::istWurzel($pfad) || self::beschreibbar($pfad))),
            Importhindernis::QUELLE => $pfad === '' || is_dir($pfad),
            Importhindernis::PLATZ,
            Importhindernis::ENTPACKPLATZ => ($frei = self::frei($pfad)) === null || $frei >= $bedarf,
            Importhindernis::EINSTELLUNG  => self::eingestellt($pfad, $database, $config),
            default                       => true,
        };
    }

    /**
     * Darf in diesen Ordner geschrieben werden?
     *
     * Ausprobiert, nicht erfragt: is_writable() sieht unter Windows nur das
     * Schreibschutz-Merkmal, keine Zugriffsrechte, und meldet einen Ordner
     * auch dann als beschreibbar, wenn das Dienstkonto dort nichts anlegen
     * darf. Die Probe ist eine leere Datei, die sofort wieder verschwindet.
     */
    public static function beschreibbar(string $ordner): bool
    {
        if ($ordner === '' || !is_dir($ordner)) {
            return false;
        }

        $probe  = rtrim($ordner, '/\\') . DIRECTORY_SEPARATOR . '.foyer-schreibprobe-' . bin2hex(random_bytes(4));
        $handle = @fopen($probe, 'xb');

        if ($handle === false) {
            return false;
        }

        fclose($handle);
        @unlink($probe);

        return true;
    }

    /**
     * Freier Platz auf dem Laufwerk dieses Pfads, oder null ohne Auskunft.
     *
     * Existiert der Pfad nicht (mehr), wird der naechste vorhandene Ordner
     * darueber gefragt: es geht um das Laufwerk, nicht um den Ordner.
     */
    public static function frei(string $pfad): ?int
    {
        for ($ordner = $pfad, $schritte = 0; $ordner !== '' && $schritte < 8; $schritte++) {
            if (is_dir($ordner)) {
                $frei = @disk_free_space($ordner);

                return $frei === false ? null : (int) $frei;
            }

            $hoeher = dirname($ordner);

            if ($hoeher === $ordner) {
                break;
            }

            $ordner = $hoeher;
        }

        return null;
    }

    /**
     * Wie viel frei sein muss, um eine Datei dieser Groesse abzulegen.
     *
     * Dazu ein Polster: Plex, das Betriebssystem und der Download-Client
     * brauchen auf derselben Platte auch noch Luft, und eine bis aufs letzte
     * Byte volle Platte richtet mehr Schaden an als ein Import, der wartet.
     */
    public static function mitPolster(int $bytes): int
    {
        return $bytes + max(512 * 1024 ** 2, (int) ($bytes * 0.02));
    }

    /** @param string $was «unrar» oder «wurzel:<Medientyp>» */
    private static function eingestellt(string $was, Database $database, Config $config): bool
    {
        if ($was === 'unrar') {
            return Entpacker::finde((string) $config->setting('unrar_path', '')) !== '';
        }

        if (str_starts_with($was, 'wurzel:')) {
            return $database->scalar(
                'SELECT 1 FROM root_folder WHERE media_type IN (?, ?) LIMIT 1',
                [substr($was, 7), 'both']
            ) !== null;
        }

        return true;
    }
}
