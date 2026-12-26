<?php

declare(strict_types=1);

namespace App\Testing;

use App\Core\HttpClientInterface;
use App\Core\HttpResponse;

/**
 * Ein Newznab-Indexer, der Merkmale mitliefert — vor allem die Sprache.
 *
 * Das Doppel bildet die Eigenheit nach, um die es geht: das Merkmal
 * `language` ist nach der Spezifikation optional, also fehlt es bei einem Teil
 * der Beitraege. Genau daran entscheidet sich, ob Foyer die Sprache kennt,
 * bloss aus dem Namen erraet oder ehrlich sagt, dass es sie nicht weiss.
 *
 * Der Namensraum ist mit Absicht so gesetzt wie bei einem echten Indexer:
 * `newznab:attr` mit unpraefigierten Eigenschaften `name` und `value`. Genau
 * dort hat die Auswertung jahrelang ins Leere gegriffen.
 */
final class FakeIndexerAttribute implements HttpClientInterface
{
    /**
     * Titel, Groesse, Alter in Tagen, Sprachmerkmal (null = der Indexer
     * schweigt).
     *
     * @var list<array{0:string, 1:int, 2:int, 3:?string}>
     */
    public const BEITRAEGE = [
        // Bestes Release, Sprache im Namen und beim Indexer.
        ['The.A-Crew.2010.EXTENDED.German.DL.2160p.UHD.BluRay.x265-PROBEHD', 48_000_000_000, 120, 'German, English'],
        // Nur der Indexer weiss es — im Namen steht nichts.
        ['The.A-Crew.2010.EXTENDED.1080p.BluRay.x264-BEISPIEL', 12_000_000_000, 90, 'English'],
        ['The.A-Crew.2010.Extended.Cut.720p.BluRay.x264-ROHFORM', 4_500_000_000, 200, 'German'],
        // Nur der Name weiss es — der Indexer schweigt.
        ['The.A-Crew.2010.German.DTS.1080p.BluRay.x264-PqR', 9_500_000_000, 70, null],
        ['The.A-Crew.2010.FRENCH.1080p.BluRay.x264-TUEFTLER', 9_000_000_000, 150, null],
        ['The.A-Crew.2010.MULTi.1080p.BluRay.x264-SAAL', 10_000_000_000, 60, null],
        // Keiner weiss es. Gute Qualitaet, trotzdem ans Ende.
        ['The.A-Crew.2010.2160p.WEB-DL.DDP5.1.HDR.H265-STUMM', 18_000_000_000, 30, null],
        // Eine Folge: die Medienart muss aus dem Release kommen, nicht aus dem
        // Auswahlfeld der Seite.
        ['The.A-Crew.S01E01.German.DL.1080p.WEBRip.x264-TVMUSTER', 2_200_000_000, 10, 'German, English'],
    ];

    /** @var list<string> */
    public array $queries = [];

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        $this->queries[] = (string) ($query['q'] ?? '');

        $items = '';

        foreach (self::BEITRAEGE as $i => [$titel, $groesse, $tage, $sprache]) {
            $datum = (new \DateTimeImmutable("-{$tage} days"))->format(\DateTimeInterface::RFC2822);

            $merkmale = sprintf('<newznab:attr name="size" value="%d"/>', $groesse)
                . '<newznab:attr name="category" value="2040"/>';

            if ($sprache !== null) {
                $merkmale .= sprintf('<newznab:attr name="language" value="%s"/>', $sprache);
            }

            $items .= sprintf(
                '<item><title>%s</title><guid>guid-%d</guid>'
                . '<link>https://attr.test/getnzb/%d.nzb</link>'
                . '<enclosure url="https://attr.test/getnzb/%d.nzb" length="%d" type="application/x-nzb"/>'
                . '<pubDate>%s</pubDate>%s</item>',
                htmlspecialchars($titel, ENT_XML1), $i, $i, $i, $groesse, $datum, $merkmale
            );
        }

        return new HttpResponse(
            200,
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<rss version="2.0" xmlns:newznab="http://www.newznab.com/DTD/2010/feeds/attributes/">'
            . '<channel>' . $items . '</channel></rss>',
            'application/xml'
        );
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        return new HttpResponse(405, '', 'text/plain');
    }

    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        return new HttpResponse(405, '', 'text/plain');
    }
}
