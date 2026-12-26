<?php

declare(strict_types=1);

namespace App\Indexer;

use App\Core\Database;

/**
 * Wie viele Anfragen ein Indexer in den letzten 24 Stunden bekommen hat.
 *
 * «Zu viele Anfragen» kam immer als Ueberraschung: niemand wusste, wie viele
 * es waren. Und weil eine Absage beim Anbieter selbst wieder als Anfrage
 * zaehlt, wird die Lage durch Nachfragen schlimmer statt besser.
 *
 * Gezaehlt wird **rollierend**, nicht nach Kalendertag — so rechnen die
 * Anbieter: jede Anfrage wird genau 24 Stunden nach sich selbst wieder frei.
 * Ein Zaehler, der um Mitternacht auf null springt, waere morgens zu
 * optimistisch und abends zu pessimistisch. Gebucht wird je Stunde; das ist
 * genau genug fuer eine Grenze und zeigt nebenbei, wann die Last entsteht.
 *
 * Abfragen und Zugriffe zaehlen getrennt, weil die Anbieter zwei Grenzen
 * ziehen: bei manchen hundert Abfragen und fuenf Zugriffe.
 */
final class Anfragezaehler
{
    public const ABFRAGE = 'api';
    public const ZUGRIFF = 'grab';

    /** @var array<string, int> Einmal je Lauf gelesen. */
    private array $stand = [];

    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Eine Anfrage vermerken.
     *
     * Aufgerufen wird das an genau den Stellen, an denen etwas wirklich
     * hinausgeht. Alles andere waere geraten.
     */
    public function zaehle(int $indexerId, string $art = self::ABFRAGE): void
    {
        if ($indexerId <= 0) {
            return;
        }

        $this->database->execute(
            "INSERT INTO indexer_usage (indexer_id, stunde, art, anfragen)
             VALUES (?, DATE_FORMAT(NOW(), '%Y-%m-%d %H:00:00'), ?, 1)
             ON DUPLICATE KEY UPDATE anfragen = anfragen + 1",
            [$indexerId, $art]
        );

        // Nur nachziehen, wenn der Stand schon gelesen wurde. Sonst laese
        // stand() den bereits erhoehten Wert und zaehlte ein zweites Mal drauf.
        $schluessel = $indexerId . ':' . $art;

        if (isset($this->stand[$schluessel])) {
            $this->stand[$schluessel]++;
        }
    }

    /** Der Stand der letzten 24 Stunden. */
    public function stand(int $indexerId, string $art = self::ABFRAGE): int
    {
        return $this->stand[$indexerId . ':' . $art] ??= (int) $this->database->scalar(
            'SELECT COALESCE(SUM(anfragen), 0) FROM indexer_usage
              WHERE indexer_id = ? AND art = ? AND stunde >= DATE_SUB(NOW(), INTERVAL 24 HOUR)',
            [$indexerId, $art]
        );
    }

    /**
     * Ist die selbstgesetzte Grenze erreicht?
     *
     * Ohne Grenze nie. Foyer erfindet keine, die der Anbieter nicht gezogen
     * hat.
     *
     * @param array<string, mixed> $indexer
     */
    public function erschoepft(array $indexer, string $art = self::ABFRAGE): bool
    {
        $grenze = $indexer[$art === self::ZUGRIFF ? 'grab_limit' : 'api_limit'] ?? null;

        if ($grenze === null || (int) $grenze <= 0) {
            return false;
        }

        return $this->stand((int) $indexer['id'], $art) >= (int) $grenze;
    }

    /**
     * Wann die naechste Anfrage wieder frei wird.
     *
     * Bei einem rollierenden Fenster ist das die aelteste Buchung plus 24
     * Stunden — und damit die einzige ehrliche Antwort auf «wann geht es
     * weiter». «Morgen» waere geraten.
     */
    public function naechsteFreigabe(int $indexerId, string $art = self::ABFRAGE): ?string
    {
        $aelteste = $this->database->scalar(
            'SELECT MIN(stunde) FROM indexer_usage
              WHERE indexer_id = ? AND art = ? AND stunde >= DATE_SUB(NOW(), INTERVAL 24 HOUR)',
            [$indexerId, $art]
        );

        return $aelteste === null
            ? null
            : date('H:i', strtotime((string) $aelteste) + 24 * 3600);
    }

    /**
     * Dasselbe als vollstaendiger Zeitpunkt der Datenbank.
     *
     * Gebraucht, um einen Auftrag fuer genau diesen Moment einzureihen; dafuer
     * reicht «14:00» nicht, und gerechnet wird mit der Uhr der Datenbank, mit
     * der auch verglichen wird.
     */
    public function freiAb(int $indexerId, string $art = self::ABFRAGE): ?string
    {
        $ab = $this->database->scalar(
            'SELECT DATE_ADD(MIN(stunde), INTERVAL 24 HOUR) FROM indexer_usage
              WHERE indexer_id = ? AND art = ? AND stunde >= DATE_SUB(NOW(), INTERVAL 24 HOUR)',
            [$indexerId, $art]
        );

        return $ab === null ? null : (string) $ab;
    }
}
