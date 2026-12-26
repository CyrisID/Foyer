-- Zwei Abfragen ohne Index.
--
-- Die Wartung liest beim taeglichen Abraeumen der Auftragstabelle alle Zeilen,
-- weil `ix_command_dispatch` mit `priority` beginnt und ein Filter auf Status
-- und Endzeitpunkt damit nichts anfangen kann. Sie tut das nicht einmal,
-- sondern in Schleife: geloescht wird in Tausenderschritten, und jeder
-- Durchgang faengt von vorn an.
--
-- Die Selbstpruefung auf verwaiste Zugriffe sucht stuendlich ueber
-- `media_file.scene_name`. Bei wenigen Dateien faellt das nicht auf; die
-- Tabelle waechst aber mit der Bibliothek, und die Abfrage laeuft rund um die
-- Uhr.
CREATE INDEX ix_command_aufraeumen ON command (status, ended_at);
CREATE INDEX ix_file_scene_name ON media_file (scene_name);
