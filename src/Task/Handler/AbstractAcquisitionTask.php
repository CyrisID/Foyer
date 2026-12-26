<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Core\HttpClient;
use App\Core\HttpClientInterface;
use App\Decision\Decision;
use App\Decision\ReleaseCandidate;
use App\Decision\Specifications;
use App\Domain\QualityProfile;
use App\Download\GrabService;
use App\Indexer\IndexerFactory;
use App\Indexer\NewznabClient;
use App\Indexer\ReleaseInfo;
use App\Library\ReleaseMatcher;
use App\Task\AbstractTask;

/**
 * Gemeinsame Grundlage der beiden Aufgaben, die Releases beschaffen.
 *
 * RssSync und SearchWanted unterscheiden sich nur darin, woher die Releases
 * kommen: die eine holt die Neuzugangsliste jedes Indexers, die andere fragt
 * gezielt nach einem fehlenden Titel. Was danach passiert, ist identisch, und
 * genau das steht hier.
 */
abstract class AbstractAcquisitionTask extends AbstractTask
{
    protected NewznabClient $newznab;
    protected IndexerFactory $indexers;
    protected ReleaseMatcher $matcher;
    protected Specifications $specifications;
    protected GrabService $grabber;

    protected function boot(): void
    {
        $http = $this->httpClient();

        $this->newznab        = (new NewznabClient($http, $this->logger))
            ->mitZaehler(new \App\Indexer\Anfragezaehler($this->database));
        $this->indexers       = new IndexerFactory($this->database);
        $this->matcher        = new ReleaseMatcher($this->database);
        $this->specifications = new Specifications($this->database, $this->config);
        $this->grabber        = $this->grabService();
    }

    /** Ausgelagert, damit Tests einen Ersatz einsetzen koennen. */
    protected function httpClient(): HttpClientInterface
    {
        return new HttpClient();
    }

    protected function grabService(): GrabService
    {
        // Die Fabrik bekommt denselben HTTP-Client wie alles andere. So genuegt
        // es Tests, httpClient() zu ersetzen, statt zusaetzlich am GrabService
        // zu drehen.
        return new GrabService(
            $this->database,
            $this->logger,
            new \App\Download\DownloadClientFactory($this->httpClient())
        );
    }

    /**
     * Beurteilt ein Release: zuordnen, pruefen, Entscheidung zurueckgeben.
     *
     * @param int|null $preferItemId bei gezielter Suche der erwartete Eintrag
     * @param bool     $jahr         auch das Jahr vergleichen, siehe Specifications::jahrStimmt()
     */
    protected function evaluate(ReleaseInfo $release, ?int $preferItemId = null, bool $jahr = false): ?Decision
    {
        $match = $this->matcher->match($release->title, $preferItemId, $release->tmdbId, $release->imdbId);

        if ($match === null) {
            return null;
        }

        $profile = $this->profileFor((int) $match['item']['quality_profile_id']);

        $candidate = new ReleaseCandidate(
            release: $release,
            parsed:  $match['parsed'],
            item:    $match['item'],
            units:   $match['units'],
            profile: [],
        );

        $ablehnungen = $this->specifications->checkAll($candidate, $profile);
        $falsch      = $jahr ? $this->specifications->jahrStimmt($candidate) : null;

        return new Decision($candidate, $falsch === null ? $ablehnungen : [...$ablehnungen, $falsch]);
    }

    private ?\App\Decision\Formatbewertung $formate = null;

    /** Einmal je Lauf: die Formate stehen fest, solange er laeuft. */
    protected function formate(): \App\Decision\Formatbewertung
    {
        return $this->formate ??= new \App\Decision\Formatbewertung($this->database);
    }

    /**
     * Ersatz, wenn der Zugriff am Indexer scheiterte.
     *
     * Bis 0.8.12 wurde nur das beste Release versucht. Lehnte dessen Indexer
     * ab (eigene Zugriffsgrenze erreicht, «zu viele» beim Abholen der NZB),
     * blieben angenommene Releases anderer Indexer ungenutzt, und die
     * Einheit wartete bis zum naechsten Lauf, bei erschoepfter Grenze bis zu
     * einem Tag. Jetzt kommt das beste Release eines anderen Indexers dran.
     *
     * Nur dann: scheiterte die Uebergabe am Download-Client, hilft ein
     * anderes Release nicht, es kostete nur einen weiteren Zugriff.
     *
     * @param list<Decision> $angenommen
     */
    protected function ersatzVonAnderemIndexer(Decision $gescheitert, array $angenommen): ?Decision
    {
        if (!$this->grabber->lagAmIndexer()) {
            return null;
        }

        $indexer = $gescheitert->candidate->release->indexerId;

        return $this->pickBest(array_values(array_filter(
            $angenommen,
            static fn (Decision $d): bool => $d->candidate->release->indexerId !== $indexer
        )));
    }

