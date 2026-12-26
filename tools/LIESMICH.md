# tools

Beigelegte Hilfsdateien.

## cacert.pem

Das Bündel mit Wurzelzertifikaten von Mozilla, bezogen über
<https://curl.se/docs/caextract.html>.

Foyer benutzt es **nur als Rückfall**. Vorrang hat immer, was auf dem Server
eingerichtet ist: `curl.cainfo` oder `openssl.cafile` aus der `php.ini`, sonst
die Voreinstellung von OpenSSL. Erst wenn davon nichts brauchbar ist, greift
diese Datei.

Der Grund für diese Reihenfolge: ein mitgeliefertes Bündel altert. Wird eine
Zertifizierungsstelle nachträglich für nicht mehr vertrauenswürdig erklärt,
erfährt diese Datei davon nichts. Ein vom Betriebssystem gepflegtes Bündel
bekommt solche Änderungen mit, ein eingefrorenes nicht.

Wer die Datei aktuell halten will, lädt sie schlicht neu herunter und
überschreibt sie. Die Systemseite zeigt an, wie alt die gerade benutzte ist.

## ffprobe.exe

Nicht mitgeliefert. Wer Angaben zu Codec und Auflösung möchte, legt
`ffprobe.exe` hier ab; Foyer findet sie dann von selbst.
