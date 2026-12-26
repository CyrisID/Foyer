<?php

declare(strict_types=1);

namespace App\Indexer;

use App\Core\Database;

/**
 * Was eine Handsuche angeboten hat, auf dem Server aufgehoben.
 *
 * Die Adresse, unter der ein Release abzuholen ist, traegt den Schluessel des
 * Indexers. Bis 0.8.18 ging sie mit jedem Treffer an den Browser und kam beim
 * Holen von dort zurueck. Das hatte zwei Folgen:
 *
 * «Entdecken» steht jedem Angemeldeten offen. Im Quelltext der Trefferliste
 * standen damit die Schluessel aller Indexer, lesbar fuer jeden Antragsteller
 * und jeden Plex-Freund, obwohl die Einstellungen dazu nur der Administrator
 * sieht.
 *
 * Und was zurueckkam, wurde abgerufen, wie es kam: wer holen durfte, konnte
 * Foyer eine beliebige Adresse abrufen lassen, auch eine im eigenen Netz.
 *
 * Jetzt bleibt die Adresse auf dem Server. Der Browser bekommt eine Kennung
 * aus Zufallszeichen, und geholt wird, was unter ihr abgelegt ist. Wer nicht
 * holen darf, bekommt weder Adresse noch Kennung (ohneAdresse()).
 */
final class Angebote
{
    /** So lange gilt ein Angebot. Danach wird neu gesucht. */
    public const GUELTIG_STUNDEN = 24;

    /** Was der Browser nicht zu sehen bekommt. */
    private const GEHEIM = ['download', 'guid'];

    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Legt die Treffer ab und gibt sie ohne Adresse zurueck, dafuer mit der
     * Kennung unter «angebot».
     *
     * Ein Treffer ohne Adresse laesst sich nicht holen und bekommt keine
     * Kennung. Alles in einer Anweisung: eine Suche bringt leicht zweihundert
     * Treffer, und zweihundert einzelne INSERT waeren auf jeder Trefferseite
     * zu spueren.
     *
     * @param array<int, array<string, mixed>> $treffer
     * @return list<array<string, mixed>>
     */
    public function ablegen(array $treffer): array
    {
        $this->database->execute(
            'DELETE FROM release_angebot WHERE angelegt < DATE_SUB(NOW(), INTERVAL ? HOUR)',
            [self::GUELTIG_STUNDEN]
        );

        $werte = [];

        foreach ($treffer as $i => $eintrag) {
            $adresse = trim((string) ($eintrag['download'] ?? ''));
            $kennung = null;

            if ($adresse !== '') {
                $kennung = bin2hex(random_bytes(16));

                array_push(
                    $werte,
                    $kennung,
                    (int) ($eintrag['indexer_id'] ?? 0),
                    mb_substr((string) ($eintrag['titel'] ?? ''), 0, 512),
                    $adresse,
                    (string) ($eintrag['guid'] ?? '')
                );
            }

            $treffer[$i] = self::bereinigt($eintrag) + ['angebot' => $kennung];
        }

        // In Teilen: MariaDB nimmt je Anweisung hoechstens 65.535 Platzhalter.
        foreach (array_chunk($werte, 5 * 500) as $teil) {
            $this->database->execute(
                'INSERT INTO release_angebot (kennung, indexer_id, titel, download, guid) VALUES '
                . implode(', ', array_fill(0, intdiv(count($teil), 5), '(?, ?, ?, ?, ?)')),
                $teil
            );
        }

        return array_values($treffer);
    }

    /**
     * Die Treffer fuer alle, die nicht holen duerfen: ohne Adresse und ohne
     * Kennung. Abgelegt wird dafuer nichts.
     *
     * @param array<int, array<string, mixed>> $treffer
     * @return list<array<string, mixed>>
     */
    public static function ohneAdresse(array $treffer): array
    {
        return array_values(array_map(
            static fn (array $eintrag): array => self::bereinigt($eintrag) + ['angebot' => null],
            $treffer
        ));
    }

    /**
     * Was unter der Kennung abgelegt ist, oder null: unbekannt, abgelaufen
     * oder keine Kennung.
     *
     * @return array{titel: string, download: string, guid: string, indexer_id: int}|null
     */
    public function holen(string $kennung): ?array
    {
        if (preg_match('/^[0-9a-f]{32}$/', $kennung) !== 1) {
            return null;
        }

        $zeile = $this->database->one(
            'SELECT titel, download, guid, indexer_id FROM release_angebot
              WHERE kennung = ? AND angelegt >= DATE_SUB(NOW(), INTERVAL ? HOUR)',
            [$kennung, self::GUELTIG_STUNDEN]
        );

        if ($zeile === null) {
            return null;
        }

        return [
            'titel'      => (string) $zeile['titel'],
            'download'   => (string) $zeile['download'],
            'guid'       => (string) ($zeile['guid'] ?? ''),
            'indexer_id' => (int) $zeile['indexer_id'],
        ];
    }

    /**
     * @param array<string, mixed> $eintrag
     * @return array<string, mixed>
     */
    private static function bereinigt(array $eintrag): array
    {
        foreach (self::GEHEIM as $feld) {
            unset($eintrag[$feld]);
        }

        return $eintrag;
    }
}
