-- Anfragen rollierend zaehlen, nicht nach Kalendertag.
--
-- Manche Indexer rechnen «100 Anfragen in 24 Stunden, rollierend»: jede Anfrage
-- wird genau 24 Stunden nach sich selbst wieder frei. Ein Zaehler, der um
-- Mitternacht auf null springt, sagt darueber nichts — er ist morgens zu
-- optimistisch und abends zu pessimistisch.
--
-- Gezaehlt wird deshalb je Stunde. Die Summe der letzten 24 Stunden ist die
-- Zahl, die der Anbieter meint, und die Stundenkoerbe zeigen nebenbei, wann
-- die Last entsteht.

DROP TABLE IF EXISTS indexer_usage;

CREATE TABLE indexer_usage (
    indexer_id      INT UNSIGNED    NOT NULL,
    stunde          DATETIME        NOT NULL COMMENT 'auf die volle Stunde abgeschnitten',
    art             ENUM('api','grab') NOT NULL DEFAULT 'api',
    anfragen        INT UNSIGNED    NOT NULL DEFAULT 0,
    PRIMARY KEY (indexer_id, stunde, art),
    KEY ix_usage_stunde (stunde)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Zwei Grenzen, weil der Anbieter zwei zieht: Abfragen und Zugriffe zaehlen
-- getrennt. Bei manchen sind es 100 und 5.
ALTER TABLE indexer
    CHANGE COLUMN daily_limit api_limit SMALLINT UNSIGNED NULL
        COMMENT 'Hoechstens so viele Abfragen in 24 Stunden, NULL = ohne Grenze',
    ADD COLUMN grab_limit SMALLINT UNSIGNED NULL
        COMMENT 'Hoechstens so viele Zugriffe in 24 Stunden, NULL = ohne Grenze',
    ADD COLUMN rss_interval_minutes SMALLINT UNSIGNED NULL
        COMMENT 'Diesen Indexer hoechstens so oft per RSS fragen, NULL = jeden Lauf';
