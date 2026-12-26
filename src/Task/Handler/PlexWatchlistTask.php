<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Core\HttpClient;
use App\Core\HttpClientInterface;
use App\Domain\MediaType;
use App\Plex\PlexSettings;
use App\Plex\PlexTvClient;
use App\Task\AbstractTask;
use App\Task\TaskProgress;

/**
 * Macht aus dem, was jemand bei Plex vormerkt, einen Antrag in Foyer.
 *
 * Gelesen wird je Konto mit dessen eigenem Merkmal, nicht mit dem des
 * Besitzers: die Merkliste ist persönlich, und wer sie nicht freigeben will,
 * meldet sich einfach nicht über Plex an.
 *
 * Der Antrag entsteht auf dem üblichen Weg und durchläuft dieselbe Freigabe
 * wie ein von Hand gestellter. Wer selbst freigeben darf, bekommt ihn sofort
 * genehmigt; für alle anderen landet er beim Verwalter.
 */
class PlexWatchlistTask extends AbstractTask
{

    /**
     * Abgeschaltet oder ohne Konto mit Plex-Merkmal: nichts abzurufen. Dieselbe
     * Bedingung wie am Anfang von run(), nur ohne die ganze Aufgabe.
     */
    public static function istLeerlauf(\App\Core\Database $db): bool
    {
        $an = static fn (string $name): bool => in_array(
            (string) $db->scalar('SELECT value FROM config WHERE name = ?', [$name]),
            ['1', 'true', 'yes'],
            true
        );

        return !$an('plex_enabled') || !$an('plex_watchlist')
            || $db->scalar("SELECT 1 FROM app_user WHERE plex_token IS NOT NULL AND plex_token <> '' LIMIT 1") === null;
    }

    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        $einstellungen = PlexSettings::aus($this->config);

        if (!$einstellungen->aktiv || !$einstellungen->watchlist) {
            $progress->report(100, 'Die Merkliste ist abgeschaltet.');

            return;
        }

        $konten = $this->database->all(
            'SELECT id, username, display_name, plex_token, auto_approve, role, request_limit
               FROM app_user WHERE plex_token IS NOT NULL AND plex_token <> ?',
            ['']
        );

        if ($konten === []) {
            $progress->report(100, 'Kein Konto mit Plex-Merkmal.');

            return;
        }

        $client = new PlexTvClient($this->httpClient(), $einstellungen->clientId);

        $gesichtet = 0;
        $neu       = 0;
        $bekannt   = 0;
        $ohneTmdb  = 0;
        $begrenzt  = 0;

        foreach ($konten as $index => $konto) {
            $progress->report(
                (int) round($index / count($konten) * 100),
                sprintf('Merkliste von %s', $konto['display_name'] ?: $konto['username'])
            );

            try {
                $eintraege = $client->merkliste((string) $konto['plex_token']);
            } catch (\Throwable $fehler) {
                $this->logger->warn(sprintf(
                    'Merkliste von %s nicht abrufbar: %s',
                    $konto['username'],
                    $fehler->getMessage()
                ));
                continue;
            }

            // Das Kontingent gilt auch hier. Bis 0.8.12 legte die Merkliste
            // Antraege an, so viele darauf standen, waehrend derselbe Nutzer
            // in Foyer nach dem zehnten abgewiesen wurde. Was darueber liegt,
            // bleibt auf der Merkliste und kommt mit einem spaeteren Abruf,
            // sobald das Kontingent es zulaesst.
            $frei     = $this->freiImKontingent($konto);
            $zurueck  = 0;

            foreach ($eintraege as $eintrag) {
                $gesichtet++;

                // Ohne TMDB-Nummer liesse sich der Eintrag später weder
                // nachschlagen noch suchen. Plex liefert sie fast immer mit.
                if ($eintrag['tmdb'] === null) {
                    $ohneTmdb++;
                    continue;
                }

                if ($this->schonBekannt($eintrag)) {
                    $bekannt++;
                    continue;
                }

                if ($frei !== null && $frei <= 0) {
                    $zurueck++;
                    continue;
                }

                $this->antragAnlegen($konto, $eintrag);
                $neu++;

                if ($frei !== null) {
                    $frei--;
                }
            }

            $begrenzt += $zurueck;
            $this->kontingentMelden($konto, $zurueck);
        }

