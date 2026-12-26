-- Woran ein Auftrag haengt und wann es weitergeht.
--
-- 037 merkte sich nur den Zeitpunkt eines gescheiterten Importversuchs, und
-- der Downloadabgleich legte den Auftrag eine halbe Stunde spaeter wieder vor,
-- gleich aus welchem Grund. Jetzt steht die Ursache dabei, und nach ihr
-- richtet sich, was geschieht:
--
--   hindernis         ziel, platz, quelle, einstellung, belegt, fehler,
--                     entpackplatz (siehe App\Library\Importhindernis)
--   hindernis_pfad    was geprueft wird: der Ordner, in den geschrieben werden
--                     soll, das Laufwerk, auf dem Platz fehlt, die Ablage;
--                     bei einer fehlenden Einstellung ihr Name
--   hindernis_bedarf  wie viele Bytes frei sein muessen
--   versuche          Fehlversuche in Folge mit derselben Ursache
--   wieder_ab         fruehester naechster Versuch (1, 2, 4, 8, dann 15 Minuten)
--
-- Was an der Umgebung liegt, wird jede Minute nachgeprueft, und der Import
-- laeuft an, sobald es behoben ist.
ALTER TABLE queue_item
    ADD COLUMN IF NOT EXISTS hindernis VARCHAR(16) NULL AFTER import_versuch_am,
    ADD COLUMN IF NOT EXISTS hindernis_pfad VARCHAR(1024) NULL AFTER hindernis,
    ADD COLUMN IF NOT EXISTS hindernis_bedarf BIGINT UNSIGNED NULL AFTER hindernis_pfad,
    ADD COLUMN IF NOT EXISTS versuche SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER hindernis_bedarf,
    ADD COLUMN IF NOT EXISTS wieder_ab DATETIME NULL AFTER versuche;

-- Was 0.8.12 als voruebergehenden Importfehler zurueckgestellt hat, kommt
-- gleich wieder dran und wird dabei neu eingeordnet.
UPDATE queue_item
   SET hindernis = 'fehler', wieder_ab = NOW()
 WHERE status = 'warning' AND import_versuch_am IS NOT NULL AND hindernis IS NULL;

-- Der Ordner-Scan nahm fuer Dateien ohne Qualitaetsangabe im Namen WEBDL an,
-- auch wo die Messung etwas anderes ergibt. Der naechste Scan prueft solche
-- Dateien einmal nach (ScanLibraryTask::qualitaetNachpruefen).
INSERT INTO config (name, value) VALUES ('qualitaet_nachpruefen', '1')
    ON DUPLICATE KEY UPDATE value = '1';
