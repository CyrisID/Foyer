<?php

declare(strict_types=1);

namespace App\Testing;

use App\Core\HttpClientInterface;
use App\Core\HttpResponse;

/**
 * Ersatz fuer einen echten Newznab-Indexer.
 *
 * Liefert Releases in genau der XML-Form, die ein Indexer zurueckgibt, samt
 * newznab-Attributen. Der Bestand ist absichtlich gemischt: brauchbare
 * Releases, zu grosse, zu kleine, gesperrte, doppelte in verschiedenen
 * Qualitaeten und solche, die zu gar keinem Eintrag der Bibliothek passen.
 */
final class FakeNewznabHttp implements HttpClientInterface
{
    /** @var list<array{title:string, size:int, ageDays:int}> */
    private array $catalogue;

    /** @var list<string> */
    public array $queries = [];

    public function __construct()
    {
        $gb = 1024 * 1024 * 1024;

        $this->catalogue = [
            // Fehlende Folgen von The Exilant, Staffel 5.
            ['title' => 'The.Exilant.S05E05.1080p.WEB-DL.DDP5.1.H.264-GrA', 'size' => 2200 * 1024 * 1024, 'ageDays' => 3],
            ['title' => 'The.Exilant.S05E05.2160p.WEB-DL.DDP5.1.HDR.HEVC-GrA', 'size' => 9 * $gb, 'ageDays' => 2],
            ['title' => 'The.Exilant.S05E06.1080p.WEB-DL.DDP5.1.H.264-GrA', 'size' => 2100 * 1024 * 1024, 'ageDays' => 4],
            // Bereits vorhanden in derselben Qualitaet: darf nicht geholt werden.
            ['title' => 'The.Exilant.S05E01.1080p.WEB-DL.DDP5.1.H.264-GrA', 'size' => 2200 * 1024 * 1024, 'ageDays' => 9],
            // Echte Aufwertung fuer eine vorhandene Folge.
            ['title' => 'The.Exilant.S05E02.2160p.WEB-DL.DDP5.1.HDR.HEVC-GrA', 'size' => 9 * $gb, 'ageDays' => 5],
            // Viel zu klein fuer 1080p: muss an der Groessenpruefung scheitern.
            ['title' => 'The.Exilant.S05E07.1080p.WEB-DL.DDP5.1.H.264-KLEIN', 'size' => 40 * 1024 * 1024, 'ageDays' => 3],
            // Rohes Datentraegerabbild.
            ['title' => 'The.Exilant.S05E08.COMPLETE.BLURAY-BDMV', 'size' => 40 * $gb, 'ageDays' => 6],
            // Qualitaet nicht erkennbar.
            ['title' => 'The.Exilant.S05E09.irgendwas-ohne-angaben', 'size' => 2 * $gb, 'ageDays' => 2],
            // Chronisten, fehlende Folgen.
            ['title' => 'Chronisten.S01E03.720p.BluRay.x264-MUSTERHD', 'size' => 1800 * 1024 * 1024, 'ageDays' => 40],
            ['title' => 'Chronisten.S01E04.720p.BluRay.x264-MUSTERHD', 'size' => 1750 * 1024 * 1024, 'ageDays' => 40],
            // Steht auf der Sperrliste (wird im Test eingetragen).
            ['title' => 'Chronisten.S01E05.720p.BluRay.x264-BADRIP', 'size' => 1700 * 1024 * 1024, 'ageDays' => 30],
            // Gehoert zu keinem Eintrag der Bibliothek.
            ['title' => 'Irgendeine.Andere.Serie.S01E01.1080p.WEB-DL-XYZ', 'size' => 1500 * 1024 * 1024, 'ageDays' => 1],
            ['title' => 'Ein.Voellig.Unbekannter.Film.2024.1080p.BluRay-ABC', 'size' => 8 * $gb, 'ageDays' => 1],
            // Ganze Staffel als Paket.
            ['title' => 'Damm.S01.COMPLETE.GERMAN.2160p.NF.WEBRip.x265-GRUPPE', 'size' => 60 * $gb, 'ageDays' => 20],
            // Film, der noch fehlt, in zwei Fassungen.
            ['title' => 'Nebelkind.2024.1080p.WEB-DL.DDP5.1.H.264-MUSTER', 'size' => 6 * $gb, 'ageDays' => 8],
            ['title' => 'Nebelkind.2024.2160p.WEB-DL.DDP5.1.HDR.HEVC-MUSTER', 'size' => 22 * $gb, 'ageDays' => 7],
        ];
    }

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        $mode = (string) ($query['t'] ?? '');
        $this->queries[] = $mode . ':' . ($query['q'] ?? $query['tvdbid'] ?? $query['tmdbid'] ?? $query['imdbid'] ?? '');

        if ($mode === 'caps') {
            return $this->xml('<caps><server title="Testindexer"/></caps>');
        }

        $items = '';

        foreach ($this->catalogue as $entry) {
            if (!$this->matchesQuery($entry['title'], $query)) {
                continue;
            }

            $published = gmdate('D, d M Y H:i:s O', time() - $entry['ageDays'] * 86400);
            $safe      = htmlspecialchars($entry['title'], ENT_XML1);

            $items .= <<<XML
                <item>
                    <title>$safe</title>
                    <guid>https://indexer.test/details/{$this->slug($entry['title'])}</guid>
                    <link>https://indexer.test/getnzb/{$this->slug($entry['title'])}.nzb</link>
                    <pubDate>$published</pubDate>
                    <enclosure url="https://indexer.test/getnzb/{$this->slug($entry['title'])}.nzb"
                               length="{$entry['size']}" type="application/x-nzb"/>
                    <newznab:attr name="size" value="{$entry['size']}"/>
                    <newznab:attr name="category" value="5040"/>
                </item>
                XML;
        }

        return $this->xml(
            '<rss xmlns:newznab="http://www.newznab.com/DTD/2010/feeds/attributes/">'
            . "<channel><title>Testindexer</title>$items</channel></rss>"
        );
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        return new HttpResponse(405, '{}', 'application/json');
    }

    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        return new HttpResponse(405, '{}', 'application/json');
    }

    /** @param array<string, string|int|bool|null> $query */
    private function matchesQuery(string $title, array $query): bool
    {
        $mode = (string) ($query['t'] ?? '');

        // Der RSS-Abruf liefert alles, eine Suche nur Passendes.
        if ($mode === 'search' && !isset($query['q'])) {
            return true;
        }

        $needle = (string) ($query['q'] ?? '');

        if ($needle !== '') {
            $words = preg_split('/\s+/', mb_strtolower($needle)) ?: [];

            foreach ($words as $word) {
                if ($word !== '' && !str_contains(mb_strtolower($title), $word)) {
                    return false;
                }
            }

            return true;
        }

        // Suche über tvdbid/tmdbid: der Testindexer kennt die Zuordnung nicht
        // und liefert deshalb alles; die Zuordnung prüft die Anwendung selbst.
        if (isset($query['season'])) {
            $season  = sprintf('S%02d', (int) $query['season']);
            $episode = isset($query['ep']) ? sprintf('E%02d', (int) $query['ep']) : '';

            return str_contains($title, $season . $episode);
        }

        return true;
    }

    private function slug(string $title): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $title));
    }

    private function xml(string $body): HttpResponse
    {
        return new HttpResponse(200, '<?xml version="1.0" encoding="UTF-8"?>' . $body, 'application/xml');
    }
}
