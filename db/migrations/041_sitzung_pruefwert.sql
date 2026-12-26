-- Sitzungen stehen nur noch als Pruefwert in der Tabelle.
--
-- Bis 0.8.19 stand in app_session.token derselbe Wert wie im Sitzungskeks.
-- Wer die Datenbank oder eine Sicherung aus var/backup lesen konnte, war damit
-- dreissig Tage lang ohne Kennwort angemeldet. Seit 0.8.20 steht dort der
-- Pruefwert des Kekses (SHA-256, Base64; siehe App\Web\Auth::pruefwert).
--
-- Die alten Sitzungen werden nicht umgerechnet, sondern beendet: ihre Werte
-- stehen in den Sicherungen von vorher und blieben sonst bis zu dreissig Tage
-- gueltig. Jeder meldet sich nach dem Update einmal neu an.
DELETE FROM app_session;

-- Base64 unterscheidet Gross- und Kleinschreibung, der Vergleich jetzt auch.
ALTER TABLE app_session MODIFY token CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;
