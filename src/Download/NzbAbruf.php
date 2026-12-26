<?php

declare(strict_types=1);

namespace App\Download;

use App\Core\HttpResponse;
use App\Indexer\IndexerAbgelehnt;
use App\Indexer\IndexerUeberlastet;

/**
 * Prueft, was der Indexer auf den NZB-Abruf geantwortet hat, bevor es an den
 * Download-Client geht.
 *
 * Eine Absage des Indexers ist etwas anderes als «kaputt»: Zugriffe zaehlen
 * dort getrennt von Abfragen, und jeder weitere Versuch zaehlt mit. Bisher
 * wurde nur 429 als Absage erkannt. Ein 403 fuehrte zu 37 vergeblichen
 * Versuchen in vier Tagen, und ein Fehlerdokument mit HTTP 200 ging als
 * vermeintliche NZB an NZBGet, das es ablehnte.
 */
final class NzbAbruf
{
    /** Newznab-Fehler zum Zugang: Schluessel, Sperre, Rechte, abgeschaltet. */
    private const ZUGANG = ['100', '101', '102', '910'];

    /** Newznab-Fehler fuer erschoepfte Kontingente. */
    private const KONTINGENT = ['500', '501'];

    public static function pruefe(HttpResponse $antwort): void
    {
        $fehler = self::fehlerdokument($antwort->body);
        $code   = $fehler['code'] ?? '';

        if ($antwort->status === 429 || in_array($code, self::KONTINGENT, true)) {
            throw new IndexerUeberlastet(sprintf(
                'Der Indexer nimmt gerade keine weiteren Zugriffe an (%s).',
                self::fundstelle($antwort->status, $fehler)
            ));
        }

        if (in_array($antwort->status, [401, 403], true) || in_array($code, self::ZUGANG, true)) {
            throw new IndexerAbgelehnt(sprintf(
                'Der Indexer verweigert den Download (%s). Schlüssel oder Kontingent beim Indexer prüfen.',
                self::fundstelle($antwort->status, $fehler)
            ));
        }

        if (!$antwort->isSuccess()) {
            throw new \RuntimeException("NZB konnte nicht geladen werden (HTTP {$antwort->status}).");
        }

        if ($fehler !== null) {
            throw new \RuntimeException(sprintf(
                'Statt einer NZB kam eine Fehlermeldung des Indexers (%s).',
                self::fundstelle($antwort->status, $fehler)
            ));
        }
    }

    /**
     * Ein Newznab-Fehlerdokument statt einer NZB?
     *
     * @return array{code: string, text: string}|null
     */
    private static function fehlerdokument(string $inhalt): ?array
    {
        $anfang = substr($inhalt, 0, 2000);

        if (stripos($anfang, '<nzb') !== false
            || preg_match('/<error\s+code\s*=\s*["\'](\d+)["\'](?:\s+description\s*=\s*["\']([^"\']*)["\'])?/i', $anfang, $m) !== 1) {
            return null;
        }

        return ['code' => $m[1], 'text' => trim($m[2] ?? '')];
    }

    /** @param array{code: string, text: string}|null $fehler */
    private static function fundstelle(int $status, ?array $fehler): string
    {
        if ($fehler === null) {
            return "HTTP $status";
        }

        return sprintf('HTTP %d, Fehler %s%s', $status, $fehler['code'], $fehler['text'] !== '' ? ': ' . $fehler['text'] : '');
    }
}
