-- Der Kalender, zweite Runde.
--
-- Filmtermine: je Monat die beliebtesten statt aller ueber einer festen
-- Schwelle. Die Schwelle von 30 liess Blockbuster Monate vor dem Start
-- draussen (siehe App\Task\Handler\UpcomingReleasesTask); sie bleibt als
-- Boden fuer ruhige Monate und sinkt dafuer auf 5. Wer sie selbst gesetzt
-- hat, behaelt seinen Wert. «Hoechstens je Art» fuer das ganze halbe Jahr
-- weicht «je Monat».
--
-- Serienstarts: neue Serien und neue Staffeln hoch bewerteter Serien, die
-- nicht im Bestand sind. Wie die Filmtermine in einer eigenen Tabelle, aus
-- demselben Grund: ohne Wurzelordner, Profil und Absicht stuende ein
-- media_item-Eintrag sofort unter «In Bearbeitung».
--
-- Wiederholbar: IF NOT EXISTS, INSERT IGNORE, und das UPDATE findet beim
-- zweiten Mal die alte Vorgabe nicht mehr.

CREATE TABLE IF NOT EXISTS upcoming_series (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    tmdb_id        INT UNSIGNED NOT NULL,
    season         SMALLINT UNSIGNED NOT NULL,
    air_date       DATE NOT NULL,
    title          VARCHAR(255) NOT NULL,
    original_title VARCHAR(255) NULL,
    overview       TEXT NULL,
    poster_path    VARCHAR(255) NULL,
    popularity     DECIMAL(10,3) NOT NULL DEFAULT 0,
    vote_average   DECIMAL(4,2) NULL,
    fetched_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_upcoming_series (tmdb_id, season),
    KEY ix_upcoming_series_date (air_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

UPDATE config SET value = '5' WHERE name = 'kalender_beliebtheit' AND value = '30';

INSERT IGNORE INTO config (name, value) VALUES
    ('kalender_beliebtheit',  '5'),
    ('kalender_je_monat',     '10'),
    ('kalender_serienstarts', '1'),
    ('kalender_bewertung',    '7.5');

DELETE FROM config WHERE name = 'kalender_je_typ';

-- Nach dem Update gleich neu holen, nicht erst in einem Tag.
UPDATE scheduled_task SET last_run = NULL WHERE name = 'UpcomingReleases';
