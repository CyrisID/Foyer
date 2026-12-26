<?php

declare(strict_types=1);

namespace App\Testing;

use App\Core\HttpResponse;

/**
 * Newznab-Antworten für die Indexer-Doppel der Tests: ein Feed und seine
 * Einträge, wie ihn ein echter Indexer schickt.
 */
final class NewznabRss
{
    public static function feed(string $eintraege = ''): HttpResponse
    {
        return new HttpResponse(
            200,
            '<?xml version="1.0"?><rss version="2.0" xmlns:newznab="http://www.newznab.com/DTD/2010/feeds/attributes/">'
            . '<channel>' . $eintraege . '</channel></rss>',
            'application/xml'
        );
    }

    /**
     * @param array<string, string|int> $merkmale weitere newznab:attr nach der Größe
     * @param string|null               $alter    etwa '-3 days'; null lässt pubDate weg
     */
    public static function eintrag(
        string $titel,
        string $guid,
        string $link,
        int $groesse,
        array $merkmale = [],
        ?string $alter = null,
    ): string {
        $attr = sprintf('<newznab:attr name="size" value="%d"/>', $groesse);

        foreach ($merkmale as $name => $wert) {
            $attr .= sprintf('<newznab:attr name="%s" value="%s"/>', $name, htmlspecialchars((string) $wert, ENT_XML1));
        }

        $datum = $alter === null
            ? ''
            : '<pubDate>' . (new \DateTimeImmutable($alter))->format(\DateTimeInterface::RFC2822) . '</pubDate>';

        return sprintf(
            '<item><title>%s</title><guid>%s</guid><link>%s</link><enclosure url="%s" length="%d"/>%s%s</item>',
            htmlspecialchars($titel, ENT_XML1),
            htmlspecialchars($guid, ENT_XML1),
            htmlspecialchars($link, ENT_XML1),
            htmlspecialchars($link, ENT_XML1),
            $groesse,
            $datum,
            $attr
        );
    }
}
