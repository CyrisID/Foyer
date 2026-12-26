<?php

declare(strict_types=1);

namespace App\Media;

use App\Core\Database;

/**
 * Die Qualitaetsstufe aus dem, was in der Datei steht.
 *
 * Sonst kommt sie ausschliesslich aus dem Namen. Traegt eine Datei keinen —
 * nach einem Import heisst sie «Titel 2025.mkv», von Hand abgelegte
 * heissen oft gar nichts —, bleibt `quality_id` auf null. Und null ist
 * schlechter als alles: jedes Release gilt dann als Aufwertung, auch ein
 * 1080p-WEB gegen ein 4K-Remux. Auf der Seite steht «Unbekannt», daneben die
 * gemessenen 3840x2160, und beides zugleich.
 *
 * Abgeleitet wird nur, was sich belegen laesst.
 *
 * Die **Aufloesung** steht in der Datei und ist damit sicher. Die **Quelle**
 * — Scheibe, Streamdienst, Fernsehen — steht nicht darin; sie wird aus zwei
 * Anzeichen geschlossen:
 *
 * - **Verlustfreier Ton.** TrueHD, DTS-HD MA, PCM und FLAC kommen von der
 *   Scheibe. Kein Streamdienst liefert sie aus. Das ist das verlaesslichste
 *   Anzeichen, das eine Datei hergibt.
 * - **Bitrate.** Ein UHD-Remux laeuft bei 50 bis 100 Mbit/s, ein 2160p-WEB-DL
 *   bei 15 bis 25. Dazwischen liegt die Neukodierung von der Scheibe.
 *
 * Die Groessenbaender aus `quality_definition` taugen dafuer ausdruecklich
 * nicht: sie sind Ober- und Untergrenzen fuer die Annahme von Releases, keine
 * Kennzeichen. Ein grosses Remux liegt ueber jedem davon.
 *
 * Wo die Anzeichen nicht reichen, wird nach oben gerundet. Eine zu niedrig
 * geratene Stufe laedt zum Ueberschreiben ein — genau der Schaden, der hier
 * verhindert werden soll. Eine zu hohe kostet hoechstens eine Aufwertung, die
 * ausbleibt, und die laesst sich von Hand nachholen.
 */
final class QualitaetAusMessung
{
    /** Toncodecs, die es nur von der Scheibe gibt. */
    private const VERLUSTFREI = ['truehd', 'mlp', 'dts-hd', 'dts_hd', 'pcm', 'flac', 'alac'];

    /**
     * Ab dieser Bitrate (in kbit/s) ist es eine unangetastete Spur, je
     * Aufloesung. Darunter, aber ueber der WEB-Schwelle: von der Scheibe neu
     * kodiert.
     *
     * @var array<int, array{remux:int, scheibe:int}>
     */
    private const SCHWELLEN = [
        2160 => ['remux' => 45_000, 'scheibe' => 25_000],
        1080 => ['remux' => 22_000, 'scheibe' => 12_000],
        720  => ['remux' => 12_000, 'scheibe' =>  6_000],
    ];

    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Die abgeleitete Stufe, oder 0 wenn sich nichts belegen laesst.
     *
     * @param array<string, mixed> $datei Zeile aus media_file
     */
    public function fuer(array $datei): int
    {
        // Nur aus echten Messwerten. Geratenes aus dem Namen waere hier genau
        // die Quelle, der nicht zu trauen ist.
        if ((string) ($datei['media_source'] ?? '') !== 'ffprobe') {
            return 0;
        }

        $angaben = json_decode((string) ($datei['media_info'] ?? ''), true);

        if (!is_array($angaben)) {
            return 0;
        }

        $stufe = $this->stufe(
            (int) ($angaben['breite'] ?? 0),
            (int) ($angaben['hoehe'] ?? 0)
        );

        if ($stufe === null) {
            return 0;
        }

        $quelle = $this->quelle($angaben, $stufe);

        return $this->nachschlagen($stufe, $quelle);
    }

