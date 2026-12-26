<?php

declare(strict_types=1);

namespace App\Task;

use App\Core\Database;

/**
 * Prueft, welche geplanten Aufgaben faellig sind, und reiht sie als Auftrag
 * ein. Der Scheduler fuehrt nichts selbst aus, damit alle Aufgaben denselben
 * Weg durch die Warteschlange nehmen und im Frontend sichtbar sind.
 */
final class Scheduler
{
    /**
     * @param list<string> $knownTasks Aufgaben, für die es eine Klasse gibt.
     *                                 Alles andere wird nicht eingereiht, damit
     *                                 das Protokoll nicht mit Warnungen über
     *                                 noch nicht gebaute Aufgaben volläuft.
     */
    public function __construct(
        private readonly Database $database,
        private readonly CommandQueue $queue,
        private readonly array $knownTasks = [],
    ) {
    }

    public function queueDueTasks(): int
    {
        // Ein letzter Lauf in der Zukunft heisst: die Uhr ist zurueckgesprungen,
        // am Ende der Sommerzeit um eine Stunde. Ohne diese Bedingung ruhten
        // danach alle Aufgaben, bis die Uhr den alten Zeitpunkt wieder
        // eingeholt hat — die Minutenaufgaben eine ganze Stunde lang.
        $due = $this->database->all(
            'SELECT name, interval_minutes, last_run
               FROM scheduled_task
              WHERE enabled = 1
                AND (last_run IS NULL
                     OR last_run > NOW()
                     OR last_run <= DATE_SUB(NOW(), INTERVAL interval_minutes MINUTE))'
        );

        $queued = 0;

        foreach ($due as $task) {
            if ($this->knownTasks !== [] && !in_array($task['name'], $this->knownTasks, true)) {
                continue;
            }

            // Leerlaeufe gar nicht erst einreihen. Importieren, Zurueckgehaltenes
            // freigeben und die Merkliste liefen jede Minute bzw. halbe Stunde
            // und meldeten produktiv in 20.195 von 20.195 Laeufen «nichts zu
            // tun» — 95 Prozent aller Zeilen in command, jede mit sechs
            // Schreibvorgaengen. Die Aufgabe sagt selbst, wann es nichts gibt;
            // der Zeitpunkt wird trotzdem vermerkt, damit der naechste Blick
            // erst nach ihrem Takt kommt.
            $klasse = Registry::TASKS[$task['name']] ?? null;

            // Manche Aufgaben laufen im Leerlauf seltener, statt ganz zu
            // ruhen: der Downloadabgleich schaut dann alle zehn Minuten nach
            // dem Client. Der letzte Lauf bleibt stehen, sonst kaeme der
            // naechste nie.
            $takt = $klasse !== null && method_exists($klasse, 'leerlaufTakt')
                ? $klasse::leerlaufTakt($this->database)
                : null;

            if ($takt !== null && $task['last_run'] !== null) {
                $zuletzt = strtotime((string) $task['last_run']);

                if ($zuletzt !== false && $zuletzt <= time() && $zuletzt > time() - $takt * 60) {
                    continue;
                }
            }

            if ($klasse === null
                || !method_exists($klasse, 'istLeerlauf')
                || !$klasse::istLeerlauf($this->database)
            ) {
                $this->queue->push($task['name'], [], 3, 'scheduled');
                $queued++;
            }

            $this->database->update(
                'scheduled_task',
                ['last_run' => date('Y-m-d H:i:s')],
                'name = ?',
                [$task['name']]
            );
        }

        return $queued;
    }
}
