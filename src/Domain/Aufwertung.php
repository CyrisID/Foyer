<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Wann eine Einheit eine bessere Fassung braucht.
 *
 * Die Bedingung stand zweimal da: einmal in der Aufwertungssuche, einmal in
 * der Ansicht «Unter Wunschqualitaet». Zwei Fassungen derselben Rechnung
 * laufen frueher oder spaeter auseinander, und dann zeigt die Seite etwas
 * anderes an, als der Lauf tut — der aergerlichste Fehler ueberhaupt, weil
 * niemand ihn bemerkt, bis er jemanden in die Irre gefuehrt hat.
 *
 * Beide Ausdruecke setzen die Aliasse `u` fuer media_unit und `i` fuer
 * media_item voraus.
 */
final class Aufwertung
{
    /**
     * Es liegt eine Datei da, aber eine unter der Wunschqualitaet.
     *
     * Drei Bedingungen, und jede einzelne ist noetig: eine Datei ist vorhanden
     * (sonst ist es Sache der gezielten Suche), das Profil erlaubt Aufwertung
     * (wer sie abschaltet, will keine), und der Rang der besten vorhandenen
     * Fassung liegt unter dem der Wunschqualitaet.
     *
     * Hat eine Einheit mehrere Dateien, zaehlt die beste: sonst suchte Foyer
     * weiter, obwohl die Wunschqualitaet laengst dabei ist.
     */
    public const NOETIG = "u.upgrade_wanted = 1
                AND EXISTS (
                    SELECT 1
                      FROM unit_file uf
                      JOIN quality_profile p ON p.id = i.quality_profile_id
                     WHERE uf.unit_id = u.id
                       AND p.upgrade_allowed = 1
                )
                AND (
                    SELECT MAX(vorhanden.`rank`)
                      FROM unit_file uf
                      JOIN media_file f ON f.id = uf.file_id
                      JOIN quality_definition vorhanden ON vorhanden.quality_id = f.quality_id
                     WHERE uf.unit_id = u.id
                ) < (
                    SELECT wunsch.`rank`
                      FROM quality_profile p
                      JOIN quality_definition wunsch ON wunsch.quality_id = p.cutoff_quality_id
                     WHERE p.id = i.quality_profile_id
                )";

    /** Was von der Aufwertung ausgenommen wurde und sonst hier stuende. */
    public const ABGEWAEHLT = "u.upgrade_wanted = 0
                AND EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)";
}
