-- Eintraege, die es nur gibt, weil ein Release dorthin importiert werden soll.
--
-- Wer unter Entdecken ein Release aufnimmt, braucht einen Eintrag als Ziel des
-- Imports — sonst hat die geholte Datei keinen Ort. Im Bestand hat dieser
-- Eintrag aber nichts verloren, solange nichts angekommen ist: er waere eine
-- leere Zeile, die etwas verspricht, was es noch nicht gibt.
--
-- Das Merkmal wird geloescht, sobald die erste Datei importiert ist, und auch
-- dann, wenn der Download scheitert. Sonst bliebe der Eintrag fuer immer
-- unsichtbar und niemand koennte den Fehlschlag sehen.
--
-- Wiederholbar: IF NOT EXISTS auf beiden Anweisungen, und die zwei sind
-- getrennt, damit nicht dieselbe Struktur in einer Anweisung faellt und
-- entsteht.

ALTER TABLE media_item
    ADD COLUMN IF NOT EXISTS im_zulauf TINYINT(1) NOT NULL DEFAULT 0;

CREATE INDEX IF NOT EXISTS idx_media_item_zulauf ON media_item (im_zulauf);
