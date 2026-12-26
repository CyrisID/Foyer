# Foyer

**Filme und Serien an einem Ort, eingerichtet im Browser, zu Hause auf Windows.**

Foyer ist eine komplette Neuentwicklung auf Basis von Windows und IIS. Kein
Linux-System, in das man sich als Einsteiger erst einarbeiten muss: Foyer läuft
auf einem gewöhnlichen Windows-Rechner mit IIS, PHP und MariaDB und wird Schritt
für Schritt im Browser eingerichtet.

![Die Übersicht von Foyer](docs/bilder/uebersicht.webp)

## Was Foyer kann

- **Eine Bibliothek für Filme und Serien** mit Plakaten, Beschreibungen und
  Besetzung von TMDB, OMDb oder Plex
- **Anträge:** Familie und Freunde wünschen sich Titel, du gibst sie mit einem
  Klick frei
- **Import und Umbenennung:** fertige Downloads landen sauber benannt im
  richtigen Ordner, Plex wird auf Wunsch benachrichtigt
- **Kalender** mit neuen Folgen, Kinostarts und Heimkino-Terminen
- **Dolby Vision umwandeln:** Kann dein Fernseher kein Dolby Vision, wandelt
  Foyer Dateien mit Profil 5 auf Wunsch automatisch nach HDR10 um
- **App für Samsung-Fernseher** (Tizen), im Ordner `fernseher`
- **Updates im Browser:** neues Paket auf der Systemseite hochladen, Foyer
  sichert vorher selbst

| Filme und Serien | Detailseite |
|:---:|:---:|
| ![Filme und Serien](docs/bilder/bestand.webp) | ![Detailseite einer Serie](docs/bilder/serie.webp) |
| **Kalender** | **Anträge** |
| ![Kalender](docs/bilder/kalender.webp) | ![Anträge](docs/bilder/antraege.webp) |

<sub>Die Bilder zeigen erfundene Musterdaten.</sub>

## Was du brauchst

- Windows mit **IIS** und dem Modul **URL Rewrite**
- **PHP 8.3** oder neuer, Non-Thread-Safe, als FastCGI
- **MariaDB 10.6** oder neuer (MySQL reicht nicht)

Optional: Plex, ffprobe und ffmpeg für Codec-Angaben und die
Dolby-Vision-Umwandlung, NSSM für den Hintergrunddienst.

## Installation

1. **Paket herunterladen und entpacken.** Unter
   [Releases](https://github.com/CyrisID/Foyer/releases) liegt `foyer-….zip`,
   darin ist alles enthalten. Kreuze vor dem Entpacken in den Eigenschaften der
   ZIP-Datei *Zulassen* an und entpacke sie nach `C:\inetpub`; Foyer liegt dann
   in `C:\inetpub\foyer`.

   Nimmst du stattdessen den Quelltext («Source code» oder `git clone`), hol die
   Abhängigkeiten selbst: `composer install --no-dev`.

2. **Datenbank anlegen:**

       CREATE DATABASE foyer CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
       CREATE USER 'foyer'@'localhost' IDENTIFIED BY 'ein-langes-kennwort';
       GRANT ALL PRIVILEGES ON foyer.* TO 'foyer'@'localhost';

3. **Site in IIS anlegen**, mit dem Ordner `public` als physischem Pfad und
   `*.php` über FastCGI an `php-cgi.exe`. Der Anwendungspool braucht
   Schreibrecht auf `config` und `var`, ebenso auf deine Medienordner und den
   Ablageordner des Download-Clients:

       icacls "C:\inetpub\foyer\config" /grant "IIS_IUSRS:(OI)(CI)M" /T
       icacls "C:\inetpub\foyer\var" /grant "IIS_IUSRS:(OI)(CI)M" /T

   Bekommt die Site einen Namen wie `foyer.example.org`, leitet Foyer auf HTTPS
   um und braucht dort ein Zertifikat. Über die IP-Adresse oder den Rechnernamen
   geht es ohne.

4. **Die Site im Browser öffnen.** Foyer leitet zum Installer `install.php`
   weiter. Er prüft zuerst alle Voraussetzungen und sagt bei jedem fehlenden
   Punkt, was zu tun ist. Danach führt er durch Datenbank, Administratorkonto,
   Medienordner und Metadaten.

   <table>
     <tr>
       <td><img src="docs/bilder/installer-pruefung.webp" alt="Prüfung der Voraussetzungen"></td>
       <td><img src="docs/bilder/installer-datenbank.webp" alt="Datenbank"></td>
       <td><img src="docs/bilder/installer-medien.webp" alt="Medien und Metadaten"></td>
     </tr>
   </table>

5. **Hintergrunddienst einrichten.** Im vorletzten Schritt zeigt der Installer
   die fertigen Befehle für NSSM, mit den Pfaden deines Servers. Ohne den Dienst
   ruft Foyer nichts ab und importiert nichts.

6. **Anmelden.** Beim ersten Mal führt dich der Assistent zu Indexer und
   Download-Client und prüft beide Verbindungen. Fertig.

## Aktualisieren

Auf der Systemseite das neue Paket `foyer-….zip` auswählen und einspielen.
Foyer sichert vorher Datenbank und Programmstand; Konfiguration und Protokolle
bleiben unberührt. Den Hintergrunddienst vorher kurz anhalten.

![Paket einspielen](docs/bilder/update.webp)

## Wenn etwas nicht geht

- **Nur die Startseite funktioniert:** URL Rewrite fehlt, oder die `web.config`
  liegt nicht in `public`.
- **Die Seite bleibt weiß:** Es fehlt Schreibrecht auf `var\cache`. Näheres
  steht in `var\log`.
- **Der Dienst startet nicht:** `php bin\worker.php --pruefen` sagt, woran es
  liegt.

## Rechtlicher Hinweis

Foyer verwaltet eine eigene Mediensammlung. Es enthält keine Filme, Serien oder
sonstigen Inhalte, stellt keine Zugänge zu Indexern oder Usenet-Anbietern bereit
und umgeht keinen Kopierschutz. Für die Einhaltung des Urheberrechts sind die
Nutzer selbst verantwortlich: Lade nur Inhalte herunter, zu deren Nutzung du
berechtigt bist.

## Lizenz

GPL-3.0-or-later, der Wortlaut steht in [`LICENSE`](LICENSE).
