-- Plex-Anbindung.
--
-- Konten bekommen eine Plex-Kennung, damit sich jemand mit seinem Plex-Konto
-- anmelden kann, ohne ein zweites Kennwort zu brauchen. Der Kennworthash
-- bleibt Pflichtfeld: Konten aus Plex bekommen einen zufälligen, mit dem sich
-- niemand anmelden kann.

ALTER TABLE app_user
    ADD COLUMN IF NOT EXISTS plex_id       INT UNSIGNED NULL COMMENT 'Kennung des Plex-Kontos',
    ADD COLUMN IF NOT EXISTS plex_username VARCHAR(128) NULL,
    ADD COLUMN IF NOT EXISTS plex_token    VARCHAR(128) NULL COMMENT 'für die persönliche Watchlist',
    ADD UNIQUE KEY IF NOT EXISTS uq_user_plex (plex_id);

-- Die Watchlist läuft als eigene Aufgabe, damit sie im Zeitplan und auf der
-- Systemseite auftaucht wie alles andere auch.
INSERT IGNORE INTO scheduled_task (name, interval_minutes, enabled) VALUES ('PlexWatchlist', 30, 1);

INSERT IGNORE INTO config (name, value) VALUES
    ('plex_enabled',        '0'),
    ('plex_host',           ''),
    ('plex_port',           '32400'),
    ('plex_ssl',            '0'),
    ('plex_url_base',       ''),
    ('plex_token',          ''),
    ('plex_machine_id',     ''),
    ('plex_update_library', '1'),
    ('plex_login_enabled',  '0'),
    ('plex_watchlist',      '0'),
    ('plex_map_from',       ''),
    ('plex_map_to',         ''),
    ('plex_client_id',      '');
