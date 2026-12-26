-- Der Pfad zu ffprobe gehört in die Datenbank und nicht nur in die
-- Konfigurationsdatei: dort lässt er sich über die Oberfläche ändern, ohne
-- dass jemand auf den Server muss.

INSERT IGNORE INTO config (name, value) VALUES ('ffprobe_path', '');