        $bilanz = sprintf(
            '%d Einträge gesichtet, %d neue Anträge, %d bereits bekannt, %d ohne TMDB-Nummer%s',
            $gesichtet, $neu, $bekannt, $ohneTmdb,
            $begrenzt > 0 ? sprintf(', %d über dem Kontingent', $begrenzt) : ''
        );

        $progress->report(100, $bilanz);
        $this->logger->info("Plex-Merkliste: $bilanz");
    }

    /**
     * Wie viele Antraege dieses Konto in den letzten dreissig Tagen noch
     * stellen darf, oder null ohne Grenze. Dieselbe Rechnung wie beim Antrag
     * von Hand (QueueController::createRequest).
     *
     * @param array<string, mixed> $konto
     */
    private function freiImKontingent(array $konto): ?int
    {
        if ($konto['request_limit'] === null) {
            return null;
        }

        $gestellt = (int) $this->database->scalar(
            'SELECT COUNT(*) FROM request WHERE requested_by = ? AND requested_at > DATE_SUB(NOW(), INTERVAL 30 DAY)',
            [(int) $konto['id']]
        );

        return max(0, (int) $konto['request_limit'] - $gestellt);
    }

    /**
     * Sagt einmal, dass Eintraege ueber dem Kontingent warten, und einmal,
     * wenn es wieder passt. Der Abruf laeuft halbstuendlich; dieselbe Zeile
     * jedes Mal haette das Protokoll gefuellt.
     *
     * @param array<string, mixed> $konto
     */
    private function kontingentMelden(array $konto, int $zurueck): void
    {
        $schluessel = 'merkliste_kontingent_' . (int) $konto['id'];
        $gemeldet   = $this->config->setting($schluessel) !== null;

        if ($zurueck > 0 && !$gemeldet) {
            $this->config->saveSetting($schluessel, date('Y-m-d H:i:s'));
            $this->logger->info(sprintf(
                'Merkliste von %s: das Kontingent von %d Anträgen im Monat ist erreicht; '
                . '%d %s, bis wieder Platz ist.',
                $konto['username'],
                (int) $konto['request_limit'],
                $zurueck,
                $zurueck === 1 ? 'Eintrag wartet' : 'Einträge warten'
            ));
        } elseif ($zurueck === 0 && $gemeldet) {
            $this->config->loeschen($schluessel);
        }
    }

    /** @param array{tmdb:?int, art:string} $eintrag */
    private function schonBekannt(array $eintrag): bool
    {
        // Plex liefert TMDB-Kennungen. Sie werden als Querverweis gesucht,
        // unabhaengig davon, welche Quelle gerade eingestellt ist.
        $imBestand = $this->database->scalar(
            'SELECT id FROM media_item WHERE media_type = ? AND tmdb_id = ?',
            [$eintrag['art'], $eintrag['tmdb']]
        );

        if ($imBestand !== null) {
            return true;
        }

        // Ein abgelehnter Antrag zählt nicht als bekannt: wer den Titel danach
        // erneut vormerkt, meint es offenbar ernst.
        return $this->database->scalar(
            'SELECT id FROM request WHERE media_type = ? AND tmdb_id = ? AND status <> ?',
            [$eintrag['art'], $eintrag['tmdb'], 'declined']
        ) !== null;
    }

    /**
     * @param array<string, mixed> $konto
     * @param array{titel:string, jahr:?int, art:string, tmdb:?int} $eintrag
     */
    private function antragAnlegen(array $konto, array $eintrag): void
    {
        $sofort = (bool) $konto['auto_approve'] || in_array($konto['role'], ['admin', 'manager'], true);

        $staffeln = $this->staffelwahl($eintrag['art']);

        $antragId = $this->database->insert('request', [
            'media_type'   => $eintrag['art'],
            'metadata_source' => 'tmdb',
            'metadata_id'     => (string) $eintrag['tmdb'],
            'tmdb_id'         => $eintrag['tmdb'],
            'title'        => $eintrag['titel'],
            'year'         => $eintrag['jahr'],
            // Welche Staffeln gemeint sind, im Format der Staffelauswahl. Wer
            // freigibt, sieht es am Antrag (siehe QueueController::requests).
            'seasons'      => $staffeln === null ? null : json_encode($staffeln),
            'status'       => $sofort ? 'approved' : 'pending',
            'requested_by' => (int) $konto['id'],
            'decided_by'   => $sofort ? (int) $konto['id'] : null,
            'decided_at'   => $sofort ? date('Y-m-d H:i:s') : null,
        ]);

        $this->logger->info(sprintf(
            'Aus der Merkliste von %s: %s%s%s',
            $konto['username'],
            $eintrag['titel'],
            $eintrag['jahr'] !== null ? " ({$eintrag['jahr']})" : '',
            $sofort ? ', sofort freigegeben' : ''
        ));

        if (!$sofort) {
            return;
        }

        // Freigegebene Anträge werden gleich zu einem Eintrag. Denselben Weg
        // nimmt auch eine Freigabe von Hand.
        $this->eintragAnlegen($antragId, $eintrag, $staffeln);
    }

    /**
     * Welche Staffeln einer Serie aus der Merkliste ueberwacht werden.
     *
     * Bis 0.8.12 immer alle: wer bei Plex eine Serie mit zwanzig Staffeln
     * vormerkte, bekam zwanzig Staffeln geladen, samt Extras. Jetzt nach der
     * Einstellung unter Plex — die erste Staffel, die neueste, oder alle.
     * Null heisst alle.
     *
     * @return list<string>|null
     */
    private function staffelwahl(string $art): ?array
    {
        if ($art !== MediaType::Series->value) {
            return null;
        }

        return match ((string) $this->config->setting('plex_watchlist_staffeln', 'erste')) {
            'alle'    => null,
            'neueste' => ['neueste:*'],
            default   => ['1:*'],
        };
    }

    /**
     * @param array{titel:string, jahr:?int, art:string, tmdb:?int} $eintrag
     * @param list<string>|null $staffeln
     */
    private function eintragAnlegen(int $antragId, array $eintrag, ?array $staffeln = null): void
    {
        $typ = MediaType::from($eintrag['art']);

        $wurzel = $this->database->one(
            'SELECT * FROM root_folder WHERE media_type IN (?, ?) ORDER BY id LIMIT 1',
            [$typ->value, 'both']
        );

        $profil = $this->database->scalar('SELECT id FROM quality_profile ORDER BY id LIMIT 1');

        if ($profil === null) {
            $this->logger->warn('Kein Qualitätsprofil vorhanden, der Eintrag wird nicht angelegt.');

            return;
        }

        $titel = $eintrag['titel'];

        $eintragId = $this->database->insert('media_item', [
            'media_type'         => $typ->value,
            'title'              => $titel,
            'sort_title'         => mb_strtolower($titel, 'UTF-8'),
            // Ueber den Parser: sonst weicht der Schluessel von dem ab,
            // mit dem der Abgleich spaeter sucht.
            'clean_title'        => (new \App\Parser\ReleaseParser())->normaliseForMatching($titel),
            'year'               => $eintrag['jahr'],
            // Aus Plex kommt eine TMDB-Kennung. Ist eine andere Quelle
            // eingestellt, bleibt metadata_id leer und der Abgleich sucht den
            // Titel selbst; die Querverweisspalte bleibt trotzdem gefuellt.
            'metadata_source'    => 'tmdb',
            'metadata_id'        => (string) $eintrag['tmdb'],
            'tmdb_id'            => $eintrag['tmdb'],
            'root_folder_id'     => $wurzel === null ? null : (int) $wurzel['id'],
            'quality_profile_id' => (int) $profil,
            'monitored'          => 1,
        ]);

        if ($typ === MediaType::Movie) {
            $this->database->insert('media_unit', ['item_id' => $eintragId, 'monitored' => 1]);
        }

        $this->database->update('request', ['item_id' => $eintragId], 'id = ?', [$antragId]);

        $warteschlange = new \App\Task\CommandQueue($this->database);

        // Mit Staffelwahl legt der Abgleich die Folgen ungewollt an und
        // schaltet danach die gewaehlten ein; die Suche stoesst er dann selbst
        // an (RefreshMetadataTask::ueberwachungSetzen). Ohne Wahl wie bisher.
        if ($staffeln !== null) {
            $warteschlange->push('RefreshMetadata', ['item_id' => $eintragId, 'ueberwache' => $staffeln], 1, 'system');

            return;
        }

        $warteschlange->push('RefreshMetadata', ['item_id' => $eintragId], 1, 'system');
        $warteschlange->push('SearchWanted', ['item_id' => $eintragId], 2, 'system');
    }

    protected function httpClient(): HttpClientInterface
    {
        return new HttpClient();
    }
}
