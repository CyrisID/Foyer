-- Fehlversuche bei der Anmeldung, damit Foyer im offenen Netz nicht
-- unbegrenzt durchprobiert werden kann.
--
-- Gezaehlt wird nach Absenderadresse UND nach Benutzername. Beides ist noetig:
-- ohne die Adresse koennte jemand hundert Konten je einmal durchprobieren,
-- ohne den Namen koennte er ein Konto von hundert Adressen aus angehen.

CREATE TABLE IF NOT EXISTS login_attempt (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip          VARBINARY(16)   NOT NULL,
    username    VARCHAR(190)    NOT NULL,
    erfolgreich TINYINT(1)      NOT NULL DEFAULT 0,
    versucht_am DATETIME        NOT NULL,
    PRIMARY KEY (id),
    KEY idx_attempt_ip   (ip, versucht_am),
    KEY idx_attempt_user (username, versucht_am)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
