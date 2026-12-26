<?php

declare(strict_types=1);

namespace App\Web;

/**
 * Angaben ueber die laufende Anfrage.
 *
 * Es geht um eine einzige Frage, die ueberraschend oft falsch beantwortet
 * wird: laeuft diese Anfrage ueber HTTPS?
 *
 * Der uebliche Weg, $_SERVER['HTTPS'] auf "gesetzt" zu pruefen, geht unter
 * IIS schief. Apache laesst den Wert bei einer ungesicherten Verbindung weg,
 * IIS setzt ihn auf die Zeichenkette "off". Wer nur auf Vorhandensein prueft,
 * haelt dort jede Verbindung fuer gesichert. Die Folgen sind unangenehm und
 * schwer zu deuten: Sitzungs- und CSRF-Cookies bekommen das Merkmal secure
 * und werden vom Browser ueber HTTP nie zurueckgeschickt, und zurueckfuehrende
 * Adressen zeigen auf https://, wo gar nichts lauscht.
 */
final class Anfrage
{
    public static function istGesichert(): bool
    {
        // Der Reihe nach: IIS und Apache, dann der Port, dann ein
        // vorgelagerter Proxy oder Lastverteiler.
        $https = strtolower(trim((string) ($_SERVER['HTTPS'] ?? '')));

        if ($https !== '' && $https !== 'off' && $https !== '0') {
            return true;
        }

        if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }

        foreach (['HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_SCHEME'] as $kopfzeile) {
            if (strtolower(trim((string) ($_SERVER[$kopfzeile] ?? ''))) === 'https') {
                return true;
            }
        }

