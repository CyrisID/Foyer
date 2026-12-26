-- Fernseher koppeln.
--
-- Der Fernseher zeigt einen Code, ein angemeldeter Benutzer bestaetigt ihn
-- unter Einstellungen -> Fernseher. Bis dahin haelt der Fernseher nur einen
-- Keks, dessen Pruefwert hier steht (siehe App\Web\Auth::pruefwert). Ein Code
-- gilt zehn Minuten.
CREATE TABLE IF NOT EXISTS tv_kopplung (
    merkmal    CHAR(44)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY
               COMMENT 'Pruefwert des Kopplungskekses am Fernseher',
    code       CHAR(6)      CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    user_id    INT UNSIGNED NULL COMMENT 'wer den Code bestaetigt hat',
    geraet     VARCHAR(64)  NULL,
    angelegt   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_tv_kopplung_code (code),
    KEY ix_tv_kopplung_alter (angelegt),
    CONSTRAINT fk_tv_kopplung_user FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Eine gekoppelte Sitzung traegt den Namen des Geraets. Sie bleibt, solange
-- sie benutzt wird: «zuletzt» merkt sich die Benutzung, und mit ihr rueckt das
-- Ablaufdatum nach (App\Web\Auth::user).
ALTER TABLE app_session ADD COLUMN IF NOT EXISTS geraet VARCHAR(64) NULL AFTER user_agent;
ALTER TABLE app_session ADD COLUMN IF NOT EXISTS zuletzt DATETIME NULL AFTER geraet;
