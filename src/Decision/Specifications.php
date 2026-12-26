<?php

declare(strict_types=1);

namespace App\Decision;

use App\Core\Config;
use App\Core\Database;
use App\Domain\MediaType;
use App\Domain\QualityProfile;

/**
 * Die einzelnen Pruefungen, die ueber ein Release entscheiden.
 *
 * Sie stehen als Methoden beieinander, weil sie sich denselben
 * Datenbankzugriff teilen und eine Aufteilung in viele kleine Dateien bei
 * einer Anwendung dieser Groesse mehr Uebersicht kostet als sie bringt. Die
 * Reihenfolge: billige Pruefungen zuerst, teure Datenbankabfragen zuletzt.
 */
final class Specifications
{
    public function __construct(
        private readonly Database $database,
        private readonly Config $config,
    ) {
    }

    /**
     * @return list<Rejection>
     */
    public function checkAll(ReleaseCandidate $candidate, QualityProfile $profile): array
    {
        $rejections = [];

        foreach ([
            $this->wirdUeberwacht($candidate),
            $this->kennungStimmt($candidate),
            $this->notUnknownQuality($candidate),
            $this->qualityAllowedByProfile($candidate, $profile),
            $this->notRawDisk($candidate),
            $this->minimumAge($candidate),
            $this->retention($candidate),
            $this->acceptableSize($candidate, $profile),
            $this->blocklisted($candidate),
            $this->upgradeable($candidate, $profile),
            $this->alreadyInQueue($candidate, $profile),
            $this->alreadyGrabbed($candidate),
            $this->spracheStimmt($candidate, $profile),
            $this->formateStimmen($candidate, $profile),
        ] as $rejection) {
            if ($rejection !== null) {
                $rejections[] = $rejection;
            }
        }

        return $rejections;
    }

    /**
     * Widerspricht die Kennung des Indexers dem Eintrag?
     *
     * Viele Indexer nennen zu einem Beitrag die TMDB-, TVDB- oder IMDb-
     * Kennung. Foyer ordnet trotzdem nach dem Namen zu, und «Nebelkind» von
     * 1922 und von 2024 heissen gleich. Stehen beide Kennungen fest und sind
     * verschieden, ist es ein anderer Titel. Fehlt eine Seite oder steht dort
     * 0, sagt das nichts; dann bleibt es beim Namen.
     */
    private function kennungStimmt(ReleaseCandidate $candidate): ?Rejection
    {
        $release = $candidate->release;
        $item    = $candidate->item;

        $paare = [
            'TMDB' => [(int) $release->tmdbId, (int) ($item['tmdb_id'] ?? 0)],
            'TVDB' => [(int) $release->tvdbId, (int) ($item['tvdb_id'] ?? 0)],
            'IMDb' => [self::imdbZahl($release->imdbId), self::imdbZahl($item['imdb_id'] ?? null)],
        ];

        foreach ($paare as $quelle => [$vomIndexer, $vomEintrag]) {
            if ($vomIndexer > 0 && $vomEintrag > 0 && $vomIndexer !== $vomEintrag) {
                return new Rejection(
                    'Kennung',
                    sprintf('Der Indexer ordnet es %s %d zu, der Eintrag hat %d', $quelle, $vomIndexer, $vomEintrag)
                );
            }
        }

        return null;
    }

    /**
     * Derselbe Film oder nur derselbe Name?
     *
     * Gefragt wird das bei der automatischen Suche und beim RSS-Abruf. Beide
     * sehen seit 0.8.46 mehr Releases, und bis dahin genuegte dort der Titel:
     * «Restless.Echo.2002…» haette fuer «Restless Echo» von 2026 gezaehlt.
     *
     * Ein Jahr Abstand ist erlaubt, Festival und Kinostart liegen oft in zwei
     * Jahren. Nennt der Indexer dieselbe Kennung wie der Eintrag, steht der
     * Film fest. Nur bei Filmen: im Namen einer Serienfolge steht oft das Jahr
     * der Staffel.
     */
    public function jahrStimmt(ReleaseCandidate $candidate): ?Rejection
    {
        $vomRelease = (int) $candidate->parsed->year;
        $vomEintrag = (int) ($candidate->item['year'] ?? 0);

        if ($candidate->mediaType() !== MediaType::Movie
            || $vomRelease <= 0 || $vomEintrag <= 0 || abs($vomRelease - $vomEintrag) <= 1
        ) {
            return null;
        }

        $tmdb = (int) $candidate->release->tmdbId;
        $imdb = self::imdbZahl($candidate->release->imdbId);

        if (($tmdb > 0 && $tmdb === (int) ($candidate->item['tmdb_id'] ?? 0))
            || ($imdb > 0 && $imdb === self::imdbZahl($candidate->item['imdb_id'] ?? null))
        ) {
            return null;
        }

        return new Rejection('Jahr', sprintf(
            'Das Release ist von %d, der Eintrag von %d',
            $vomRelease,
            $vomEintrag
        ));
    }