    /**
     * Die Aufloesungsstufe.
     *
     * Entschieden wird ueber die BREITE, nicht die Hoehe. Ein Kinofilm im
     * Breitbild misst 1920x800 — die Hoehe sagt dann 720p oder schlimmeres,
     * die Breite sagt richtig 1080p. Wer nach der Hoehe geht, stuft jeden
     * Breitbildfilm eine Stufe zu niedrig ein und laedt damit zum
     * Ueberschreiben ein, also genau zu dem Schaden, den diese Klasse
     * verhindern soll.
     *
     * Die Hoehe bleibt als Rueckfall, falls die Breite fehlt.
     */
    private function stufe(int $breite, int $hoehe): ?int
    {
        if ($breite > 0) {
            return match (true) {
                $breite >= 3000 => 2160,
                $breite >= 1600 => 1080,
                $breite >= 1100 => 720,
                $breite >= 900  => 576,
                $breite >= 600  => 480,
                default         => null,
            };
        }

        return match (true) {
            $hoehe >= 1700 => 2160,
            $hoehe >= 900  => 1080,
            $hoehe >= 600  => 720,
            $hoehe >= 500  => 576,
            $hoehe >= 380  => 480,
            default        => null,
        };
    }

    /**
     * @param array<string, mixed> $angaben
     * @return 'bluray-remux'|'bluray'|'webdl'
     */
    private function quelle(array $angaben, int $stufe): string
    {
        $schwellen = self::SCHWELLEN[$stufe] ?? null;
        $bitrate   = (int) round(((int) ($angaben['bitrate'] ?? 0)) / 1000);

        if ($this->hatVerlustfreienTon($angaben)) {
            // Verlustfreier Ton heisst Scheibe. Ob die Videospur unangetastet
            // blieb, entscheidet dann die Bitrate — eine Neukodierung mit
            // TrueHD-Ton ist gaengig.
            if ($schwellen === null || $bitrate >= $schwellen['remux']) {
                return 'bluray-remux';
            }

            return 'bluray';
        }

        if ($schwellen === null) {
            return 'webdl';
        }

        return match (true) {
            $bitrate >= $schwellen['remux']   => 'bluray-remux',
            $bitrate >= $schwellen['scheibe'] => 'bluray',
            default                           => 'webdl',
        };
    }

    /** @param array<string, mixed> $angaben */
    private function hatVerlustfreienTon(array $angaben): bool
    {
        foreach ((array) ($angaben['tonspuren'] ?? []) as $spur) {
            $codec = mb_strtolower((string) ($spur['codec'] ?? ''));

            if ($codec === '') {
                continue;
            }

            foreach (self::VERLUSTFREI as $muster) {
                if (str_contains($codec, $muster)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Die passende Stufe aus der Tabelle.
     *
     * «Remux» und «Bluray» teilen sich dieselbe `source`, unterschieden wird
     * ueber den Titel. Nicht ueber den Rang: dort steht bei 1080p auch
     * «BR-DISK» als hoechstes — ein ganzer Scheibenabzug, kein Messergebnis,
     * und nichts, was man einer einzelnen Datei ansehen koennte. Dasselbe gilt
     * fuer «Raw-HD». Beide bleiben aussen vor.
     */
    private function nachschlagen(int $stufe, string $quelle): int
    {
        $reihe = $this->database->all(
            'SELECT quality_id, source, title FROM quality_definition
              WHERE resolution = ? ORDER BY `rank` DESC',
            [$stufe]
        );

        $suche = match ($quelle) {
            'bluray-remux' => 'remux',
            'bluray'       => 'bluray',
            default        => 'webdl',
        };

        foreach ($reihe as $zeile) {
            $titel = mb_strtolower((string) $zeile['title']);

            if (str_contains($titel, 'disk') || str_contains($titel, 'raw')) {
                continue;
            }

            if (str_starts_with($titel, $suche)) {
                return (int) $zeile['quality_id'];
            }
        }

        // Gibt es die gesuchte Stufe bei dieser Aufloesung nicht, dann die
        // hoechste, die es gibt — nach oben runden ist hier das Sichere.
        foreach ($reihe as $zeile) {
            $titel = mb_strtolower((string) $zeile['title']);

            if (!str_contains($titel, 'disk') && !str_contains($titel, 'raw')) {
                return (int) $zeile['quality_id'];
            }
        }

        return 0;
    }
}
