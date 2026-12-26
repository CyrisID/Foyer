-- Indizes geradeziehen.
--
-- Die Indizes auf media_unit standen auf air_date_utc, abgefragt wird aber
-- durchgehend air_date. Damit lief jede Kalender-, Fehlbestands- und
-- Übersichtsabfrage ohne Index über die gesamte Tabelle.
--
-- air_date_utc selbst wurde nur geschrieben und nie gelesen; sie enthielt
-- air_date plus "00:00:00" und trug damit keine zusätzliche Information.
--
-- Wichtig: Wegnehmen und Anlegen desselben Indexnamens stehen in getrennten
-- Anweisungen. In einem gemeinsamen ALTER wertet MariaDB das IF NOT EXISTS
-- gegen den Zustand VOR der Anweisung aus; der Index gilt dort noch als
-- vorhanden, das Anlegen wird stillschweigend übersprungen, und übrig bleibt
-- gar kein Index.

ALTER TABLE media_unit DROP INDEX IF EXISTS ix_unit_air;
ALTER TABLE media_unit DROP INDEX IF EXISTS ix_unit_monitored;
ALTER TABLE media_unit DROP COLUMN IF EXISTS air_date_utc;

ALTER TABLE media_unit ADD INDEX IF NOT EXISTS ix_unit_air (air_date);
ALTER TABLE media_unit ADD INDEX IF NOT EXISTS ix_unit_monitored (monitored, air_date);

-- Sortierungen, die bisher über die ganze Tabelle liefen.
ALTER TABLE media_file ADD INDEX IF NOT EXISTS ix_file_added (added_at);
ALTER TABLE media_item ADD INDEX IF NOT EXISTS ix_item_added (added_at);
ALTER TABLE media_item ADD INDEX IF NOT EXISTS ix_item_sort (sort_title);
ALTER TABLE history    ADD INDEX IF NOT EXISTS ix_history_time (occurred_at);
ALTER TABLE history    ADD INDEX IF NOT EXISTS ix_history_event (event_type, occurred_at);

-- tvdb_api_key stammte aus dem Grundschema; Foyer holt seine Metadaten
-- ausschliesslich von TMDB.
DELETE FROM config WHERE name = 'tvdb_api_key';

-- Feste Verknüpfungen ergeben nur bei Torrents Sinn, wo die Datei zum Weiter-
-- verteilen liegen bleibt. Foyer holt ausschliesslich über Usenet, dort wird
-- verschoben. Der Schalter versprach also Verhalten, das es nicht gab.
DELETE FROM config WHERE name = 'use_hardlinks';