    /** «tt0133093» und «0133093» sind dieselbe Kennung. */
    private static function imdbZahl(mixed $wert): int
    {
        return (int) ltrim(trim((string) $wert), 'tT');
    }

    /**
     * Wird ueberhaupt gesucht, was hier angeboten wird?
     *
     * `SearchWanted` fragt das beim Zusammenstellen seiner Liste: es nimmt nur
     * Einheiten mit `u.monitored = 1 AND i.monitored = 1`. Der RSS-Zulauf hat
     * keine solche Liste — er bekommt, was der Indexer gerade veroeffentlicht,
     * ordnet es einer Folge zu und greift zu, wenn die Qualitaet passt. Nach
     * der Ueberwachung fragte auf diesem Weg niemand.
     *
     * Damit wirkte eine Staffelauswahl nur halb: die gezielte Suche liess
     * pausierte Staffeln in Ruhe, der RSS-Zulauf holte sie trotzdem, sobald
     * dort etwas auftauchte. Wer nur Staffel 4 ausgewaehlt hatte, bekam die
     * uebrigen drei binnen Tagen hinterher.
     *
     * Die Pruefung steht deshalb hier und nicht in `RssSyncTask`: an dieser
     * Stelle kommt jeder Weg vorbei, auch der naechste, den jemand baut.
     *
     * Abgelehnt wird dauerhaft. Ein pausierter Eintrag wird nicht in ein paar
     * Stunden wieder interessant — er ist abgeschaltet, und das ist eine
     * Entscheidung, keine Verzoegerung.
     */
    private function wirdUeberwacht(ReleaseCandidate $candidate): ?Rejection
    {
        if ((int) ($candidate->item['monitored'] ?? 1) === 0) {
            return new Rejection('Überwachung', sprintf(
                '%s ist pausiert',
                (string) ($candidate->item['title'] ?? 'Der Eintrag')
            ));
        }

        $einheiten = $candidate->unitIds();

        if ($einheiten === []) {
            return null;
        }

        $platzhalter = implode(',', array_fill(0, count($einheiten), '?'));

        $ueberwacht = (int) $this->database->scalar(
            "SELECT COUNT(*) FROM media_unit WHERE id IN ($platzhalter) AND monitored = 1",
            $einheiten
        );

        // Ein Staffelpaket darf durch, sobald eine der enthaltenen Folgen
        // gesucht wird. Alles andere hiesse: wer eine einzelne Folge pausiert,
        // bekommt die ganze Staffel nicht mehr.
        if ($ueberwacht > 0) {
            return null;
        }

        return new Rejection('Überwachung', count($einheiten) === 1
            ? 'Die Folge ist pausiert'
            : 'Alle betroffenen Folgen sind pausiert');
    }

    /**
     * Bringt das Release genug Punkte mit?
     *
     * Die Qualitaetsstufe sagt nichts darueber, was im Namen sonst noch steht.
     * Ein Profil kann deshalb eine Untergrenze setzen: «nimm nichts, was unter
     * null liegt» haelt zum Beispiel Fassungen mit eingebrannten Untertiteln
     * heraus, auch wenn die Aufloesung stimmt.
     *
     * Ohne Untergrenze — der Vorgabe — wird hier nichts abgelehnt.
     */
    private function formateStimmen(ReleaseCandidate $candidate, QualityProfile $profile): ?Rejection
    {
        $grenze = $profile->mindestpunkte();

        if ($grenze === 0) {
            return null;
        }

        $punkte = (new Formatbewertung($this->database))
            ->punkte($candidate->release->title, $profile->id());

        if ($punkte >= $grenze) {
            return null;
        }

        return new Rejection('Formate', sprintf(
            '%d Punkte, das Profil verlangt mindestens %d',
            $punkte,
            $grenze
        ));
    }