    /**
     * Waehlt aus mehreren angenommenen Releases das beste aus.
     *
     * Massgeblich ist zuerst die Qualitaet, dann die Revision, dann die
     * Formatpunkte, dann die Prioritaet des Indexers und zuletzt die Groesse.
     * Die Groesse zaehlt als grober Anhaltspunkt fuer die Bitrate, wenn sonst
     * alles gleich ist.
     *
     * @param list<Decision> $accepted
     */
    protected function pickBest(array $accepted): ?Decision
    {
        if ($accepted === []) {
            return null;
        }

        $priorities = $this->database->keyValue('SELECT id, priority FROM indexer');

        usort($accepted, function (Decision $a, Decision $b) use ($priorities): int {
            $profile = $this->profileFor((int) $a->candidate->item['quality_profile_id']);

            $byQuality = $profile->rank($b->candidate->qualityId()) <=> $profile->rank($a->candidate->qualityId());

            if ($byQuality !== 0) {
                return $byQuality;
            }

            $byRevision = $b->candidate->revision() <=> $a->candidate->revision();

            if ($byRevision !== 0) {
                return $byRevision;
            }

            // Bei gleicher Stufe entscheiden die Formate. Genau dafuer sind sie
            // da: «WEBDL-2160p» sagt nichts darueber, ob eine deutsche Tonspur
            // dabei ist oder wer es veroeffentlicht hat.
            $profilId = (int) $a->candidate->item['quality_profile_id'];

            $byFormat = $this->formate()->punkte($b->candidate->release->title, $profilId)
                <=> $this->formate()->punkte($a->candidate->release->title, $profilId);

            if ($byFormat !== 0) {
                return $byFormat;
            }

            // Kleinere Zahl bedeutet hoehere Prioritaet.
            $byIndexer = ((int) ($priorities[$a->candidate->release->indexerId] ?? 25))
                <=> ((int) ($priorities[$b->candidate->release->indexerId] ?? 25));

            if ($byIndexer !== 0) {
                return $byIndexer;
            }

            return $b->candidate->release->size <=> $a->candidate->release->size;
        });

        return $accepted[0];
    }

    /** Ein geholtes Release ins Protokoll; die Suche und der RSS-Abgleich sagen es gleich. */
    protected function geholtMelden(Decision $best, QualityProfile $profile): void
    {
        $this->logger->info(sprintf(
            'Geholt: %s (%s über %s)',
            $best->candidate->release->title,
            $profile->title($best->candidate->qualityId()),
            $best->candidate->release->indexerName
        ));
    }

    /**
     * Haelt ein angenommenes Release zurueck, wenn ein Verzoegerungsprofil das
     * verlangt. Sinn der Sache: kurz warten, ob noch eine bessere Fassung
     * erscheint, statt die erstbeste zu nehmen.
     */
    protected function holdIfDelayed(Decision $decision, QualityProfile $profile): bool
    {
        $einstellung = $this->database->one(
            'SELECT usenet_delay, bypass_if_highest_quality FROM delay_profile ORDER BY `order` ASC LIMIT 1'
        );

        $delay = (int) ($einstellung['usenet_delay'] ?? 0);

        if ($delay <= 0) {
            return false;
        }

        $candidate = $decision->candidate;

        // Die Wunschqualitaet muss nicht warten — es kann ja nichts Besseres
        // mehr kommen. Wer das abschaltet, laesst auch sie die Frist absitzen;
        // sinnvoll, wenn einem die Release-Gruppe wichtiger ist als eine
        // Stunde frueher.
        if ((int) ($einstellung['bypass_if_highest_quality'] ?? 1) === 1
            && $profile->cutoffMet($candidate->qualityId(), $candidate->revision())
        ) {
            return false;
        }

        $publishedAt = $candidate->release->publishedAt;
        $ageMinutes  = $publishedAt === null
            ? PHP_INT_MAX
            : (int) floor((time() - $publishedAt->getTimestamp()) / 60);

        if ($ageMinutes >= $delay) {
            return false;
        }

        $exists = $this->database->scalar(
            'SELECT id FROM pending_release WHERE item_id = ? AND title = ?',
            [(int) $candidate->item['id'], $candidate->release->title]
        );

        if ($exists === null) {
            $this->database->insert('pending_release', [
                'item_id'      => (int) $candidate->item['id'],
                'title'        => $candidate->release->title,
                'reason'       => 'delay',
                'release_data' => json_encode([
                    'download_url' => $candidate->release->downloadUrl,
                    'guid'         => $candidate->release->guid,
                    'size'         => $candidate->release->size,
                    'indexer_id'   => $candidate->release->indexerId,
                    'indexer_name' => $candidate->release->indexerName,
                    // Beim Freigeben wird neu zugeordnet, und das kann an
                    // der Nummer haengen (ReleaseMatcher::gleicherFilm()).
                    'tmdb_id'      => $candidate->release->tmdbId,
                    'imdb_id'      => $candidate->release->imdbId,
                    'unit_ids'     => $candidate->unitIds(),
                ], JSON_UNESCAPED_UNICODE),
                'release_at'   => date('Y-m-d H:i:s', time() + ($delay - $ageMinutes) * 60),
            ]);

            $this->logger->info(sprintf(
                '%s wird %d Minuten zurückgehalten, es könnte noch etwas Besseres kommen.',
                $candidate->release->title,
                $delay - $ageMinutes
            ));
        }

        return true;
    }
}
