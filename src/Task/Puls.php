<?php

declare(strict_types=1);

namespace App\Task;

use App\Core\Database;
use App\Core\Uhr;

/**
 * Das Lebenszeichen des Hintergrunddienstes.
 *
 * Ob er steht, war bis 0.8.45 nur auf der Systemseite abzulesen, am juengsten
 * Auftrag. Fuer einen Hinweis auf der Startseite taugt das nicht: waehrend
 * einer langen Aufgabe sieht es genauso aus. Der Dienst schreibt deshalb
 * hoechstens einmal je Minute seine Uhrzeit, im Leerlauf und mit jeder
 * Fortschrittsmeldung.
 */
final class Puls
{
    public const NAME = 'worker_puls';

    /** So viele Minuten ohne Lebenszeichen, dann weist die Startseite darauf hin. */
    private const STILL_NACH = 30;

    /** Ohne jedes Lebenszeichen zaehlt der juengste Auftrag, mit mehr Geduld. */
    private const OHNE_PULS = 60;

    private static int $zuletzt = 0;

    public static function schlage(Database $database): void
    {
        if (time() - self::$zuletzt < 60) {
            return;
        }

        self::$zuletzt = time();

        try {
            $database->execute(
                'INSERT INTO config (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
                [self::NAME, (string) time()]
            );
        } catch (\Throwable) {
            // Am Lebenszeichen darf keine Aufgabe scheitern.
        }
    }

    /**
     * Seit wie vielen Minuten sich der Dienst nicht meldet, wenn das zu lange
     * ist; sonst null.
     *
     * Ganz ohne Lebenszeichen laeuft entweder noch die Fassung von vor dem
     * Update, oder der Dienst kam danach nicht wieder hoch. Dann entscheidet
     * der juengste Auftrag. Gab es noch nie einen, ist Foyer frisch
     * eingerichtet, und das ist kein Grund fuer einen Hinweis.
     */
    public static function stillSeit(Database $database, ?string $puls): ?int
    {
        if ((int) $puls > 0) {
            $minuten = intdiv(time() - (int) $puls, 60);

            return $minuten >= self::STILL_NACH ? $minuten : null;
        }

        $auftrag = (new CommandQueue($database))->zuletztTaetig();
        $minuten = $auftrag === null ? 0 : intdiv((int) Uhr::vergangenSeit($auftrag), 60);

        return $minuten >= self::OHNE_PULS ? $minuten : null;
    }

    /** «45 Minuten», «3 Stunden», «2 Tagen», passend nach «seit». */
    public static function dauer(int $minuten): string
    {
        return match (true) {
            $minuten < 120  => $minuten . ' Minuten',
            $minuten < 2880 => intdiv($minuten, 60) . ' Stunden',
            default         => intdiv($minuten, 1440) . ' Tagen',
        };
    }
}
