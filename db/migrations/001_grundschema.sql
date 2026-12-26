-- Grundschema: vereinheitlichtes Datenmodell fuer Film- und Serienverwaltung
-- Zielsystem: MariaDB 10.6+, utf8mb4, InnoDB
--
-- Grundidee: Ein Film ist eine Serie mit genau einer Einheit. Alles unterhalb
-- von media_unit (Dateien, Queue, History, Blocklist) kennt nur unit_id und
-- muss nie unterscheiden, ob gerade ein Film oder eine Folge verarbeitet wird.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------------
-- Grundeinstellungen und Benutzer
-- ---------------------------------------------------------------------------

CREATE TABLE config (
    name            VARCHAR(64)     NOT NULL PRIMARY KEY,
    value           TEXT            NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE app_user (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username        VARCHAR(64)     NOT NULL,
    display_name    VARCHAR(128)    NULL,
    password_hash   VARCHAR(255)    NOT NULL,
    role            ENUM('admin','manager','requester') NOT NULL DEFAULT 'requester',
    request_limit   SMALLINT UNSIGNED NULL COMMENT 'NULL = unbegrenzt',
    auto_approve    TINYINT(1)      NOT NULL DEFAULT 0,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login      DATETIME        NULL,
    UNIQUE KEY uq_user_name (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE app_session (
    token           CHAR(64)        NOT NULL PRIMARY KEY,
    user_id         INT UNSIGNED    NOT NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at      DATETIME        NOT NULL,
    user_agent      VARCHAR(255)    NULL,
    KEY ix_session_expiry (expires_at),
    CONSTRAINT fk_session_user FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Qualitaeten
--
-- Foyer fuehrt einen eigenen ID-Raum: die Zahlen sind Kennungen dieser
-- Anwendung und haben ausserhalb keine Bedeutung. Die Rangfolge steht in
-- "rank" und nicht in der ID, damit sich spaeter Qualitaeten einschieben
-- lassen.
-- ---------------------------------------------------------------------------

CREATE TABLE quality_definition (
    quality_id      SMALLINT UNSIGNED NOT NULL PRIMARY KEY,
    title           VARCHAR(48)     NOT NULL,
    source          VARCHAR(24)     NOT NULL COMMENT 'bluray, webdl, webrip, hdtv, dvd, prerelease, unknown',
    resolution      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `rank`          SMALLINT UNSIGNED NOT NULL,
    applies_to      ENUM('both','movie','series') NOT NULL DEFAULT 'both',
    min_size_mb_min DECIMAL(9,3)    NULL COMMENT 'MB pro Minute, untere Schranke',
    max_size_mb_min DECIMAL(9,3)    NULL,
    UNIQUE KEY uq_quality_rank (`rank`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE quality_profile (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(96)     NOT NULL,
    cutoff_quality_id SMALLINT UNSIGNED NOT NULL,
    upgrade_allowed TINYINT(1)      NOT NULL DEFAULT 1,
    min_format_score INT            NOT NULL DEFAULT 0,
    cutoff_format_score INT         NOT NULL DEFAULT 0,
    items           JSON            NOT NULL COMMENT 'geordnete Liste erlaubter Qualitaeten und Gruppen',
    UNIQUE KEY uq_profile_name (name),
    CONSTRAINT fk_profile_cutoff FOREIGN KEY (cutoff_quality_id) REFERENCES quality_definition (quality_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE custom_format (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(96)     NOT NULL,
    include_when_renaming TINYINT(1) NOT NULL DEFAULT 0,
    specifications  JSON            NOT NULL,
    UNIQUE KEY uq_format_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE profile_format_score (
    profile_id      INT UNSIGNED    NOT NULL,
    format_id       INT UNSIGNED    NOT NULL,
    score           INT             NOT NULL DEFAULT 0,
    PRIMARY KEY (profile_id, format_id),
    CONSTRAINT fk_pfs_profile FOREIGN KEY (profile_id) REFERENCES quality_profile (id) ON DELETE CASCADE,
    CONSTRAINT fk_pfs_format  FOREIGN KEY (format_id)  REFERENCES custom_format (id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Bibliothek
-- ---------------------------------------------------------------------------

CREATE TABLE root_folder (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    path            VARCHAR(512)    NOT NULL,
    media_type      ENUM('movie','series','both') NOT NULL DEFAULT 'both',
    free_space      BIGINT UNSIGNED NULL,
    last_checked    DATETIME        NULL,
    UNIQUE KEY uq_root_path (path(255))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE tag (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    label           VARCHAR(64)     NOT NULL,
    UNIQUE KEY uq_tag_label (label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE media_item (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    media_type      ENUM('movie','series') NOT NULL,
    title           VARCHAR(512)    NOT NULL,
    sort_title      VARCHAR(512)    NOT NULL,
    clean_title     VARCHAR(512)    NOT NULL COMMENT 'normalisiert fuer Titelabgleich',
    year            SMALLINT UNSIGNED NULL,
    overview        TEXT            NULL,
    status          VARCHAR(32)     NOT NULL DEFAULT 'unknown',
    runtime         SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Minuten, bei Serien je Folge',
    tmdb_id         INT UNSIGNED    NULL,
    tvdb_id         INT UNSIGNED    NULL,
    imdb_id         VARCHAR(16)     NULL,
    root_folder_id  INT UNSIGNED    NULL,
    path            VARCHAR(512)    NULL,
    quality_profile_id INT UNSIGNED NOT NULL,
    monitored       TINYINT(1)      NOT NULL DEFAULT 1,
    season_folder   TINYINT(1)      NOT NULL DEFAULT 1,
    search_on_add   TINYINT(1)      NOT NULL DEFAULT 1,
    minimum_availability ENUM('announced','in_cinemas','released') NOT NULL DEFAULT 'released'
                    COMMENT 'nur fuer Filme relevant',
    series_type     ENUM('standard','daily','anime') NOT NULL DEFAULT 'standard'
                    COMMENT 'nur fuer Serien relevant',
    network         VARCHAR(128)    NULL,
    certification   VARCHAR(32)     NULL,
    original_language VARCHAR(8)    NULL,
    genres          JSON            NULL,
    images          JSON            NULL,
    ratings         JSON            NULL,
    added_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_info_sync  DATETIME        NULL,
    KEY ix_item_type_sort (media_type, sort_title(64)),
    KEY ix_item_clean (clean_title(64)),
    KEY ix_item_monitored (monitored),
    UNIQUE KEY uq_item_tmdb (media_type, tmdb_id),
    UNIQUE KEY uq_item_tvdb (media_type, tvdb_id),
    CONSTRAINT fk_item_root    FOREIGN KEY (root_folder_id)     REFERENCES root_folder (id) ON DELETE SET NULL,
    CONSTRAINT fk_item_profile FOREIGN KEY (quality_profile_id) REFERENCES quality_profile (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE media_alias (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    item_id         INT UNSIGNED    NOT NULL,
    title           VARCHAR(512)    NOT NULL,
    clean_title     VARCHAR(512)    NOT NULL,
    source          VARCHAR(24)     NOT NULL DEFAULT 'metadata' COMMENT 'metadata, scene, manual',
    KEY ix_alias_clean (clean_title(64)),
    CONSTRAINT fk_alias_item FOREIGN KEY (item_id) REFERENCES media_item (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE item_tag (
    item_id         INT UNSIGNED    NOT NULL,
    tag_id          INT UNSIGNED    NOT NULL,
    PRIMARY KEY (item_id, tag_id),
    CONSTRAINT fk_itemtag_item FOREIGN KEY (item_id) REFERENCES media_item (id) ON DELETE CASCADE,
    CONSTRAINT fk_itemtag_tag  FOREIGN KEY (tag_id)  REFERENCES tag (id)        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Staffeln. Bei Filmen bleibt diese Tabelle leer.
CREATE TABLE media_group (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    item_id         INT UNSIGNED    NOT NULL,
    number          SMALLINT UNSIGNED NOT NULL COMMENT '0 = Specials',
    title           VARCHAR(256)    NULL,
    monitored       TINYINT(1)      NOT NULL DEFAULT 1,
    images          JSON            NULL,
    UNIQUE KEY uq_group (item_id, number),
    CONSTRAINT fk_group_item FOREIGN KEY (item_id) REFERENCES media_item (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Die abrufbare Einheit. Film: genau eine Zeile ohne group_id.
-- Serie: eine Zeile je Folge.
CREATE TABLE media_unit (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    item_id         INT UNSIGNED    NOT NULL,
    group_id        INT UNSIGNED    NULL,
    number          SMALLINT UNSIGNED NULL COMMENT 'Folgennummer, NULL bei Filmen',
    absolute_number SMALLINT UNSIGNED NULL COMMENT 'Anime-Durchnummerierung',
    title           VARCHAR(512)    NULL,
    overview        TEXT            NULL,
    air_date        DATE            NULL,
    air_date_utc    DATETIME        NULL,
    runtime         SMALLINT UNSIGNED NULL,
    monitored       TINYINT(1)      NOT NULL DEFAULT 1,
    scene_season    SMALLINT UNSIGNED NULL,
    scene_number    SMALLINT UNSIGNED NULL,
    unverified_scene_numbering TINYINT(1) NOT NULL DEFAULT 0,
    last_search     DATETIME        NULL,
    UNIQUE KEY uq_unit (item_id, group_id, number),
    KEY ix_unit_air (air_date_utc),
    KEY ix_unit_monitored (monitored, air_date_utc),
    CONSTRAINT fk_unit_item  FOREIGN KEY (item_id)  REFERENCES media_item (id)  ON DELETE CASCADE,
    CONSTRAINT fk_unit_group FOREIGN KEY (group_id) REFERENCES media_group (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE media_file (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    item_id         INT UNSIGNED    NOT NULL,
    relative_path   VARCHAR(1024)   NOT NULL,
    size            BIGINT UNSIGNED NOT NULL DEFAULT 0,
    quality_id      SMALLINT UNSIGNED NOT NULL,
    quality_revision SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'proper/repack-Zaehler',
    release_group   VARCHAR(128)    NULL,
    scene_name      VARCHAR(512)    NULL,
    original_path   VARCHAR(1024)   NULL,
    media_info      JSON            NULL COMMENT 'ffprobe-Auszug',
    format_score    INT             NOT NULL DEFAULT 0,
    added_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_file_item (item_id),
    CONSTRAINT fk_file_item    FOREIGN KEY (item_id)    REFERENCES media_item (id) ON DELETE CASCADE,
    CONSTRAINT fk_file_quality FOREIGN KEY (quality_id) REFERENCES quality_definition (quality_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Eine Datei kann mehrere Einheiten erfuellen (Doppelfolgen in einer Datei).
CREATE TABLE unit_file (
    unit_id         INT UNSIGNED    NOT NULL,
    file_id         INT UNSIGNED    NOT NULL,
    PRIMARY KEY (unit_id, file_id),
    KEY ix_unitfile_file (file_id),
    CONSTRAINT fk_unitfile_unit FOREIGN KEY (unit_id) REFERENCES media_unit (id) ON DELETE CASCADE,
    CONSTRAINT fk_unitfile_file FOREIGN KEY (file_id) REFERENCES media_file (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Beschaffung: Indexer, Download-Clients, Warteschlange
-- ---------------------------------------------------------------------------

CREATE TABLE indexer (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(96)     NOT NULL,
    implementation  VARCHAR(48)     NOT NULL DEFAULT 'newznab',
    enable_rss      TINYINT(1)      NOT NULL DEFAULT 1,
    enable_auto_search TINYINT(1)   NOT NULL DEFAULT 1,
    enable_interactive_search TINYINT(1) NOT NULL DEFAULT 1,
    priority        TINYINT UNSIGNED NOT NULL DEFAULT 25 COMMENT '1 hoechste, 50 niedrigste',
    download_client_id INT UNSIGNED NULL COMMENT 'NULL = beliebiger Client',
    settings        JSON            NOT NULL,
    last_rss_sync   DATETIME        NULL,
    disabled_till   DATETIME        NULL,
    UNIQUE KEY uq_indexer_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE download_client (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(96)     NOT NULL,
    implementation  ENUM('sabnzbd','nzbget') NOT NULL,
    enabled         TINYINT(1)      NOT NULL DEFAULT 1,
    priority        TINYINT UNSIGNED NOT NULL DEFAULT 1,
    remove_completed TINYINT(1)     NOT NULL DEFAULT 1,
    remove_failed   TINYINT(1)      NOT NULL DEFAULT 1,
    settings        JSON            NOT NULL,
    UNIQUE KEY uq_client_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE queue_item (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    item_id         INT UNSIGNED    NULL,
    download_client_id INT UNSIGNED NOT NULL,
    download_id     VARCHAR(128)    NOT NULL COMMENT 'ID beim Download-Client',
    title           VARCHAR(512)    NOT NULL,
    quality_id      SMALLINT UNSIGNED NOT NULL,
    quality_revision SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    size            BIGINT UNSIGNED NOT NULL DEFAULT 0,
    size_left       BIGINT UNSIGNED NOT NULL DEFAULT 0,
    estimated_completion DATETIME   NULL,
    status          ENUM('queued','paused','downloading','completed','failed','warning','importing','imported') NOT NULL DEFAULT 'queued',
    status_message  TEXT            NULL,
    output_path     VARCHAR(1024)   NULL,
    indexer_id      INT UNSIGNED    NULL,
    added_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_queue_download (download_client_id, download_id),
    KEY ix_queue_status (status),
    CONSTRAINT fk_queue_item   FOREIGN KEY (item_id)            REFERENCES media_item (id) ON DELETE SET NULL,
    CONSTRAINT fk_queue_client FOREIGN KEY (download_client_id) REFERENCES download_client (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE queue_unit (
    queue_id        INT UNSIGNED    NOT NULL,
    unit_id         INT UNSIGNED    NOT NULL,
    PRIMARY KEY (queue_id, unit_id),
    CONSTRAINT fk_qu_queue FOREIGN KEY (queue_id) REFERENCES queue_item (id) ON DELETE CASCADE,
    CONSTRAINT fk_qu_unit  FOREIGN KEY (unit_id)  REFERENCES media_unit (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE pending_release (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    item_id         INT UNSIGNED    NOT NULL,
    title           VARCHAR(512)    NOT NULL,
    reason          ENUM('delay','quality_upgrade','manual') NOT NULL DEFAULT 'delay',
    release_data    JSON            NOT NULL,
    added_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    release_at      DATETIME        NOT NULL,
    KEY ix_pending_release_at (release_at),
    CONSTRAINT fk_pending_item FOREIGN KEY (item_id) REFERENCES media_item (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE blocklist (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    item_id         INT UNSIGNED    NULL,
    source_title    VARCHAR(512)    NOT NULL,
    quality_id      SMALLINT UNSIGNED NULL,
    size            BIGINT UNSIGNED NULL,
    indexer_name    VARCHAR(96)     NULL,
    message         TEXT            NULL,
    published_at    DATETIME        NULL,
    blocked_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_blocklist_title (source_title(128)),
    CONSTRAINT fk_blocklist_item FOREIGN KEY (item_id) REFERENCES media_item (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE history (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    item_id         INT UNSIGNED    NULL,
    unit_id         INT UNSIGNED    NULL,
    event_type      ENUM('grabbed','download_folder_imported','download_failed','file_deleted','file_renamed','ignored') NOT NULL,
    source_title    VARCHAR(512)    NULL,
    quality_id      SMALLINT UNSIGNED NULL,
    quality_revision SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    download_id     VARCHAR(128)    NULL,
    data            JSON            NULL,
    occurred_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_history_item (item_id, occurred_at),
    KEY ix_history_unit (unit_id, occurred_at),
    KEY ix_history_download (download_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE delay_profile (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    usenet_delay    SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Minuten',
    bypass_if_highest_quality TINYINT(1) NOT NULL DEFAULT 1,
    `order`         INT             NOT NULL DEFAULT 2147483647,
    tag_id          INT UNSIGNED    NULL,
    CONSTRAINT fk_delay_tag FOREIGN KEY (tag_id) REFERENCES tag (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE naming_config (
    id              TINYINT UNSIGNED NOT NULL PRIMARY KEY DEFAULT 1,
    rename_files    TINYINT(1)      NOT NULL DEFAULT 1,
    replace_illegal_chars TINYINT(1) NOT NULL DEFAULT 1,
    colon_replacement VARCHAR(8)    NOT NULL DEFAULT ' -',
    movie_format    VARCHAR(512)    NOT NULL DEFAULT '{Title} ({Year}) [{Quality}]',
    movie_folder_format VARCHAR(512) NOT NULL DEFAULT '{Title} ({Year})',
    episode_format  VARCHAR(512)    NOT NULL DEFAULT '{Series} - S{season:00}E{episode:00} - {Episode} [{Quality}]',
    series_folder_format VARCHAR(512) NOT NULL DEFAULT '{Series} ({Year})',
    season_folder_format VARCHAR(512) NOT NULL DEFAULT 'Staffel {season:00}',
    specials_folder_format VARCHAR(512) NOT NULL DEFAULT 'Specials'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Antraege und Meldungen
-- ---------------------------------------------------------------------------

CREATE TABLE request (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    item_id         INT UNSIGNED    NULL COMMENT 'gesetzt, sobald angelegt',
    media_type      ENUM('movie','series') NOT NULL,
    tmdb_id         INT UNSIGNED    NULL,
    tvdb_id         INT UNSIGNED    NULL,
    title           VARCHAR(512)    NOT NULL,
    year            SMALLINT UNSIGNED NULL,
    poster_path     VARCHAR(255)    NULL,
    seasons         JSON            NULL COMMENT 'beantragte Staffelnummern',
    status          ENUM('pending','approved','declined','available') NOT NULL DEFAULT 'pending',
    decline_reason  VARCHAR(512)    NULL,
    requested_by    INT UNSIGNED    NOT NULL,
    decided_by      INT UNSIGNED    NULL,
    requested_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at      DATETIME        NULL,
    KEY ix_request_status (status, requested_at),
    CONSTRAINT fk_request_item      FOREIGN KEY (item_id)      REFERENCES media_item (id) ON DELETE SET NULL,
    CONSTRAINT fk_request_requester FOREIGN KEY (requested_by) REFERENCES app_user (id),
    CONSTRAINT fk_request_decider   FOREIGN KEY (decided_by)   REFERENCES app_user (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE issue (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    item_id         INT UNSIGNED    NOT NULL,
    unit_id         INT UNSIGNED    NULL,
    issue_type      ENUM('video','audio','subtitle','other') NOT NULL DEFAULT 'other',
    status          ENUM('open','resolved') NOT NULL DEFAULT 'open',
    opened_by       INT UNSIGNED    NOT NULL,
    opened_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at     DATETIME        NULL,
    CONSTRAINT fk_issue_item FOREIGN KEY (item_id)   REFERENCES media_item (id) ON DELETE CASCADE,
    CONSTRAINT fk_issue_unit FOREIGN KEY (unit_id)   REFERENCES media_unit (id) ON DELETE CASCADE,
    CONSTRAINT fk_issue_user FOREIGN KEY (opened_by) REFERENCES app_user (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE issue_comment (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    issue_id        INT UNSIGNED    NOT NULL,
    user_id         INT UNSIGNED    NOT NULL,
    body            TEXT            NOT NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_comment_issue FOREIGN KEY (issue_id) REFERENCES issue (id)    ON DELETE CASCADE,
    CONSTRAINT fk_comment_user  FOREIGN KEY (user_id)  REFERENCES app_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notification (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(96)     NOT NULL,
    implementation  VARCHAR(48)     NOT NULL COMMENT 'webhook, email, script',
    enabled         TINYINT(1)      NOT NULL DEFAULT 1,
    on_grab         TINYINT(1)      NOT NULL DEFAULT 0,
    on_import       TINYINT(1)      NOT NULL DEFAULT 1,
    on_upgrade      TINYINT(1)      NOT NULL DEFAULT 1,
    on_request      TINYINT(1)      NOT NULL DEFAULT 1,
    on_health_issue TINYINT(1)      NOT NULL DEFAULT 1,
    settings        JSON            NOT NULL,
    UNIQUE KEY uq_notification_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Auftragssteuerung fuer den Worker-Dienst
-- ---------------------------------------------------------------------------

CREATE TABLE command (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(64)     NOT NULL,
    body            JSON            NULL,
    priority        TINYINT UNSIGNED NOT NULL DEFAULT 2 COMMENT '1 hoch, 2 normal, 3 niedrig',
    status          ENUM('queued','started','completed','failed','aborted') NOT NULL DEFAULT 'queued',
    progress        TINYINT UNSIGNED NOT NULL DEFAULT 0,
    message         VARCHAR(512)    NULL,
    exception       TEXT            NULL,
    trigger_source  ENUM('manual','scheduled','system') NOT NULL DEFAULT 'manual',
    queued_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at      DATETIME        NULL,
    ended_at        DATETIME        NULL,
    KEY ix_command_dispatch (status, priority, queued_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE scheduled_task (
    name            VARCHAR(64)     NOT NULL PRIMARY KEY,
    interval_minutes INT UNSIGNED   NOT NULL,
    last_run        DATETIME        NULL,
    last_duration_ms INT UNSIGNED   NULL,
    enabled         TINYINT(1)      NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE app_log (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    level           ENUM('debug','info','warn','error') NOT NULL,
    channel         VARCHAR(48)     NOT NULL,
    message         TEXT            NOT NULL,
    context         JSON            NULL,
    logged_at       DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    KEY ix_log_time (logged_at),
    KEY ix_log_level (level, logged_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE health_check (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT PRIMARY KEY,
    source          VARCHAR(64)     NOT NULL,
    level           ENUM('ok','notice','warning','error') NOT NULL,
    message         VARCHAR(512)    NOT NULL,
    checked_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_health_source (source)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------------
-- Grunddaten
-- ---------------------------------------------------------------------------

INSERT INTO quality_definition (quality_id, title, source, resolution, `rank`, applies_to, min_size_mb_min, max_size_mb_min) VALUES
    ( 0, 'Unbekannt',      'unknown',    0,  0, 'both',  NULL,   NULL),
    (30, 'WORKPRINT',      'prerelease', 0,  1, 'movie', 0.000, 199.900),
    (31, 'CAM',            'prerelease', 0,  2, 'movie', 0.000, 199.900),
    (32, 'TELESYNC',       'prerelease', 0,  3, 'movie', 0.000, 199.900),
    (33, 'TELECINE',       'prerelease', 0,  4, 'movie', 0.000, 199.900),
    (34, 'DVDSCR',         'prerelease', 0,  5, 'movie', 0.000, 199.900),
    (35, 'REGIONAL',       'prerelease', 0,  6, 'movie', 0.000, 199.900),
    ( 1, 'SDTV',           'hdtv',     480,  7, 'both',  2.000,  100.000),
    (24, 'HDTV-480p',      'hdtv',     480,  8, 'series',2.000,  100.000),
    ( 2, 'WEBRip-480p',    'webrip',   480,  9, 'both',  2.000,  100.000),
    ( 3, 'WEBDL-480p',     'webdl',    480, 10, 'both',  2.000,  100.000),
    ( 4, 'DVD',            'dvd',      480, 11, 'both',  2.000,  100.000),
    ( 5, 'DVD-R',          'dvd',      480, 12, 'movie', 2.000,  100.000),
    ( 6, 'Bluray-480p',    'bluray',   480, 13, 'both',  2.000,  100.000),
    ( 7, 'Bluray-576p',    'bluray',   576, 14, 'both',  2.000,  100.000),
    ( 8, 'HDTV-720p',      'hdtv',     720, 15, 'both',  3.500,  200.000),
    ( 9, 'WEBRip-720p',    'webrip',   720, 16, 'both',  3.500,  200.000),
    (10, 'WEBDL-720p',     'webdl',    720, 17, 'both',  3.500,  200.000),
    (11, 'Bluray-720p',    'bluray',   720, 18, 'both',  4.300,  200.000),
    (12, 'HDTV-1080p',     'hdtv',    1080, 19, 'both',  4.000,  250.000),
    (13, 'WEBRip-1080p',   'webrip',  1080, 20, 'both',  4.000,  250.000),
    (14, 'WEBDL-1080p',    'webdl',   1080, 21, 'both',  4.000,  250.000),
    (15, 'Bluray-1080p',   'bluray',  1080, 22, 'both',  4.300,  258.000),
    (16, 'Remux-1080p',    'bluray',  1080, 23, 'both',  0.000,  400.000),
    (22, 'Raw-HD',         'hdtv',    1080, 24, 'both',  4.000,  400.000),
    (23, 'BR-DISK',        'bluray',  1080, 25, 'movie', 0.000,  400.000),
    (17, 'HDTV-2160p',     'hdtv',    2160, 26, 'both', 15.000,  400.000),
    (18, 'WEBRip-2160p',   'webrip',  2160, 27, 'both', 15.000,  400.000),
    (19, 'WEBDL-2160p',    'webdl',   2160, 28, 'both', 15.000,  400.000),
    (20, 'Bluray-2160p',   'bluray',  2160, 29, 'both', 20.000,  500.000),
    (21, 'Remux-2160p',    'bluray',  2160, 30, 'both',  0.000,  600.000);

INSERT INTO quality_profile (id, name, cutoff_quality_id, upgrade_allowed, items) VALUES
    (1, 'HD-1080p', 15, 1, JSON_ARRAY(
        JSON_OBJECT('quality_id', 12, 'allowed', true),
        JSON_OBJECT('quality_id', 13, 'allowed', true),
        JSON_OBJECT('quality_id', 14, 'allowed', true),
        JSON_OBJECT('quality_id', 15, 'allowed', true)
    )),
    (2, 'HD-720p/1080p', 15, 1, JSON_ARRAY(
        JSON_OBJECT('quality_id',  8, 'allowed', true),
        JSON_OBJECT('quality_id',  9, 'allowed', true),
        JSON_OBJECT('quality_id', 10, 'allowed', true),
        JSON_OBJECT('quality_id', 11, 'allowed', true),
        JSON_OBJECT('quality_id', 12, 'allowed', true),
        JSON_OBJECT('quality_id', 13, 'allowed', true),
        JSON_OBJECT('quality_id', 14, 'allowed', true),
        JSON_OBJECT('quality_id', 15, 'allowed', true)
    )),
    (3, 'Ultra-HD', 21, 1, JSON_ARRAY(
        JSON_OBJECT('quality_id', 17, 'allowed', true),
        JSON_OBJECT('quality_id', 18, 'allowed', true),
        JSON_OBJECT('quality_id', 19, 'allowed', true),
        JSON_OBJECT('quality_id', 20, 'allowed', true),
        JSON_OBJECT('quality_id', 21, 'allowed', true)
    ));

INSERT INTO naming_config (id) VALUES (1);

INSERT INTO delay_profile (id, usenet_delay, `order`) VALUES (1, 0, 2147483647);

INSERT INTO scheduled_task (name, interval_minutes) VALUES
    ('RssSync',           15),
    ('RefreshMetadata',  720),
    ('CheckDownloads',     1),
    ('ProcessImports',     1),
    ('ScanLibrary',      360),
    ('SearchWanted',     720),
    ('ReleasePending',     1),
    ('CheckHealth',       60),
    ('Housekeeping',    1440),
    ('BackupDatabase',  10080);

INSERT INTO config (name, value) VALUES
    
    ('instance_name',         'Foyer'),
    ('tmdb_api_key',          ''),
    ('tvdb_api_key',          ''),
    ('metadata_language',     'de-DE'),
    ('recycle_bin_path',      ''),
    ('recycle_bin_days',      '7'),
    ('use_hardlinks',         '1'),
    ('import_extra_files',    'srt,sub,idx,ass'),
    ('minimum_age_minutes',   '0'),
    ('retention_days',        '0'),
    ('rss_sync_enabled',      '1');