        return strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? ''))) === 'on';
    }

    /**
     * Von welchen Adressen die Anfrage kommt, auch hinter einem Proxy auf
     * demselben Rechner.
     *
     * Steht etwa IIS mit ARR oder ein nginx davor, kommt jede Anfrage als
     * Loopback an, und wer nur REMOTE_ADDR liest, haelt das Internet fuer das
     * eigene Netz. Die Kopfzeilen des Proxys (X-Forwarded-For, Forwarded,
     * X-Real-IP) sind aber frei erfindbar. Gelesen werden sie deshalb nur,
     * wenn die Verbindung selbst von diesem Rechner kommt: das laesst sich von
     * aussen nicht vortaeuschen. Massgeblich ist jeweils der letzte Eintrag,
     * den der eigene Proxy angehaengt hat, nicht der erste, den der Absender
     * mitschicken konnte. ARR haengt die Portnummer an; sie wird abgetrennt.
     *
     * Welche der Kopfzeilen der Proxy setzt, weiss Foyer nicht. nginx setzt
     * oft nur X-Real-IP und reicht ein X-Forwarded-For des Absenders
     * unveraendert durch. Gaelte die erste brauchbare Angabe, kaeme ein
     * erfundenes «X-Forwarded-For: 192.168.1.5» so durch. Deshalb kommt jede
     * Angabe zurueck, und wer prueft, verlangt, dass alle passen. Was keine
     * Adresse ist, kommt als '' zurueck: im Zweifel nein.
     *
     * @param array<string, mixed>|null $server ohne Angabe $_SERVER
     * @return list<string>
     */
    public static function absenderAdressen(?array $server = null): array
    {
        $server ??= $_SERVER;
        $direkt = trim((string) ($server['REMOTE_ADDR'] ?? ''));

        if (!self::istLoopback($direkt)) {
            return [$direkt];
        }

        $kandidaten = [];
        $weiter     = trim((string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''));

        if ($weiter !== '') {
            $teile        = array_values(array_filter(array_map('trim', explode(',', $weiter))));
            $kandidaten[] = $teile === [] ? '' : (string) end($teile);
        }

        // RFC 7239: «Forwarded: for=192.0.2.60;proto=http, for="[2001:db8::1]:4711"»
        $forwarded = trim((string) ($server['HTTP_FORWARDED'] ?? ''));

        if ($forwarded !== '') {
            $kandidaten[] = preg_match_all('/for="?([^;,"]+)"?/i', $forwarded, $treffer) > 0
                ? (string) end($treffer[1])
                : '';
        }

        $echt = trim((string) ($server['HTTP_X_REAL_IP'] ?? ''));

        if ($echt !== '') {
            $kandidaten[] = $echt;
        }

        if ($kandidaten === []) {
            return [$direkt];
        }

        return array_map(static function (string $kandidat): string {
            // Den Zonenindex einer link-lokalen Adresse («fe80::1%11») ab.
            $adresse = (string) preg_replace('/%[0-9A-Za-z._-]+$/', '', self::ohnePort($kandidat));

            return filter_var($adresse, FILTER_VALIDATE_IP) !== false ? $adresse : '';
        }, $kandidaten);
    }

    private static function istLoopback(string $adresse): bool
    {
        $adresse = (string) preg_replace('/^::ffff:/i', '', $adresse);

        return $adresse === '::1' || str_starts_with($adresse, '127.');
    }

    /** «192.0.2.1:8080» und «[2001:db8::1]:443» ohne Port. */
    private static function ohnePort(string $wert): string
    {
        $wert = trim($wert);

        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $wert, $treffer) === 1) {
            return $treffer[1];
        }

        if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $wert, $treffer) === 1) {
            return $treffer[1];
        }

        return $wert;
    }

    /** Der Keks, in dem die gewaehlte Ansicht steht. */
    public const ANSICHT = 'foyer_ansicht';

    /**
     * Die Ansicht fuer den Fernseher.
     *
     * Gesetzt wird sie von /login/tv, der Adresse, die die App auf dem
     * Fernseher oeffnet. Geraten wird hier nichts: ein Fernseher mit Browser
     * soll nicht ungefragt in einer Ansicht landen, die nur mit Pfeiltasten
     * bedient wird.
     *
     * Der Keks allein genuegt nicht, die Anfrage muss auch von einem Fernseher
     * kommen. Bis 0.8.26 reichte ein einziger Aufruf von /login/tv am Rechner,
     * und dieser Browser zeigte ein Jahr lang die Fernsehansicht.
     */
    public static function istTv(): bool
    {
        return str_starts_with((string) ($_COOKIE[self::ANSICHT] ?? ''), 'tv') && self::vomFernseher();
    }

    /** Ein Fernseher von Samsung nennt in der Kennung «SMART-TV» und «Tizen». */
    public static function vomFernseher(): bool
    {
        return preg_match('/SMART-TV|Tizen/i', (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')) === 1;
    }

    /**
     * Handyansicht oder Schreibtisch?
     *
     * Entschieden wird ueber einen Keks, den ein kleines Skript nach der
     * Fensterbreite setzt — nicht ueber die Kennung des Browsers. Die luegt
     * regelmaessig, kennt kein geteiltes Fenster und weiss nichts davon, dass
     * jemand sein Fenster gerade schmaler zieht.
     *
     * Vor dem ersten Keks entscheidet der Wink des Browsers («Sec-CH-UA-Mobile»
     * oder ein Hinweis in der Kennung). Der ist ungenau, aber besser als
     * blindes Raten — und das Skript berichtigt ihn beim ersten Laden.
     */
    public static function istHandy(): bool
    {
        $keks = (string) ($_COOKIE[self::ANSICHT] ?? '');

        // Der Fernseher meldet sich weder als Telefon noch als Schreibtisch.
        // Steht sein Keks in einem anderen Browser, zaehlt er dort nicht.
        if (str_starts_with($keks, 'tv')) {
            if (self::vomFernseher()) {
                return false;
            }

            $keks = '';
        }

        // «-fest» heisst: von Hand gewaehlt. Das Skript, das sonst nach der
        // Fensterbreite umschaltet, laesst solche Werte in Ruhe — sonst
        // koennte man am Schreibtisch die Handyansicht gar nicht ansehen,
        // weil sie sich beim ersten Laden selbst zurueckstellt.
        if (str_starts_with($keks, 'handy')) {
            return true;
        }

        if (str_starts_with($keks, 'schreibtisch')) {
            return false;
        }

        if (($_SERVER['HTTP_SEC_CH_UA_MOBILE'] ?? '') === '?1') {
            return true;
        }

        return preg_match(
            '/Android|iPhone|iPod|Windows Phone|IEMobile|BlackBerry/i',
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
        ) === 1;
    }

    public static function schema(): string
    {
        return self::istGesichert() ? 'https' : 'http';
    }

    /**
     * Der Host samt Port, wie ihn der Browser gesehen hat.
     *
     * HTTP_HOST enthaelt den Port bereits, wenn er vom Standard abweicht.
     * Fehlt die Kopfzeile, wird aus Servername und Port zusammengesetzt.
     */
    public static function host(): string
    {
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));

        if ($host !== '') {
            return $host;
        }

        $name = trim((string) ($_SERVER['SERVER_NAME'] ?? 'localhost'));
        $port = (int) ($_SERVER['SERVER_PORT'] ?? 0);
        $standard = self::istGesichert() ? 443 : 80;

        return $port === 0 || $port === $standard ? $name : "$name:$port";
    }

    /** Die vollstaendige Adresse zu einem Pfad innerhalb der Anwendung. */
    public static function adresse(string $pfad, string $urlBase = ''): string
    {
        return self::schema() . '://' . self::host() . rtrim($urlBase, '/') . '/' . ltrim($pfad, '/');
    }
}
