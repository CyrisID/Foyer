-- Was ein Indexer heute schon gekostet hat.
--
-- «Zu viele Anfragen» kam bisher immer als Ueberraschung: niemand wusste, wie
-- viele es waren, und ob es zwei oder zweihundert waren, sah man erst an der
-- Absage. Gezaehlt wird deshalb je Indexer und Tag, und wer sein Kontingent
-- kennt, kann es hinterlegen — dann hoert Foyer von selbst auf zu fragen,
-- bevor der Anbieter es tut.
--
-- Aeltere Tage raeumt die Wartung weg; ein paar Zeilen je Indexer und Tag sind
-- nichts, aber ewig muessen sie auch nicht liegen.

CREATE TABLE indexer_usage (
    indexer_id      INT UNSIGNED    NOT NULL,
    tag             DATE            NOT NULL,
    anfragen        INT UNSIGNED    NOT NULL DEFAULT 0,
    PRIMARY KEY (indexer_id, tag),
    CONSTRAINT fk_usage_indexer FOREIGN KEY (indexer_id) REFERENCES indexer (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Null heisst: kein selbstgesetztes Limit, es entscheidet der Anbieter.
ALTER TABLE indexer
    ADD COLUMN daily_limit SMALLINT UNSIGNED NULL
        COMMENT 'Hoechstens so viele Anfragen am Tag, NULL = ohne Grenze';
