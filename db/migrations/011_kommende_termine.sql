-- Kinostarts und digitale Veroeffentlichungen von Filmen, die NICHT im
-- Bestand sind.
--
-- Sie duerfen keine media_item-Zeile bekommen: das waere ein Eintrag ohne
-- Wurzelordner, ohne Profil und ohne Absicht, und er stuende prompt unter
-- «In Bearbeitung». Deshalb eine eigene Tabelle, die der Kalender liest und
-- die eine Aufgabe taeglich neu fuellt.
--
-- Ein Film kann zwei Termine haben — Kino und digital. Der Schluessel geht
-- deshalb ueber beides.
--
-- Wiederholbar: IF NOT EXISTS auf allem.

CREATE TABLE IF NOT EXISTS upcoming_release (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    tmdb_id       INT UNSIGNED NOT NULL,
    release_type  TINYINT UNSIGNED NOT NULL,   -- 3 = Kino, 4 = digital
    release_date  DATE NOT NULL,
    title         VARCHAR(255) NOT NULL,
    original_title VARCHAR(255) NULL,
    overview      TEXT NULL,
    poster_path   VARCHAR(255) NULL,
    popularity    DECIMAL(10,3) NOT NULL DEFAULT 0,
    fetched_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_upcoming (tmdb_id, release_type),
    KEY ix_upcoming_date (release_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO config (name, value) VALUES
    ('kalender_filmtermine', '1'),
    ('kalender_region',      'DE'),
    ('kalender_beliebtheit', '30'),
    ('kalender_je_typ',      '60'),
    ('kalender_tage',        '28');

-- Einmal am Tag reicht: Termine aendern sich selten, und jeder Lauf kostet bis
-- zu zehn TMDB-Abfragen.
INSERT IGNORE INTO scheduled_task (name, interval_minutes) VALUES ('UpcomingReleases', 1440);