    /**
     * Enthaelt das Release eine der gewuenschten Tonsprachen?
     *
     * Abgelehnt wird nur, wenn die Sprache im Profil als zwingend gilt.
     *
     * Zwei Quellen, beide zugleich: was der Indexer meldet UND was der Name
     * hergibt. Nicht eine statt der anderen — manche Indexer tragen bei vielen
     * Beitraegen «English» ein, die Sprache des Originals, waehrend der Name
     * «German.DL» sagt, also eine deutsche Tonspur dazu. Wer Deutsch zwingend
     * verlangte, bekam mit der alten Reihenfolge gar nichts mehr.
     *
     * Sagt keiner etwas, ist die Sprache unbekannt — und dann wird abgelehnt,
     * weil eine selbsttaetige Suche unbeaufsichtigt laeuft und niemand
     * nachsieht, was sie geholt hat. Unter Entdecken ist das anders: dort
     * sitzt ein Mensch davor, und dort bleibt Unbekanntes stehen.
     */
    private function spracheStimmt(ReleaseCandidate $candidate, QualityProfile $profile): ?Rejection
    {
        $gewuenscht = $profile->sprachen();

        if ($gewuenscht === [] || !$profile->spracheZwingend()) {
            return null;
        }

        $sprache   = \App\Parser\Sprache::zusammen(
            $candidate->release->sprachen,
            $candidate->release->title
        );
        $vorhanden = $sprache['sprachen'];
        $woher     = match ($sprache['herkunft']) {
            'indexer' => 'laut Indexer',
            'name'    => 'im Namen steht',
            default   => 'gefunden wurde',
        };

        if (\App\Parser\Sprache::passt($vorhanden, $gewuenscht, $profile->multiGilt())) {
            return null;
        }

        $namen = implode(' oder ', array_map(
            static fn (string $k): string => \App\Parser\Sprache::name($k),
            $gewuenscht
        ));

        return new Rejection('Sprache', $vorhanden === []
            ? sprintf('%s verlangt, die Sprache ist unbekannt', $namen)
            : sprintf('%s verlangt, %s %s', $namen, $woher,
                \App\Parser\Sprache::anzeige($vorhanden)));
    }

    /**
     * Ohne erkannte Qualitaet laesst sich weder Groesse noch Aufwertung
     * beurteilen. Das Original nimmt solche Releases ebenfalls nicht.
     */
    private function notUnknownQuality(ReleaseCandidate $candidate): ?Rejection
    {
        if ($candidate->qualityId() !== 0) {
            return null;
        }

        return new Rejection('Qualität', 'Qualität nicht erkennbar');
    }

    private function qualityAllowedByProfile(ReleaseCandidate $candidate, QualityProfile $profile): ?Rejection
    {
        if ($profile->isAllowed($candidate->qualityId())) {
            return null;
        }

        return new Rejection(
            'Qualität',
            sprintf(
                '%s ist im Profil %s nicht erlaubt',
                $profile->title($candidate->qualityId()),
                $profile->name()
            )
        );
    }

    /** Vollstaendige Bluray-Abbilder sind fuer eine Mediathek unbrauchbar. */
    private function notRawDisk(ReleaseCandidate $candidate): ?Rejection
    {
        if (preg_match('/\b(?:BDMV|VIDEO_TS|AVCHD|BR-?DISK|M2TS)\b/i', $candidate->release->title) !== 1) {
            return null;
        }

        return new Rejection('Format', 'Rohes Datenträgerabbild');
    }

