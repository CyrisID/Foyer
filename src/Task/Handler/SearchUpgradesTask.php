<?php

declare(strict_types=1);

namespace App\Task\Handler;

/**
 * Sucht nach dem, was da ist, aber besser sein koennte.
 *
 * Ein Rueckfallprofil holt die Notloesung, sobald die Wunschqualitaet nicht zu
 * bekommen ist — «Remux-2160p, notfalls WEBDL-1080p». Damit ist der Eintrag
 * versorgt, aber nicht fertig: er steht unter der Wunschqualitaet und soll
 * getauscht werden, sobald das Bessere erscheint.
 *
 * Die gezielte Suche kann das nicht leisten. Sie sucht ausschliesslich nach
 * Einheiten OHNE Datei; sobald die Notloesung importiert ist, faellt der
 * Eintrag aus ihr heraus und wird nie wieder gesucht. Uebrig blieb der
 * RSS-Abruf, und der sieht nur, was gerade erscheint: lag das bessere Release
 * schon eine Woche im Indexer, hat Foyer es nie gefunden. Das Rueckfallprofil
 * war damit nur halb so viel wert — es holte die Notloesung und kam nur
 * zufaellig zur Wunschqualitaet.
 *
 * Dieser Lauf schliesst die Luecke. Er erbt den gesamten Ablauf der gezielten
 * Suche und tauscht nur, wonach gesucht wird.
 *
 * Bewusst selten: einmal am Tag, und je Einheit erst nach drei Tagen wieder.
 * Was hier gesucht wird, ist bereits versorgt — es eilt nicht, und jede
 * Anfrage kostet den Indexer etwas. Eine Aufwertungssuche, die im Minutentakt
 * dieselben vierzig Titel abfragt, faellt irgendwann dem Indexer auf, nicht
 * dem Benutzer.
 */
final class SearchUpgradesTask extends SearchWantedTask
{
    /**
     * Je Einheit erst nach drei Tagen wieder fragen.
     *
     * Deutlich mehr als die sechs Stunden der gezielten Suche: dort fehlt
     * etwas, hier ist etwas da.
     */
    private const WARTEZEIT_STUNDEN = 72;

    /** Weniger je Lauf als bei der gezielten Suche, aus demselben Grund. */
    protected const MAX_SEARCHES = 20;

    /**
     * Einheiten, die eine Datei haben — aber eine unter der Wunschqualitaet.
     *
     * Die Rechnung steht in {@see \App\Domain\Aufwertung}, damit die Ansicht
     * «Unter Wunschqualitaet» genau dasselbe zeigt, was dieser Lauf sucht.
     * Zwei Fassungen derselben Bedingung laufen frueher oder spaeter
     * auseinander.
     */
    protected function auswahl(): string
    {
        return \App\Domain\Aufwertung::NOETIG;
    }

    protected function wartezeit(): int
    {
        return self::WARTEZEIT_STUNDEN;
    }

    protected function nichtsZuTun(): string
    {
        return 'Alles hat seine Wunschqualität erreicht.';
    }
}
