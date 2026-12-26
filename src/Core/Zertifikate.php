<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Findet das Buendel mit Wurzelzertifikaten.
 *
 * Die Reihenfolge ist Absicht. Vorrang hat immer, was auf dem Server
 * eingerichtet ist; das mitgelieferte Buendel greift erst, wenn davon nichts
 * brauchbar ist.
 *
 * Der Grund: ein mitgeliefertes Buendel altert. Wird eine Zertifizierungsstelle
 * nachtraeglich fuer nicht mehr vertrauenswuerdig erklaert, erfaehrt diese
 * Datei davon nichts, waehrend ein vom Betriebssystem gepflegtes Buendel die
 * Aenderung mitbekommt. Umgekehrt waere es bequemer und schlechter: Foyer
 * wuerde dann auf einem gut gepflegten Server sein eigenes, aelteres Buendel
 * dem aktuellen vorziehen.
 *
 * Dass ueberhaupt eines beiliegt, hat einen praktischen Grund: PHP bringt unter
 * Windows keines mit und holt sich anders als ein Browser auch keines vom
 * Betriebssystem. Ohne Beilage scheitert dort jede HTTPS-Verbindung, bis
 * jemand die php.ini anfasst.
 */
final class Zertifikate
{
    private static ?string $gemerkt = null;
    private static string $herkunft = '';

    /**
     * Der Pfad zum Buendel, oder null, wenn OpenSSL seine Voreinstellung
     * benutzen soll.
     */
    public static function pfad(): ?string
    {
        self::bestimmen();

        return self::$gemerkt;
    }

    /** Woher das benutzte Buendel stammt, fuer die Anzeige. */
    public static function herkunft(): string
    {
        self::bestimmen();

        return self::$herkunft;
    }

    public static function istBeigelegtes(): bool
    {
        self::bestimmen();

        return self::$gemerkt !== null && self::$gemerkt === self::beigelegtes();
    }

    public static function beigelegtes(): string
    {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'cacert.pem';
    }

    /**
     * Der Stand des beigelegten Buendels.
     *
     * Steht in seiner Kopfzeile: "Certificate data from Mozilla as of: ...".
     */
    public static function stand(): ?int
    {
        $datei = self::beigelegtes();

        if (!is_file($datei)) {
            return null;
        }

        $kopf = (string) file_get_contents($datei, false, null, 0, 400);

        if (preg_match('/as of:\s*(.+?)\s*$/m', $kopf, $treffer) !== 1) {
            return null;
        }

        $zeit = strtotime($treffer[1]);

        return $zeit === false ? null : $zeit;
    }

    /**
     * Ein Buendel, das aelter als ein Jahr ist, sollte erneuert werden.
     *
     * Kein Fehler, aber ein Hinweis: bis dahin haben sich die Wurzeln in aller
     * Regel mehrfach geaendert.
     */
    public static function veraltet(): bool
    {
        $stand = self::stand();

        return $stand !== null && $stand < time() - 365 * 86400;
    }

    public static function standLesbar(): string
    {
        $stand = self::stand();

        return $stand === null ? 'unbekannt' : date('d.m.Y', $stand);
    }

    private static function bestimmen(): void
    {
        if (self::$herkunft !== '') {
            return;
        }

        // 1. Was in der php.ini steht, hat Vorrang. Wer das eintraegt, hat es
        //    bewusst getan und pflegt die Datei vermutlich auch.
        foreach (['curl.cainfo', 'openssl.cafile'] as $einstellung) {
            $wert = trim((string) ini_get($einstellung));

            if ($wert !== '' && is_file($wert)) {
                self::$gemerkt  = $wert;
                self::$herkunft = "$einstellung = $wert";

                return;
            }
        }

        // 2. Die Voreinstellung von OpenSSL. Unter Linux ist sie in aller Regel
        //    vorhanden und wird vom Paketverwalter aktuell gehalten.
        $vorgabe = (string) (openssl_get_cert_locations()['default_cert_file'] ?? '');

        if ($vorgabe !== '' && is_file($vorgabe)) {
            self::$gemerkt  = null; // null heisst: curl soll selbst suchen
            self::$herkunft = 'Voreinstellung des Systems (' . $vorgabe . ')';

            return;
        }

        // 3. Das beigelegte Buendel. Der Regelfall unter Windows.
        $beigelegt = self::beigelegtes();

        if (is_file($beigelegt)) {
            self::$gemerkt  = $beigelegt;
            self::$herkunft = 'beigelegt in tools, Stand ' . self::standLesbar();

            return;
        }

        self::$gemerkt  = null;
        self::$herkunft = 'keines gefunden';
    }
}
