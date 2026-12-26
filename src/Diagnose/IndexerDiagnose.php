<?php

declare(strict_types=1);

namespace App\Diagnose;

use App\Core\HttpClientInterface;

/**
 * Prueft einen Newznab-Indexer in Stufen.
 *
 * Der Sinn der Stufen: bei einem Fehlschlag soll klar sein, wie weit es
 * gekommen ist. Ein Tippfehler in der Adresse, ein abgelehnter Schluessel und
 * ein Indexer ohne Serienkategorien sehen von aussen alle gleich aus ("es
 * kommt nichts"), verlangen aber ganz verschiedene Massnahmen.
 *
 * Gestoppt wird nach der ersten gescheiterten Stufe. Alles Weitere wuerde
 * ohnehin scheitern und nur Rauschen erzeugen.
 */
final class IndexerDiagnose
{
    /** Kategorien, mit denen Foyer etwas anfangen kann. */
    private const FILM_KATEGORIEN  = [2000];
    private const SERIE_KATEGORIEN = [5000];

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public function pruefe(string $adresse, string $schluessel): Befund
    {
        $mitschrift = new MitschreibenderHttpClient($this->http);
        $mitschrift->verbirg($schluessel);

        $stufen   = [];
        $gefunden = [];

        // --- 1  Sieht die Adresse überhaupt nach einer aus? ----------------
        $adresse = rtrim(trim($adresse), '/');

        if ($adresse === '') {
            return new Befund([Stufe::fehler('Adresse', 'Es ist keine Adresse eingetragen.')], []);
        }

        if (!preg_match('#^https?://#i', $adresse)) {
            return new Befund([Stufe::fehler(
                'Adresse',
                "«{$adresse}» beginnt nicht mit http:// oder https://.",
                'Trage die vollständige Adresse ein, etwa https://indexer.example.'
            )], []);
        }

        // Ein häufiger Fehler: die Adresse endet auf /api, weil sie aus der
        // Anleitung des Indexers kopiert wurde. Foyer hängt /api selbst an.
        if (preg_match('#/api/?$#i', $adresse)) {
            $adresse = (string) preg_replace('#/api/?$#i', '', $adresse);

            $stufen[] = Stufe::hinweis(
                'Adresse',
                "Die Adresse endete auf /api. Foyer hängt das selbst an, deshalb wird «{$adresse}» verwendet.",
                'Trage künftig nur die Grundadresse ein.'
            );
        } else {
            $stufen[] = Stufe::ok('Adresse', $adresse);
        }

        $gefunden['url'] = $adresse;

        // --- 2  Antwortet dort überhaupt etwas? ---------------------------
        try {
            $antwort = $mitschrift->get($adresse . '/api', ['t' => 'caps']);
        } catch (\Throwable $fehler) {
            $stufen[] = Stufe::fehler(
                'Erreichbarkeit',
                $fehler->getMessage(),
                $this->ratZurErreichbarkeit($fehler->getMessage(), $adresse)
            );

            return new Befund($stufen, $mitschrift->aufrufe(), $gefunden);
        }

        $dauer = $mitschrift->letzterAufruf()?->dauerMs ?? 0;

        if ($antwort->status >= 500) {
            $stufen[] = Stufe::fehler(
                'Erreichbarkeit',
                "Der Server antwortete mit HTTP {$antwort->status}.",
                'Das ist ein Fehler auf Seiten des Indexers. Versuch es später erneut.'
            );

            return new Befund($stufen, $mitschrift->aufrufe(), $gefunden);
        }

        if ($antwort->status === 404) {
            $stufen[] = Stufe::fehler(
                'Erreichbarkeit',
                "Unter $adresse/api liegt nichts (HTTP 404).",
                'Prüfe die Adresse. Manche Indexer erwarten einen Unterpfad, etwa https://server/newznab.'
            );

            return new Befund($stufen, $mitschrift->aufrufe(), $gefunden);
        }

        $stufen[] = Stufe::ok('Erreichbarkeit', "Antwort in {$dauer} ms", $dauer);

        // --- 3  Ist es ein Newznab? ---------------------------------------
        $caps = $this->alsXml($antwort->body);

        if ($caps === null) {
            $anfang = trim(substr($antwort->body, 0, 80));

            $stufen[] = Stufe::fehler(
                'Newznab-Schnittstelle',
                'Die Antwort ist kein auswertbares XML. Sie beginnt mit: ' . ($anfang ?: '(leer)'),
                str_contains(strtolower($antwort->body), '<html')
                    ? 'Es kam eine HTML-Seite zurück. Meist zeigt die Adresse auf die Weboberfläche '
                      . 'des Indexers statt auf seine Schnittstelle.'
                    : 'Prüfe, ob die Adresse wirklich zu einem Newznab-Indexer gehört.'
            );

            return new Befund($stufen, $mitschrift->aufrufe(), $gefunden);
        }

        // Newznab meldet Fehler als XML mit einem error-Element, oft mit
        // HTTP 200. Ohne diese Prüfung sähe alles in Ordnung aus.
        $fehlerElement = $this->newznabFehler($caps);

        if ($fehlerElement !== null) {
            [$code, $beschreibung] = $fehlerElement;

            $stufen[] = Stufe::fehler(
                'Newznab-Schnittstelle',
                "Der Indexer meldet Fehler $code: $beschreibung",
                $this->ratZumFehlercode($code)
            );

            return new Befund($stufen, $mitschrift->aufrufe(), $gefunden);
        }

        // Es genuegt nicht, dass die Antwort XML ist: ein Anmeldeformular kann
        // wohlgeformtes XHTML sein und ginge sonst als Indexer durch. Ein
        // caps-Dokument heisst caps und hat Kategorien.
        if (strtolower($caps->getName()) !== 'caps') {
            $stufen[] = Stufe::fehler(
                'Newznab-Schnittstelle',
                sprintf('Die Antwort ist kein caps-Dokument, sondern beginnt mit <%s>.', $caps->getName()),
                strtolower($caps->getName()) === 'html'
                    ? 'Es kam eine HTML-Seite zurück. Meist zeigt die Adresse auf die Weboberfläche '
                      . 'des Indexers statt auf seine Schnittstelle.'
                    : 'Prüfe, ob die Adresse wirklich zu einem Newznab-Indexer gehört.'
            );

            return new Befund($stufen, $mitschrift->aufrufe(), $gefunden);
        }

        $server = (string) ($caps->server['title'] ?? $caps->server['version'] ?? '');

        $stufen[] = Stufe::ok(
            'Newznab-Schnittstelle',
            $server !== '' ? "erkannt: $server" : 'erkannt'
        );

        // --- 4  Wird der Schlüssel angenommen? ----------------------------
        if (trim($schluessel) === '') {
            $stufen[] = Stufe::fehler(
                'Schlüssel',
                'Es ist kein API-Schlüssel eingetragen.',
                'Der Schlüssel steht im Profil deines Indexer-Kontos.'
            );

            return new Befund($stufen, $mitschrift->aufrufe(), $gefunden);
        }

        try {
            $antwort = $mitschrift->get($adresse . '/api', [
                't' => 'search', 'apikey' => $schluessel, 'limit' => 1,
            ]);
        } catch (\Throwable $fehler) {
            $stufen[] = Stufe::fehler('Schlüssel', $fehler->getMessage());

            return new Befund($stufen, $mitschrift->aufrufe(), $gefunden);
        }

        $suche = $this->alsXml($antwort->body);

        if ($antwort->status === 401 || $antwort->status === 403) {
            // Den Grund mitnehmen, wenn der Indexer ihn nennt (NNTmux tut das).
            $grund = $suche === null ? null : $this->newznabFehler($suche);

            $stufen[] = Stufe::fehler(
                'Schlüssel',
                "Der Indexer lehnt den Schlüssel ab (HTTP {$antwort->status}"
                    . ($grund === null ? '' : ", Fehler {$grund[0]}: {$grund[1]}") . ').',
                'Prüfe ihn im Profil deines Indexer-Kontos. Achte auf Leerzeichen beim Kopieren.'
            );

            return new Befund($stufen, $mitschrift->aufrufe(), $gefunden);
        }

        if ($suche !== null && ($fehlerElement = $this->newznabFehler($suche)) !== null) {
            [$code, $beschreibung] = $fehlerElement;

            $stufen[] = Stufe::fehler(
                'Schlüssel',
                "Der Indexer meldet Fehler $code: $beschreibung",
                $this->ratZumFehlercode($code)
            );

            return new Befund($stufen, $mitschrift->aufrufe(), $gefunden);
        }

        $stufen[] = Stufe::ok('Schlüssel', 'wird angenommen');

        // --- 5  Taugen die Kategorien? ------------------------------------
        $kategorien = $this->kategorien($caps);
        $hatFilme   = $this->deckt($kategorien, self::FILM_KATEGORIEN);
        $hatSerien  = $this->deckt($kategorien, self::SERIE_KATEGORIEN);

        $gefunden['kategorien'] = $kategorien;

        if (!$hatFilme && !$hatSerien) {
            $stufen[] = Stufe::fehler(
                'Kategorien',
                'Der Indexer bietet weder eine Film- noch eine Serienkategorie an.',
                'Foyer sucht in Kategorie 2000 (Filme) und 5000 (Serien). '
                . 'Ein Indexer ohne diese ist für Foyer nutzlos.'
            );
        } elseif (!$hatFilme || !$hatSerien) {
            $stufen[] = Stufe::hinweis(
                'Kategorien',
                $hatFilme ? 'Nur Filme, keine Serien.' : 'Nur Serien, keine Filme.',
                'Nutzbar, aber für die fehlende Sorte brauchst du einen zweiten Indexer.'
            );
        } else {
            $stufen[] = Stufe::ok('Kategorien', 'Filme und Serien vorhanden');
        }

        // --- 6  Kommt bei einer echten Suche etwas zurück? ---------------
        try {
            $antwort = $mitschrift->get($adresse . '/api', [
                't'      => $hatSerien ? 'tvsearch' : 'movie',
                'apikey' => $schluessel,
                'cat'    => $hatSerien ? 5000 : 2000,
                'limit'  => 5,
            ]);

            $treffer = $this->trefferzahl($this->alsXml($antwort->body));
            $dauer   = $mitschrift->letzterAufruf()?->dauerMs ?? 0;

            if ($treffer === null) {
                $stufen[] = Stufe::hinweis(
                    'Probeabfrage',
                    'Die Antwort liess sich nicht auswerten.',
                    'Der Indexer ist erreichbar, seine Antwort weicht aber vom Erwarteten ab.'
                );
            } elseif ($treffer === 0) {
                $stufen[] = Stufe::hinweis(
                    'Probeabfrage',
                    'Der Indexer antwortet, liefert aber keine Ergebnisse.',
                    'Bei einer Suche ohne Suchbegriff ist das ungewöhnlich. Prüfe, ob dein Zugang '
                    . 'noch gültig ist oder das Tageskontingent erschöpft.'
                );
            } else {
                $stufen[] = Stufe::ok('Probeabfrage', "$treffer Ergebnisse in {$dauer} ms", $dauer);
            }
        } catch (\Throwable $fehler) {
            $stufen[] = Stufe::hinweis('Probeabfrage', $fehler->getMessage());
        }

        return new Befund($stufen, $mitschrift->aufrufe(), $gefunden);
    }

