-- Wie ein Download endet, steht seit 0.8 an einer Stelle (src/Download/Abschluss.php).
--
-- 1. Fortschritt merken. Ein Download, der drei Tage lang nicht vorankommt, weil
--    Teile fehlen oder er haengt, wird abgebrochen, gesperrt und durch einen
--    anderen Release ersetzt. Gezaehlt wird ab dem letzten Fortschritt, nicht ab
--    dem Holen: ein grosses Paket, das stetig laedt, bleibt unbehelligt.
ALTER TABLE queue_item ADD COLUMN fortschritt_am DATETIME NULL AFTER added_at;

-- 2. Liegengebliebenes noch einmal vorlegen. Bisher blieb ein Auftrag mit
--    «Nichts zu uebernehmen» oder «ohne Zuordnung» als Hinweis stehen, samt
--    Ordner in complete und Eintrag beim Client. Der Import entscheidet jetzt
--    jeden dieser Faelle endgueltig und raeumt dabei auf.
UPDATE queue_item SET status = 'completed', status_message = NULL
 WHERE status = 'warning' AND output_path IS NOT NULL AND output_path <> '';
