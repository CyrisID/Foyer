-- Ueberzaehlige Ton- und Untertitelspuren entfernen (0.8.37).
--
-- Die Auftraege laufen durch dieselbe Reihe und denselben Laeufer wie die
-- Umwandlung von Dolby Vision 5: «art» sagt, was zu tun ist. Frisch
-- importierte Dateien haben Vorrang vor dem Bestand, sonst warteten neue
-- Filme hinter der ersten Durchsicht der ganzen Bibliothek.
ALTER TABLE umwandlung
    ADD COLUMN IF NOT EXISTS art VARCHAR(16) NOT NULL DEFAULT 'dv5'
        COMMENT 'dv5: Dolby Vision 5 nach HDR10; spuren: ueberzaehlige Spuren entfernen' AFTER item_id,
    ADD COLUMN IF NOT EXISTS vorrang TINYINT(1) NOT NULL DEFAULT 0
        COMMENT '1: frisch importiert, kommt vor dem Bestand dran' AFTER art,
    ADD COLUMN IF NOT EXISTS entfernt VARCHAR(255) NULL
        COMMENT 'was entfernt wurde, fuer die Anzeige' AFTER meldung;
