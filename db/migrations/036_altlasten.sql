-- Altlasten aus dem Grundschema entfernen.
--
-- Das Grundschema legte Tabellen fuer Schlagworte, Problemmeldungen und
-- Benachrichtigungen an. Code dazu gab es nie: keine Zeile liest oder
-- schreibt sie, auch produktiv sind alle leer. Teuer sind sie trotzdem, denn
-- issue, issue_comment und item_tag haengen per Fremdschluessel an
-- media_item, media_unit und app_user. Jedes Loeschen dort sah deshalb in
-- diesen leeren Tabellen nach, ob es etwas mitzuloeschen gibt.
--
-- Dazu die Spalte tag_id am Verzoegerungsprofil, die auf die Schlagworte
-- zeigte, und download_client_id am Indexer: einstellen liess sie sich
-- nirgends, abgefragt wurde sie trotzdem bei jedem Holen. Zuletzt der
-- Index ix_pfs_profil aus 022. Der Primaerschluessel von
-- profile_format_score beginnt schon mit profile_id und bedient dieselbe
-- Frage; zwei Indizes dafuer kosteten bei jedem Schreiben doppelt.
--
-- Wiederholbar: jede Anweisung mit IF EXISTS. Die Fremdschluessel zuerst,
-- sonst laesst sich die Spalte nicht entfernen.
ALTER TABLE delay_profile DROP FOREIGN KEY IF EXISTS fk_delay_tag;
ALTER TABLE delay_profile DROP COLUMN IF EXISTS tag_id;
ALTER TABLE indexer DROP COLUMN IF EXISTS download_client_id;

DROP TABLE IF EXISTS item_tag;
DROP TABLE IF EXISTS tag;
DROP TABLE IF EXISTS issue_comment;
DROP TABLE IF EXISTS issue;
DROP TABLE IF EXISTS notification;

ALTER TABLE profile_format_score DROP INDEX IF EXISTS ix_pfs_profil;
