<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Media\Umwandlung;
use App\Task\AbstractTask;
use App\Task\TaskProgress;

/**
 * Dolby Vision 5 umwandeln und ueberzaehlige Spuren entfernen: vormerken,
 * aufraeumen, den Laeufer anstossen.
 *
 * Gerechnet wird nicht hier. Eine Umwandlung dauert Stunden, und solange
 * stuende der Worker; die Aufgabe startet dafuer bin/umwandeln.php als eigenen
 * Prozess und ist nach Sekunden fertig (siehe App\Media\Umwandlung).
 *
 * Laeuft stuendlich und gleich nach jedem Import, der eine Datei mit Dolby
 * Vision 5 oder ueberzaehligen Spuren gebracht hat. Mit `pruefen = true` fragt
 * sie ffmpeg neu, auch wenn nichts wartet: dafuer gibt es auf der Systemseite
 * einen Knopf.
 */
final class ConvertVideosTask extends AbstractTask
{
    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        $umwandlung = new Umwandlung($this->database, $this->config, $this->logger, dirname(__DIR__, 3));
        $teile      = [];

        $geloescht = $umwandlung->originaleLoeschen();

        if ($geloescht > 0) {
            $teile[] = sprintf('%d %s nach %d Tagen gelöscht', $geloescht,
                $geloescht === 1 ? 'Original' : 'Originale', Umwandlung::AUFBEWAHREN_TAGE);
        }

        // Ausgeschaltet wird nichts Neues vorgemerkt und kein Laeufer gestartet.
        // Aufgeraeumt wird trotzdem: die Fristen der Originale laufen weiter.
        $aktiv  = $umwandlung->aktiv();
        $spuren = $umwandlung->spurenAktiv();
        $neu    = $aktiv ? $umwandlung->vormerken() : 0;
        $neuSp  = $spuren ? $umwandlung->vormerkenSpuren() : 0;

        if ($neu > 0) {
            $teile[] = sprintf('%d %s mit Dolby Vision 5 vorgemerkt', $neu, $neu === 1 ? 'Datei' : 'Dateien');
        }

        if ($neuSp > 0) {
            $teile[] = sprintf('%d %s mit überzähligen Spuren vorgemerkt', $neuSp, $neuSp === 1 ? 'Datei' : 'Dateien');
        }

        $laeuft = $umwandlung->laeuft();

        if (!$laeuft) {
            $verwaist = $umwandlung->verwaisteZuruecksetzen();

            if ($verwaist > 0) {
                $this->logger->warn(sprintf('%d unterbrochene %s wieder eingereiht.', $verwaist,
                    $verwaist === 1 ? 'Umwandlung' : 'Umwandlungen'));
            }
        }

        $getauscht = $umwandlung->tauscheWartende();

        if ($getauscht > 0) {
            $teile[] = sprintf('%d nachträglich ausgetauscht', $getauscht);
        }

        // Was der Laeufer nehmen wuerde: Dolby Vision nur eingeschaltet und
        // mit einem ffmpeg, das es kann; Spuren mit jedem ffmpeg.
        $wartendDv5    = $aktiv ? $umwandlung->wartend('dv5') : 0;
        $wartendSpuren = $spuren ? $umwandlung->wartend('spuren') : 0;
        $wartend       = (int) $this->database->scalar("SELECT COUNT(*) FROM umwandlung WHERE status = 'wartet'");
        $erzwingen     = (bool) ($body['pruefen'] ?? false);
        $pruefung      = $erzwingen || ($wartendDv5 > 0 && !$laeuft) ? $umwandlung->pruefung($erzwingen) : null;
        $dv5Geht       = $wartendDv5 > 0 && $pruefung !== null && ($pruefung['ok'] ?? false);
        $startbar      = ($dv5Geht ? $wartendDv5 : 0) + ($wartendSpuren > 0 && $umwandlung->ffmpeg() !== null ? $wartendSpuren : 0);

        if ($laeuft) {
            $teile[] = 'die Umwandlung läuft' . ($wartend > 0 ? sprintf(', %d warten', $wartend) : '')
                . ($aktiv || $spuren ? '' : '; ausgeschaltet, danach ist Schluss');
        } elseif (!$aktiv && !$spuren) {
            $teile[] = 'ausgeschaltet' . ($wartend > 0 ? sprintf(', %d warten', $wartend) : '');

            if ($pruefung !== null) {
                $teile[] = rtrim((string) $pruefung['meldung'], '.');
            }
        } else {
            if ($wartendDv5 > 0 && $pruefung !== null && !($pruefung['ok'] ?? false)) {
                $teile[] = sprintf('%d warten, aber: %s', $wartendDv5, rtrim((string) $pruefung['meldung'], '.'));
                $this->logger->warn('Umwandeln geht so nicht: ' . $pruefung['meldung']);
            }

            if ($wartendSpuren > 0 && $umwandlung->ffmpeg() === null) {
                $teile[] = sprintf('%d warten aufs Aufräumen, aber neben ffprobe liegt kein ffmpeg', $wartendSpuren);
            }

            if ($startbar > 0) {
                if (!$umwandlung->starte()) {
                    $teile[] = 'der Läufer ließ sich nicht starten';
                    $this->logger->warn('Der Läufer für die Umwandlung ließ sich nicht starten.');
                } elseif (!$umwandlung->angelaufen($wartend)) {
                    $teile[] = sprintf('%d warten, aber der Läufer ist nicht angelaufen; Näheres in var/log/umwandlung.log',
                        $startbar);
                    $this->logger->warn('Der Läufer für die Umwandlung ist nicht angelaufen; Näheres in var/log/umwandlung.log.');
                } else {
                    $teile[] = sprintf('Umwandlung gestartet für %d %s', $startbar, $startbar === 1 ? 'Datei' : 'Dateien');
                }
            } elseif ($wartendDv5 === 0 && $wartendSpuren === 0 && $pruefung !== null) {
                $teile[] = rtrim((string) $pruefung['meldung'], '.');
            }
        }

        $progress->report(100, $teile === [] ? 'Nichts umzuwandeln.' : ucfirst(implode('; ', $teile)) . '.');
    }
}
