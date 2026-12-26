<?php

declare(strict_types=1);

namespace App\Task;

/**
 * Eine Aufgabe des Hintergrunddienstes.
 *
 * Optional: eine statische Methode `istLeerlauf(Database $db): bool`. Der
 * Zeitplaner fragt sie vor dem Einreihen eines planmaessigen Laufs; liefert
 * sie true, wird der Lauf uebersprungen und nur der Zeitpunkt vermerkt. Von
 * Hand angestossene Laeufe fragen sie nicht.
 */
interface TaskInterface
{

    /** @param array<string, mixed> $body Parameter aus command.body */
    public function run(array $body, TaskProgress $progress): void;
}
