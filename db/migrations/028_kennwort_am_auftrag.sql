-- Welches Kennwort an den Client ging.
--
-- Foyer sucht es in der NZB-Datei, im Releasenamen oder in der hinterlegten
-- Liste und gibt es weiter. Danach war es weg — und wenn im Ablageordner keine
-- Videodatei landet, ist genau das die Frage, die man sich stellt: lag es am
-- Kennwort, und wenn ja, welches war es?
--
-- Es steht offen im Releasenamen oder in der NZB und ist kein Geheimnis; es
-- hier zu fuehren, verraet nichts, was nicht ohnehin dabeisteht.

ALTER TABLE queue_item
    ADD COLUMN unpack_password VARCHAR(255) NULL
        COMMENT 'Kennwort, das an den Download-Client ging',
    ADD COLUMN password_source VARCHAR(20) NULL
        COMMENT 'Woher es stammt: nzb, name oder liste';
