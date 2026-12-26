<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Prueft, ob PHP eine gesicherte Verbindung nach draussen aufbauen kann.
 *
 * Unter Windows liefert PHP kein Buendel mit Wurzelzertifikaten mit, und
 * anders als ein Browser holt es sich auch keines vom Betriebssystem. Ohne
 * eingetragenes Buendel scheitert jede HTTPS-Verbindung mit
 * "unable to get local issuer certificate" — Indexer, Metadaten, Plex, alles.
 *
 * Der Fehler sieht dabei jedes Mal anders aus, je nachdem, wo er auftritt.
 * Deshalb wird er einmal an einer Stelle festgestellt und benannt, statt an
 * fuenf Stellen als raetselhafte Meldung durchzuschlagen.
 *
 * Nicht abschalten. Ohne Pruefung des Zertifikats liesse sich jede Verbindung
 * unterwegs mitlesen und veraendern; der API-Schluessel des Indexers stuende
 * dann im Klartext beim Nachbarn. Das Buendel einzutragen dauert eine Minute.
 */
final class TlsProbe
{
    /**
     * Adressen, die Foyer ohnehin anspricht. Zwei, damit ein einzelner
     * Ausfall nicht als Zertifikatsproblem gedeutet wird.
     *
     * @var list<string>
     */
    private const ZIELE = [
        'https://www.omdbapi.com/',
        'https://api.themoviedb.org/3/configuration',
    ];

    public function __construct(private readonly ?HttpClientInterface $http = null)
    {
    }

    /**
     * @return array{ok:bool, grund:string, meldung:string, rat:string}
     *         grund ist 'ok', 'zertifikat' oder 'unerreichbar'.
     */
    public function pruefe(): array
    {
        $http    = $this->http ?? new HttpClient(timeoutSeconds: 15);
        $letzter = '';

        foreach (self::ZIELE as $ziel) {
            try {
                $http->get($ziel);

                return [
                    'ok'      => true,
                    'grund'   => 'ok',
                    'meldung' => 'gesicherte Verbindungen möglich',
                    'rat'     => '',
                ];
            } catch (\Throwable $fehler) {
                $letzter = $fehler->getMessage();

                // Ein Zertifikatsfehler ist kein Netzproblem und tritt an
                // jedem Ziel gleich auf. Weitersuchen bringt nichts.
                if (self::istZertifikatsfehler($letzter)) {
                    return [
                        'ok'      => false,
                        'grund'   => 'zertifikat',
                        'meldung' => $letzter,
                        'rat'     => self::rat(),
                    ];
                }
            }
        }

        return [
            'ok'      => false,
            'grund'   => 'unerreichbar',
            'meldung' => $letzter !== '' ? $letzter : 'keine Antwort',
            'rat'     => 'Kein Zertifikatsproblem, sondern gar keine Verbindung nach draussen. '
                . 'Prüfe Netz, Namensauflösung und ob eine Firewall dazwischensteht.',
        ];
    }

    public static function istZertifikatsfehler(string $meldung): bool
    {
        foreach ([
            'local issuer certificate',
            'certificate verify failed',
            'unable to get',
            'SSL certificate problem',
            'self signed certificate',
            'CA cert',
        ] as $muster) {
            if (stripos($meldung, $muster) !== false) {
                return true;
            }
        }

        return false;
    }

    /** Der Weg zur Behebung, an einer Stelle formuliert. */
    public static function rat(): string
    {
        return 'PHP bringt unter Windows kein Bündel mit Wurzelzertifikaten mit und holt sich '
            . 'auch keines vom Betriebssystem. Lade cacert.pem von https://curl.se/docs/caextract.html, '
            . 'lege es etwa nach C:\\PHP\\extras\\ssl\\cacert.pem und trage es in der php.ini ein: '
            . 'curl.cainfo = "C:\\PHP\\extras\\ssl\\cacert.pem" und '
            . 'openssl.cafile = "C:\\PHP\\extras\\ssl\\cacert.pem". Danach den Anwendungspool und '
            . 'den Hintergrunddienst neu starten. Die Prüfung des Zertifikats abzuschalten ist keine '
            . 'Lösung: dann liesse sich jede Verbindung unterwegs mitlesen, samt API-Schlüssel.';
    }
}
