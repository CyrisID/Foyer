<?php

declare(strict_types=1);

namespace App\Download;

/**
 * Woher das Kennwort eines verschluesselten Archivs kommt.
 *
 * Manche Releases liegen in einem kennwortgeschuetzten RAR. Das Kennwort ist
 * dabei kein Geheimnis — es steht offen dabei, nur an wechselnden Stellen. Wer
 * es nicht mitliefert, laedt sechzig Gigabyte und kann sie nicht oeffnen.
 *
 * Kein Kennwort durchzureichen, den Auftrag als Fehlschlag zu verbuchen und
 * ein anderes Release zu suchen waere auch eine Antwort, aber eine teure: der
 * Download war ja schon da.
 *
 * Drei Stellen kommen in Frage, und sie werden in dieser Reihenfolge gelesen:
 *
 *   1. Die NZB-Datei selbst. Das NZB-Format sieht dafuer ein Kopffeld vor:
 *      <head><meta type="password">geheim</meta></head>. Das ist die
 *      verlaesslichste Quelle, weil sie vom Anbieter kommt und nicht aus einer
 *      Namenskonvention.
 *   2. Der Releasename in geschweiften Doppelklammern: «Film{{geheim}}». So
 *      machen es SABnzbd und NZBGet seit jeher.
 *   3. Was der Indexer als Merkmal mitgeschickt hat.
 *
 * Gefunden wird das erste, das etwas hergibt.
 */
final class Kennwort
{
    /**
     * Aus dem Inhalt einer NZB-Datei.
     *
     * Gelesen wird nur das Kopffeld; der Rest der Datei ist eine Liste von
     * Artikeln und geht uns nichts an.
     */
    public static function ausNzb(string $inhalt): ?string
    {
        // Ohne den Hinweis auf ein Kopffeld gar nicht erst parsen: eine NZB
        // kann zehntausend Zeilen haben, und die allermeisten tragen keins.
        if (!str_contains($inhalt, '<head>')) {
            return null;
        }

        $vorher = libxml_use_internal_errors(true);

        try {
            $xml = simplexml_load_string($inhalt);
        } catch (\Throwable) {
            return null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($vorher);
        }

        if ($xml === false) {
            return null;
        }

        foreach ($xml->head->meta ?? [] as $feld) {
            if (mb_strtolower((string) $feld['type']) === 'password') {
                $wert = trim((string) $feld);

                if ($wert !== '') {
                    return $wert;
                }
            }
        }

        return null;
    }

    /**
     * Aus dem Releasenamen: «Irgendwas{{geheim}}».
     *
     * Die Klammern selbst gehoeren nicht zum Namen und werden mit
     * {@see ohneKennwort()} entfernt, bevor der Name irgendwo hingeschrieben
     * wird — sonst steht das Kennwort spaeter im Dateinamen im Regal.
     */
    public static function ausName(string $name): ?string
    {
        if (preg_match('/\{\{(.+?)\}\}/', $name, $treffer) !== 1) {
            return null;
        }

        $wert = trim($treffer[1]);

        return $wert === '' ? null : $wert;
    }

    /** Der Name ohne die Kennwortklammern. */
    public static function ohneKennwort(string $name): string
    {
        return trim((string) preg_replace('/\s*\{\{.+?\}\}\s*/', '', $name));
    }

    /**
     * Die hinterlegte Kennwortliste, eine je Zeile.
     *
     * Sie ist der Rueckfall fuer den Fall, dass keine der drei Quellen etwas
     * hergibt — dieselbe Idee wie NZBGets «UnpackPassFile», nur von Foyers
     * Seite aus und damit auch fuer SABnzbd nutzbar.
     *
     * Anders als NZBGet kann Foyer die Liste nicht beim Entpacken durchprobieren
     * — das macht der Client. Foyer gibt deshalb beim naechsten Versuch das
     * naechste ungenutzte Kennwort mit; welche schon dran waren, steht am
     * Auftrag.
     *
     * @return list<string>
     */
    public static function liste(string $roh): array
    {
        $zeilen = preg_split('/\r\n|\r|\n/', $roh) ?: [];

        return array_values(array_unique(array_filter(array_map(
            static fn (string $z): string => trim($z),
            $zeilen
        ), static fn (string $z): bool => $z !== '' && !str_starts_with($z, '#'))));
    }

    /**
     * Das naechste Kennwort, das noch nicht versucht wurde.
     *
     * @param list<string> $liste
     * @param list<string> $versucht
     */
    public static function naechstes(array $liste, array $versucht): ?string
    {
        foreach ($liste as $kennwort) {
            if (!in_array($kennwort, $versucht, true)) {
                return $kennwort;
            }
        }

        return null;
    }

    /**
     * Alle drei Quellen der Reihe nach, samt der Herkunft.
     *
     * Sie gehoert dazu: «aus der NZB» ist eine verlaessliche Angabe vom
     * Anbieter, «aus der Liste» dagegen ein Versuch auf gut Glueck. Wer
     * hinterher nachsieht, warum nichts entpackt wurde, will das unterscheiden
     * koennen.
     *
     * @param array<string, string> $merkmale Was der Indexer mitgeschickt hat
     * @return array{kennwort: string, quelle: string}|null
     */
    public static function findeMitQuelle(
        string $nzbInhalt,
        string $releaseName,
        array $merkmale = [],
        ?\App\Core\HttpResponse $antwort = null,
    ): ?array {
        // Der Weg, den SABnzbd «x-dnzb-password» nennt: manche Indexer legen
        // das Kennwort beim Abruf in die Kopfzeilen, nicht in die Datei. Er
        // steht hier vorn, weil er wie der NZB-Kopf vom Anbieter kommt und
        // nicht aus einer Namenskonvention.
        $ausKopfzeile = trim((string) ($antwort?->header('x-dnzb-password') ?? ''));

        if ($ausKopfzeile !== '') {
            return ['kennwort' => $ausKopfzeile, 'quelle' => 'kopfzeile'];
        }

        $ausMerkmal = trim((string) ($merkmale['password'] ?? ''));

        // «1» heisst bei Newznab nur «ist geschuetzt», nicht «das Kennwort
        // lautet 1». Als Kennwort taugt es also nicht.
        if ($ausMerkmal !== '' && $ausMerkmal !== '1' && $ausMerkmal !== '0') {
            return ['kennwort' => $ausMerkmal, 'quelle' => 'indexer'];
        }

        $ausNzb = self::ausNzb($nzbInhalt);

        if ($ausNzb !== null) {
            return ['kennwort' => $ausNzb, 'quelle' => 'nzb'];
        }

        $ausName = self::ausName($releaseName);

        return $ausName === null ? null : ['kennwort' => $ausName, 'quelle' => 'name'];
    }
}