    private function alsXml(string $rumpf): ?\SimpleXMLElement
    {
        if (trim($rumpf) === '') {
            return null;
        }

        $vorher = libxml_use_internal_errors(true);
        $xml    = simplexml_load_string($rumpf);
        libxml_clear_errors();
        libxml_use_internal_errors($vorher);

        return $xml === false ? null : $xml;
    }

    /** @return array{0:string, 1:string}|null */
    private function newznabFehler(\SimpleXMLElement $xml): ?array
    {
        if ($xml->getName() === 'error') {
            return [(string) $xml['code'], (string) $xml['description']];
        }

        if (isset($xml->error)) {
            return [(string) $xml->error['code'], (string) $xml->error['description']];
        }

        return null;
    }

    private function ratZumFehlercode(string $code): string
    {
        return match ($code) {
            '100'   => 'Der API-Schlüssel wird nicht angenommen.',
            '101'   => 'Das Konto ist gesperrt.',
            '102'   => 'Dem Konto fehlen die Rechte für diese Abfrage.',
            '200'   => 'Der Anfrage fehlt ein Pflichtparameter.',
            '201'   => 'Ein Parameter der Anfrage ist ungültig.',
            '202'   => 'Diese Funktion kennt der Indexer nicht.',
            '203'   => 'Diese Funktion bietet der Indexer nicht an.',
            '300'   => 'Der angeforderte Beitrag existiert nicht mehr.',
            '500'   => 'Das Kontingent an Abfragen ist erschöpft.',
            '501'   => 'Das Kontingent an Downloads ist erschöpft.',
            '910'   => 'Die Schnittstelle des Indexers ist derzeit abgeschaltet.',
            default => 'Der Fehlercode stammt vom Indexer; seine Hilfeseite erklärt ihn.',
        };
    }

