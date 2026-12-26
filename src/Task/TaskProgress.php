<?php

declare(strict_types=1);

namespace App\Task;

use App\Core\Database;

/**
 * Fortschrittsmeldung an die Tabelle command. Das Web-Frontend liest sie per
 * Polling aus; eine stehende Verbindung zum Browser braucht es dafuer nicht.
 */
final class TaskProgress
{
    public function __construct(
        private readonly Database $database,
        private readonly int $commandId,
    ) {
    }

    public function report(int $percent, string $message = ''): void
    {
        Puls::schlage($this->database);

        $this->database->update(
            'command',
            [
                'progress' => max(0, min(100, $percent)),
                // Die Spalte fasst 512 Zeichen. Ein laengerer Releasename liess
                // sonst die ganze Aufgabe scheitern.
                'message'  => $message !== '' ? mb_substr($message, 0, 500) : null,
            ],
            'id = ?',
            [$this->commandId]
        );
    }
}