    /**
     * Ganz frische Usenet-Beitraege sind oft noch unvollstaendig verteilt. Wer
     * zu frueh greift, holt sich fehlende Segmente.
     */
    private function minimumAge(ReleaseCandidate $candidate): ?Rejection
    {
        $minimum = $this->config->settingInt('minimum_age_minutes', 0);

        if ($minimum <= 0 || $candidate->release->publishedAt === null) {
            return null;
        }

        $ageMinutes = (int) floor((time() - $candidate->release->publishedAt->getTimestamp()) / 60);

        if ($ageMinutes >= $minimum) {
            return null;
        }

        return new Rejection(
            'Alter',
            sprintf('Erst %d Minuten alt, gefordert sind %d', $ageMinutes, $minimum)
        );
    }

    /** Aelter als die Vorhaltezeit des Providers heisst: nicht mehr abrufbar. */
    private function retention(ReleaseCandidate $candidate): ?Rejection
    {
        $retention = $this->config->settingInt('retention_days', 0);

        if ($retention <= 0 || $candidate->release->publishedAt === null) {
            return null;
        }

        $ageDays = (int) floor($candidate->release->ageInDays());

        if ($ageDays <= $retention) {
            return null;
        }

        return new Rejection(
            'Vorhaltezeit',
            sprintf('%d Tage alt, Vorhaltezeit sind %d Tage', $ageDays, $retention)
        );
    }

    /**
     * Groesse gegen die Qualitaetsdefinition pruefen. Die Schranken stehen als
     * Megabyte je Minute in der Datenbank, deshalb geht die Laufzeit aller
     * betroffenen Einheiten ein: eine Doppelfolge darf doppelt so gross sein.
     */
    private function acceptableSize(ReleaseCandidate $candidate, QualityProfile $profile): ?Rejection
    {
        $size = $candidate->release->size;

        if ($size <= 0) {
            return null;
        }

        $runtime = $candidate->totalRuntime();

        if ($runtime <= 0) {
            // Ohne bekannte Laufzeit laesst sich nichts pruefen. Das Original
            // lehnt hier ab; das ist zu streng, solange die Metadaten noch
            // fehlen, deshalb hier nur durchlassen.
            return null;
        }

        [$min, $max] = $profile->sizeLimits($candidate->qualityId(), $runtime);

        if ($min !== null && $size < $min) {
            return new Rejection(
                'Größe',
                sprintf('%s ist kleiner als das Minimum %s für %d Minuten',
                    $this->humanSize($size), $this->humanSize($min), $runtime)
            );
        }

        if ($max !== null && $size > $max) {
            return new Rejection(
                'Größe',
                sprintf('%s überschreitet das Maximum %s für %d Minuten',
                    $this->humanSize($size), $this->humanSize($max), $runtime)
            );
        }

        return null;
    }

    /**
     * Was ffprobe an dieser Datei tatsaechlich gemessen hat, oder 0.
     *
     * Nur wenn die Angaben auch wirklich aus der Datei stammen: geratene
     * Werte aus dem Namen waeren hier genau die Quelle, der nicht zu trauen
     * ist.
     *
     * @param array<string, mixed> $datei
     */
    private static function gemesseneHoehe(array $datei): int
    {
        if ((string) ($datei['media_source'] ?? '') !== 'ffprobe') {
            return 0;
        }

        $angaben = json_decode((string) ($datei['media_info'] ?? ''), true);

        return is_array($angaben) ? (int) ($angaben['hoehe'] ?? 0) : 0;
    }

    private function blocklisted(ReleaseCandidate $candidate): ?Rejection
    {
        $hit = $this->database->one(
            'SELECT message FROM blocklist WHERE source_title = ? LIMIT 1',
            [$candidate->release->title]
        );

        if ($hit === null) {
            return null;
        }

        return new Rejection(
            'Sperrliste',
            'Steht auf der Sperrliste' . ($hit['message'] !== null ? ": {$hit['message']}" : '')
        );
    }

