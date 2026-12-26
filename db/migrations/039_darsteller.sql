-- Wer in welchem Eintrag mitspielt, mit der TMDB-Nummer der Person.
--
-- Die Besetzung stand bisher nur als JSON am Eintrag, ohne die Nummer: sie
-- reichte fuer die Anzeige, aber nicht, um von einem Namen auf die Person zu
-- kommen. Die Darstellerseite (0.8.14) braucht beides, und die Zahl an jedem
-- Foto auf der Detailseite («4 im Bestand») braucht die Umkehrung: zu einer
-- Person alle Eintraege. Eine Suche im JSON aller Eintraege kostete das bei
-- jedem Seitenaufruf; ueber den Index ist es eine Abfrage.
--
-- Gefuellt wird die Tabelle vom Metadatenabgleich. Stand 6 bringt jeden
-- Eintrag einmal neu, damit auch der vorhandene Bestand die Nummern bekommt
-- (RefreshMetadataTask::STAND). Plex nennt keine TMDB-Nummern; dort fuehrt der
-- Name zur Person (LibraryController::darstellerFinden).
CREATE TABLE IF NOT EXISTS media_person (
    item_id     INT UNSIGNED     NOT NULL,
    person_id   INT UNSIGNED     NOT NULL COMMENT 'TMDB-Nummer der Person',
    name        VARCHAR(255)     NOT NULL,
    rolle       VARCHAR(512)     NULL,
    bild        VARCHAR(255)     NULL COMMENT 'TMDB-Pfad des Fotos',
    reihenfolge TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (item_id, person_id),
    KEY ix_media_person_person (person_id),
    CONSTRAINT fk_media_person_item FOREIGN KEY (item_id) REFERENCES media_item (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
