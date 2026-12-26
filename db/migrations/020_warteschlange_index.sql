-- Ein Index fuer die Warteschlangenliste.
--
-- Sie fragt nach allem ausser «importiert» und sortiert nach Zustand und
-- Zeitpunkt. Bisher las sie dafuer die ganze Tabelle — was nicht auffiel,
-- solange darin nur die laufenden Auftraege standen. Importierte blieben
-- allerdings fuer immer stehen, und damit wuchs sie unbegrenzt mit.
--
-- Beides gehoert zusammen: das Aufraeumen entfernt erledigte Auftraege nach
-- vierzehn Tagen, und dieser Index bedient die Abfrage bis dahin.

ALTER TABLE queue_item
    ADD INDEX ix_queue_liste (status, added_at);

-- Der alte Index auf status allein wird davon mit abgedeckt: er ist genau die
-- erste Spalte des neuen. Zwei Indizes fuer dieselbe Frage kosten bei jedem
-- Schreiben doppelt.
ALTER TABLE queue_item
    DROP INDEX ix_queue_status;
