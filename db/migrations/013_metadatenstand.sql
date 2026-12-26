-- Woher der Metadatenabgleich weiss, dass ein Eintrag neu gelesen werden muss.
--
-- Bisher entschied das allein das Alter: was in den letzten 24 Stunden
-- abgeglichen wurde, blieb unangetastet. Damit laesst sich kein neues Feld
-- ausrollen — wer «Metadaten auffrischen» drueckt, bekommt «0 aufgefrischt»
-- und keinen Hinweis darauf, warum. Genau so blieb die Besetzung nach 0.40
-- unsichtbar.
--
-- Die Nummer waechst, wenn sich aendert, *was* gelesen wird. Liegt sie unter
-- dem aktuellen Stand, wird der Eintrag neu geholt, egal wie frisch er ist.
--
-- Wiederholbar: IF NOT EXISTS.

ALTER TABLE media_item
    ADD COLUMN IF NOT EXISTS metadata_version SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER last_info_sync;