    private function ratZurErreichbarkeit(string $meldung, string $adresse): string
    {
        $host = (string) parse_url($adresse, PHP_URL_HOST);

        return match (true) {
            str_contains($meldung, 'resolve host')
                => "Der Name $host lässt sich nicht auflösen. Prüfe die Schreibweise und ob der Server DNS erreicht.",
            str_contains($meldung, 'Connection refused')
                => 'Der Rechner antwortet, aber auf diesem Port lauscht nichts. Prüfe den Port.',
            str_contains($meldung, 'timed out') || str_contains($meldung, 'Timeout')
                => 'Keine Antwort innerhalb der Wartezeit. Meist eine Firewall dazwischen.',
            \App\Core\TlsProbe::istZertifikatsfehler($meldung)
                => \App\Core\TlsProbe::rat(),
            default => 'Prüfe Adresse, Port und ob der Server von hier aus erreichbar ist.',
        };
    }

    /** @return list<int> */
    private function kategorien(\SimpleXMLElement $caps): array
    {
        $ids = [];

        foreach ($caps->categories->category ?? [] as $kategorie) {
            $ids[] = (int) $kategorie['id'];

            foreach ($kategorie->subcat ?? [] as $unter) {
                $ids[] = (int) $unter['id'];
            }
        }

        return $ids;
    }

    /**
     * @param list<int> $vorhanden
     * @param list<int> $gesucht
     */
    private function deckt(array $vorhanden, array $gesucht): bool
    {
        foreach ($gesucht as $id) {
            foreach ($vorhanden as $kandidat) {
                // Newznab gliedert in Tausenderblöcke: 5000 ist Fernsehen,
                // 5030 bis 5080 sind seine Unterkategorien.
                if ($kandidat === $id || (int) floor($kandidat / 1000) === (int) floor($id / 1000)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function trefferzahl(?\SimpleXMLElement $xml): ?int
    {
        if ($xml === null) {
            return null;
        }

        $items = $xml->channel->item ?? null;

        return $items === null ? null : count($items);
    }
}
