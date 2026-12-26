-- Dolby Vision 5 umwandeln (0.8.31).
--
-- Ein Auftrag je Datei mit Dolby Vision Profil 5: das Bild liegt im
-- IPT-Farbraum, und ein Fernseher ohne Dolby-Vision-Decoder zeigt es
-- Gruen-Violett. ffmpeg rechnet die Datei nach HDR10 um, Foyer tauscht sie
-- aus (siehe App\Media\Umwandlung). Die Zeile bleibt danach stehen: sie sagt,
-- wo das Original liegt und ab wann es geloescht wird.

CREATE TABLE IF NOT EXISTS umwandlung (
    id                 INT UNSIGNED     NOT NULL AUTO_INCREMENT PRIMARY KEY,
    file_id            INT UNSIGNED     NULL,
    item_id            INT UNSIGNED     NULL,
    status             VARCHAR(16)      NOT NULL DEFAULT 'wartet'
                       COMMENT 'wartet, laeuft, tausch, fertig, fehler, abgebrochen, entfallen',
    datei              VARCHAR(1024)    NULL COMMENT 'die Quelle beim Start',
    arbeitsdatei       VARCHAR(1024)    NULL COMMENT 'das Ergebnis vor dem Austausch',
    original           VARCHAR(1024)    NULL COMMENT 'wohin das Original beiseitegelegt wurde',
    original_bis       DATETIME         NULL,
    original_geloescht TINYINT(1)       NOT NULL DEFAULT 0,
    encoder            VARCHAR(16)      NULL,
    sekunden_gesamt    DOUBLE           NULL,
    sekunden_fertig    DOUBLE           NULL,
    fps                DOUBLE           NULL,
    tempo              DOUBLE           NULL,
    versuche           TINYINT UNSIGNED NOT NULL DEFAULT 0,
    abbrechen          TINYINT(1)       NOT NULL DEFAULT 0,
    meldung            TEXT             NULL,
    groesse_vorher     BIGINT UNSIGNED  NULL,
    groesse_nachher    BIGINT UNSIGNED  NULL,
    lebenszeichen      DATETIME         NULL,
    created_at         DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at         DATETIME         NULL,
    finished_at        DATETIME         NULL,
    KEY ix_umwandlung_status (status),
    KEY ix_umwandlung_datei (file_id),
    CONSTRAINT fk_umwandlung_datei   FOREIGN KEY (file_id) REFERENCES media_file (id) ON DELETE SET NULL,
    CONSTRAINT fk_umwandlung_eintrag FOREIGN KEY (item_id) REFERENCES media_item (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO scheduled_task (name, interval_minutes) VALUES ('ConvertVideos', 60);

-- Den Bestand einmal durchsehen. Gelesen wurde das Profil bisher nicht, die
-- gespeicherten Angaben wissen also nichts davon. Dolby Vision 5 gibt es nur
-- in HEVC; die uebrigen Dateien bleiben, bis jemand alles auffrischt.
INSERT INTO command (name, body, priority, trigger_source)
VALUES ('RefreshMediaInfo', '{"nur_hevc":true}', 3, 'system');
