-- Sprache im Qualitätsprofil, und Platz für die tatsächlichen Medienangaben.
--
-- Bis hierher stammte die Qualität ausschliesslich aus dem Dateinamen. Das
-- geht erstaunlich weit, aber Namen lügen: eine Datei heisst "1080p" und ist
-- eine hochskalierte DVD, oder sie heisst gar nichts und ist 4K. Wer seine
-- Sammlung nach dem Muster "Film (2024).mkv" ablegt, hat im Namen überhaupt
-- keine Angabe.
--
-- media_file.media_info gab es schon, wurde aber nie gefüllt. Neu ist, woher
-- die Angabe stammt: aus dem Namen geraten oder aus der Datei gelesen.

ALTER TABLE media_file
    ADD COLUMN IF NOT EXISTS media_source VARCHAR(12) NULL
        COMMENT 'name oder ffprobe: woher Auflösung und Sprachen stammen',
    ADD COLUMN IF NOT EXISTS languages VARCHAR(64) NULL
        COMMENT 'Tonspuren, Komma getrennt, etwa de,en';

ALTER TABLE media_file ADD INDEX IF NOT EXISTS ix_file_languages (languages);

-- Die Sprachwahl gehört zum Profil: wer nur deutsche Filme will, will das
-- für alles, was mit diesem Profil überwacht wird.
ALTER TABLE quality_profile
    ADD COLUMN IF NOT EXISTS languages VARCHAR(64) NULL
        COMMENT 'gewünschte Tonsprachen, Komma getrennt; leer heisst egal',
    ADD COLUMN IF NOT EXISTS language_required TINYINT(1) NOT NULL DEFAULT 0
        COMMENT '1 = ohne passende Sprache wird abgelehnt, 0 = nur bevorzugt';