    /**
     * Lohnt sich das Release gegenueber dem, was schon da ist?
     *
     * Geprueft wird gegen die beste vorhandene Datei aller betroffenen
     * Einheiten. Ist auch nur eine Einheit noch ohne Datei, wird angenommen:
     * eine Doppelfolge, von der eine Haelfte fehlt, ist ein Gewinn.
     */
    private function upgradeable(ReleaseCandidate $candidate, QualityProfile $profile): ?Rejection
    {
        $unitIds = $candidate->unitIds();

        if ($unitIds === []) {
            return null;
        }

        $placeholders = implode(',', array_fill(0, count($unitIds), '?'));

        // «Nicht aufwerten» gilt auf jedem Weg. Bisher fragte nur die
        // Aufwertungssuche danach; der RSS-Abruf ersetzte abgewaehlte Folgen
        // trotzdem, sobald dort eine bessere Fassung auftauchte. Das gilt auch
        // fuer ein Paket, das eine Luecke fuellt: beim Import ueberschriebe es
        // die geschuetzten Folgen gleich mit. Die Luecke fuellt die Einzelsuche.
        $geschuetzt = (int) $this->database->scalar(
            "SELECT COUNT(*) FROM media_unit u
              WHERE u.id IN ($placeholders) AND u.upgrade_wanted = 0
                AND EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)",
            $unitIds
        );

        if ($geschuetzt > 0) {
            return new Rejection(
                'Aufwertung',
                count($unitIds) === 1
                    ? 'Bereits vorhanden, Aufwertung abgewählt'
                    : sprintf('%d der Folgen sind vorhanden und von der Aufwertung abgewählt', $geschuetzt)
            );
        }

        $missing = (int) $this->database->scalar(
            "SELECT COUNT(*) FROM media_unit u
          LEFT JOIN unit_file uf ON uf.unit_id = u.id
              WHERE u.id IN ($placeholders) AND uf.file_id IS NULL",
            $unitIds
        );

        if ($missing > 0) {
            return null;
        }

        $existing = $this->database->all(
            "SELECT DISTINCT f.quality_id, f.quality_revision, f.media_source, f.media_info
               FROM media_file f
               JOIN unit_file uf ON uf.file_id = f.id
              WHERE uf.unit_id IN ($placeholders)",
            $unitIds
        );

        foreach ($existing as $file) {
            $currentQuality  = (int) $file['quality_id'];
            $currentRevision = (int) $file['quality_revision'];

            if (!$profile->upgradeAllowed()) {
                return new Rejection(
                    'Aufwertung',
                    sprintf('Bereits vorhanden als %s, Aufwertung im Profil abgeschaltet',
                        $profile->title($currentQuality))
                );
            }

            if ($profile->cutoffMet($currentQuality, $currentRevision)) {
                return new Rejection(
                    'Aufwertung',
                    sprintf('Wunschqualität mit %s bereits erreicht', $profile->title($currentQuality))
                );
            }

            /*
             * Ein Rueckschritt in der Aufloesung ist keine Aufwertung.
             *
             * Die Qualitaetsstufe kommt aus dem Namen. Traegt eine Datei
             * keinen — nach einem Import heisst sie «Titel 2025.mkv» —,
             * bleibt `quality_id` auf null, und null ist schlechter als alles.
             * Jedes Release gilt dann als Aufwertung, auch ein 1080p-WEB
             * gegen ein 4K-Remux.
             *
             * ffprobe weiss es besser, und sein Wissen steht in `media_info`.
             * Mehr als die Aufloesung laesst sich daraus nicht ableiten, aber
             * fuer diese Frage genuegt sie. Die Pruefung steht hier und nicht
             * erst beim Import, damit die Datei gar nicht erst ueber die
             * Leitung geht.
             */
            $gemessen = self::gemesseneHoehe($file);

            /*
             * Die Aufloesung des Kandidaten: erst aus dem Namen, sonst vom
             * Indexer.
             *
             * Manche Indexer liefern «resolution» als «1920x800 2.4:1» — aus
             * der Datei gelesen, nicht geraten. Damit greift die
             * Rueckschrittspruefung auch bei Releases, deren Name keine
             * Aufloesung nennt, und zwar hier bei der Entscheidung statt erst
             * beim Import. Dann geht das Release gar nicht erst ueber die
             * Leitung.
             *
             * Ueber die Breite, nicht die Hoehe: 1920x800 ist 1080p, nach der
             * Hoehe waere es 720p.
             */
            $hoeheKandidat = $candidate->parsed->quality->resolution;

            if ($hoeheKandidat <= 0 && $candidate->release->breite > 0) {
                $hoeheKandidat = match (true) {
                    $candidate->release->breite >= 3000 => 2160,
                    $candidate->release->breite >= 1600 => 1080,
                    $candidate->release->breite >= 1100 => 720,
                    $candidate->release->breite >= 900  => 576,
                    default                             => 480,
                };
            }

            if ($gemessen > 0 && $hoeheKandidat > 0 && $hoeheKandidat < $gemessen) {
                return new Rejection('Qualität', sprintf(
                    '%dp wäre ein Rückschritt: die vorhandene Datei ist gemessen %dp',
                    $hoeheKandidat,
                    $gemessen
                ));
            }

            if (!$profile->isUpgrade($currentQuality, $currentRevision, $candidate->qualityId(), $candidate->revision())) {
                return new Rejection(
                    'Aufwertung',
                    sprintf('%s ist keine Verbesserung gegenüber %s',
                        $profile->title($candidate->qualityId()),
                        $profile->title($currentQuality))
                );
            }
        }

