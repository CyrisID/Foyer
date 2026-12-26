<?php

declare(strict_types=1);

namespace App\Web;

use App\Core\Database;

/**
 * Bremst das Durchprobieren von Kennwoertern.
 *
 * Im Heimnetz ist das entbehrlich. Steht Foyer im offenen Netz, findet der
 * erste Scanner es innerhalb von Stunden — ohne Bremse kann er dann beliebig
 * viele Kennwoerter versuchen, und ein schwaches faellt irgendwann.
 *
 * Gezaehlt wird nach Absenderadresse UND nach Benutzername. Beides ist noetig:
 * ohne die Adresse koennte jemand hundert Konten je einmal durchprobieren,
 * ohne den Namen koennte er ein Konto von hundert Adressen aus angehen.
 *
 * Die Wartezeit waechst mit den Versuchen, statt hart zu sperren. Eine harte
 * Sperre waere eine Waffe gegen den rechtmaessigen Benutzer: wer sie ausloest,
 * sperrt damit den Kontoinhaber aus.
 */
final class Anmeldebremse
{
    /** Ab so vielen Fehlversuchen im Zeitfenster wird gewartet. */
    private const SCHWELLE = 5;

    /** Das Zeitfenster, in dem Fehlversuche zaehlen. */
    private const FENSTER_MINUTEN = 15;

    /** Laenger als das wartet niemand, auch nach hundert Versuchen nicht. */
    private const HOECHSTWARTEZEIT = 900;

    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Wie viele Sekunden noch gewartet werden muss. Null heisst: freie Bahn.
     */
    public function wartezeit(string $benutzername): int
    {
        $ip = $this->adresse();

        $fehl = (int) $this->database->scalar(
            'SELECT COUNT(*) FROM login_attempt
              WHERE erfolgreich = 0
                AND versucht_am > DATE_SUB(NOW(), INTERVAL ? MINUTE)
                AND (ip = ? OR username = ?)',
            [self::FENSTER_MINUTEN, $ip, $benutzername]
        );

        if ($fehl < self::SCHWELLE) {
            return 0;
        }

        // Verdoppelnd: 5 Versuche 2 Sekunden, 6 vier, 7 acht ... bis zur
        // Obergrenze. Wer sich vertippt hat, merkt kaum etwas; wer eine Liste
        // durchgeht, kommt nicht weit.
        $stufe = min($fehl - self::SCHWELLE, 20);
        $warte = min(2 ** ($stufe + 1), self::HOECHSTWARTEZEIT);

        $letzter = (string) $this->database->scalar(
            'SELECT MAX(versucht_am) FROM login_attempt
              WHERE erfolgreich = 0
                AND versucht_am > DATE_SUB(NOW(), INTERVAL ? MINUTE)
                AND (ip = ? OR username = ?)',
            [self::FENSTER_MINUTEN, $ip, $benutzername]
        );

        // Ueber Uhr::vergangenSeit(): in der doppelten Stunde am Ende der
        // Sommerzeit las PHP den letzten Versuch eine Stunde in die Zukunft,
        // und aus zwei Sekunden Wartezeit wurde eine Stunde.
        $rest = $warte - \App\Core\Uhr::vergangenSeit($letzter);

        return max(0, min($warte, $rest));
    }

    public function merken(string $benutzername, bool $erfolgreich): void
    {
        $this->database->insert('login_attempt', [
            'ip'          => $this->adresse(),
            'username'    => mb_substr($benutzername, 0, 190),
            'erfolgreich' => $erfolgreich ? 1 : 0,
            'versucht_am' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Die Absenderadresse als Rohbytes.
     *
     * Als Bytes und nicht als Text, damit «::1» und «0:0:0:0:0:0:0:1»
     * dieselbe Adresse sind — sonst zaehlte dieselbe Herkunft doppelt.
     *
     * Kopfzeilen wie X-Forwarded-For werden bewusst NICHT gelesen: sie sind
     * frei erfindbar, und wer sie setzen kann, umginge die Bremse mit jeder
     * Anfrage. Steht spaeter ein Proxy davor, muss die Bremse dort greifen.
     *
     * Bei IPv6 zaehlt das Netz, nicht die einzelne Adresse. Ein Anschluss
     * bekommt dort mindestens ein /64, also 2 hoch 64 Adressen: wer fuer
     * jeden Versuch eine andere nimmt, war fuer den Zaehler jedes Mal ein
     * neuer Absender, und es bremste nur noch der Benutzername. Deshalb
     * werden die hinteren acht Bytes genullt. Eine IPv4-Adresse in
     * IPv6-Schreibweise («::ffff:192.0.2.1») bleibt, was sie ist.
     */
    private function adresse(): string
    {
        return self::zaehladresse((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
    }

    /** Die Adresse, unter der gezaehlt wird, als Rohbytes. */
    public static function zaehladresse(string $roh): string
    {
        // Der Zonenindex einer link-lokalen Adresse («fe80::1%11») gehoert
        // nicht zur Adresse; mit ihm scheitert inet_pton unter Windows.
        $bin = @inet_pton((string) preg_replace('/%.*$/', '', trim($roh)));

        if ($bin === false) {
            return "\0\0\0\0";
        }

        if (strlen($bin) !== 16) {
            return $bin;
        }

        // «::ffff:a.b.c.d» ist IPv4 und zaehlt als die vier Bytes, als die
        // dieselbe Adresse ohne Umweg ankaeme.
        if (str_starts_with($bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            return substr($bin, 12);
        }

        return substr($bin, 0, 8) . "\0\0\0\0\0\0\0\0";
    }
}