        return null;
    }

    /**
     * Laeuft fuer dieselbe Einheit schon ein Download, wird nur uebernommen,
     * was besser ist als der laufende.
     */
    private function alreadyInQueue(ReleaseCandidate $candidate, QualityProfile $profile): ?Rejection
    {
        $unitIds = $candidate->unitIds();

        if ($unitIds === []) {
            return null;
        }

        $placeholders = implode(',', array_fill(0, count($unitIds), '?'));

        // Gescheitert oder importiert zaehlt nicht als laufend.
        //
        // «failed» ist Foyers Urteil nach einem Importversuch oder ein
        // Fehlschlag beim Client: die Datei hatte die falsche Sprache, es lag
        // nichts Brauchbares im Ablageordner. Zaehlte das weiter mit,
        // blockierte es genau das, was es ersetzen soll: jede deutsche Fassung
        // wuerde mit «Läuft bereits als WEBDL-2160p» abgewiesen, waehrend das
        // franzoesische Release laengst weggeraeumt ist.
        //
        // «warning» zaehlte bis 0.8.12 ebenfalls nicht, weil es damals genau
        // diese Urteile trug. Heute traegt es einen fertigen Download, dessen
        // Import auf Platz, einen Zielordner oder eine Einstellung wartet.
        // Ein zweites Release dafuer zu holen hiesse, dasselbe noch einmal zu
        // laden und am selben Hindernis scheitern zu lassen.
        $queued = $this->database->all(
            "SELECT q.title, q.quality_id, q.quality_revision
               FROM queue_item q
               JOIN queue_unit qu ON qu.queue_id = q.id
              WHERE qu.unit_id IN ($placeholders)
                AND q.status NOT IN ('failed', 'imported')",
            $unitIds
        );

        foreach ($queued as $entry) {
            $isUpgrade = $profile->isUpgrade(
                (int) $entry['quality_id'],
                (int) $entry['quality_revision'],
                $candidate->qualityId(),
                $candidate->revision()
            );

            if (!$isUpgrade) {
                return new Rejection(
                    'Warteschlange',
                    sprintf('Läuft bereits als %s', $profile->title((int) $entry['quality_id']))
                );
            }
        }

        return null;
    }

    /** Dasselbe Release nicht zweimal holen, auch nicht nach einem Neustart. */
    private function alreadyGrabbed(ReleaseCandidate $candidate): ?Rejection
    {
        $grabbed = $this->database->scalar(
            "SELECT id FROM history
              WHERE source_title = ? AND event_type = 'grabbed'
                AND occurred_at > DATE_SUB(NOW(), INTERVAL 7 DAY)
              LIMIT 1",
            [$candidate->release->title]
        );

        if ($grabbed === null) {
            return null;
        }

        return new Rejection('Verlauf', 'Wurde in den letzten sieben Tagen schon geholt');
    }

    private function humanSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index = $bytes > 0 ? (int) floor(log($bytes, 1024)) : 0;
        $index = min($index, count($units) - 1);

        return sprintf('%.1f %s', $bytes / (1024 ** $index), $units[$index]);
    }
}
