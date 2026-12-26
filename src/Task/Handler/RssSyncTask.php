<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Task\TaskProgress;

/**
 * Holt die Neuzugangsliste jedes Indexers und greift zu, was passt.
 *
 * Das ist der Weg fuer alles, was gerade erst erscheint. Was schon laenger
 * fehlt, findet die gezielte Suche in SearchWanted; ein RSS-Abruf reicht dafuer
 * nicht, weil die Liste nur die letzten Stunden abdeckt.
 */
class RssSyncTask extends AbstractAcquisitionTask
{

    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        if (!$this->config->settingBool('rss_sync_enabled', true)) {
            $progress->report(100, 'RSS-Abruf ist abgeschaltet.');

            return;
        }

        $this->boot();

        $indexers = $this->indexers->forRss();

        if ($indexers === []) {
            $this->logger->warn('Kein Indexer für den RSS-Abruf eingerichtet.');
            $progress->report(100, 'Kein Indexer eingerichtet.');

            return;
        }

        $seen      = 0;
        $matched   = 0;
        $grabbed   = 0;
        $held      = 0;
        $rejected  = 0;

        // Erst alle Releases einsammeln, dann entscheiden. Sonst wuerde beim
        // ersten passenden Treffer zugegriffen, obwohl der zweite Indexer
        // vielleicht dieselbe Folge in besserer Qualitaet fuehrt.
        $byUnitKey = [];

        $zaehler = new \App\Indexer\Anfragezaehler($this->database);

        foreach ($indexers as $position => $indexer) {
            $progress->report(
                (int) round($position / count($indexers) * 60),
                sprintf('Rufe %s ab.', $indexer['name'])
            );

            // Der RSS-Abruf ist der groesste Einzelposten: alle fuenfzehn
            // Minuten sind sechsundneunzig Anfragen am Tag. Bei einem Indexer
            // mit hundert Anfragen in 24 Stunden ist damit das ganze
            // Kontingent weg, bevor eine einzige Suche stattgefunden hat.
            //
            // Wer fuer einen Indexer einen eigenen Takt hinterlegt, wird hier
            // ausgelassen, bis er faellig ist.
            $takt = (int) ($indexer['rss_interval_minutes'] ?? 0);

            if ($takt > 0 && $indexer['last_rss_sync'] !== null
                && \App\Core\Uhr::vergangenSeit((string) $indexer['last_rss_sync']) < $takt * 60
            ) {
                continue;
            }

            // Und die Grenze gilt hier wie ueberall.
            if ($zaehler->erschoepft($indexer)) {
                $this->logger->info(sprintf(
                    '%s hat seine Grenze erreicht; RSS-Abruf übersprungen.',
                    $indexer['name']
                ));

                continue;
            }

            try {
                $releases = $this->newznab->fetchRss($indexer, 200);
                $this->indexers->markSuccess((int) $indexer['id'], rss: true);
            } catch (\Throwable $error) {
                $this->logger->warn(sprintf('%s: %s', $indexer['name'], $error->getMessage()));
                $this->indexers->markFailure(
                    (int) $indexer['id'],
                    $error instanceof \App\Indexer\IndexerAbgelehnt ? \App\Indexer\IndexerAbgelehnt::STUFE : 1
                );
                continue;
            }

            foreach ($releases as $release) {
                $seen++;

                $decision = $this->evaluate($release, jahr: true);

                if ($decision === null) {
                    continue;
                }

                $matched++;

                if (!$decision->isAccepted()) {
                    $rejected++;
                    $this->logger->debug(sprintf(
                        '%s abgelehnt: %s',
                        $release->title,
                        $decision->summary()
                    ));
                    continue;
                }

                // Je Einheitenkombination nur einmal zugreifen.
                $key               = implode('-', $decision->candidate->unitIds());
                $byUnitKey[$key][] = $decision;
            }
        }

        $progress->report(70, 'Werte Treffer aus.');

        // Ueberschneidungen erkennen.
        //
        // Gruppiert wird nach genau denselben Folgen. Ein Staffelpaket und
        // eine einzelne Folge daraus sind damit zwei Gruppen, und bis 0.8.12
        // holte der Abruf beide: dieselbe Folge zweimal, und das Paket
        // verdraengte danach womoeglich die bessere Einzelfolge. Jetzt geht
        // es je Eintrag in der Reihenfolge, in der auch eine Suche waehlt
        // (Qualitaet, Formate, dann die groessere Abdeckung), und was sich mit
        // bereits Geholtem oder Zurueckgehaltenem ueberschneidet, entfaellt.
        $vergeben = [];

        foreach ($this->nachVorrang($byUnitKey) as $group) {
            $best = $this->pickBest($group);

            if ($best === null) {
                continue;
            }

            $itemId  = (int) $best->candidate->item['id'];
            $folgen  = $best->candidate->unitIds();
            $schonDa = array_intersect($folgen, array_keys($vergeben[$itemId] ?? []));

            if ($schonDa !== []) {
                $this->logger->debug(sprintf(
                    '%s übergangen: %d der Folgen kommen schon mit einem anderen Release aus diesem Abruf.',
                    $best->candidate->release->title,
                    count($schonDa)
                ));
                continue;
            }

            $vergeben[$itemId] = ($vergeben[$itemId] ?? []) + array_fill_keys($folgen, true);

            $profile = $this->profileFor((int) $best->candidate->item['quality_profile_id']);

            if ($this->holdIfDelayed($best, $profile)) {
                $held++;
                continue;
            }

            $geholt = $this->grabber->grab($best->candidate) !== null;

            // Scheiterte es am Indexer, das beste Release eines anderen,
            // wie bei der gezielten Suche (ersatzVonAnderemIndexer).
            $ersatz = $geholt ? null : $this->ersatzVonAnderemIndexer($best, $group);

            if ($ersatz !== null) {
                if ($this->holdIfDelayed($ersatz, $profile)) {
                    $held++;
                    continue;
                }

                if ($this->grabber->grab($ersatz->candidate) !== null) {
                    $geholt = true;
                    $best   = $ersatz;
                }
            }

            if ($geholt) {
                $grabbed++;
                $this->geholtMelden($best, $profile);
            }
        }

        $summary = sprintf(
            '%d Releases gesichtet, %d zugeordnet, %d geholt, %d zurückgehalten, %d abgelehnt',
            $seen, $matched, $grabbed, $held, $rejected
        );

        $progress->report(100, $summary);
        $this->logger->info("RSS-Abruf beendet: $summary");
    }

    /**
     * Die Gruppen in der Reihenfolge, in der sie zum Zug kommen.
     *
     * Verglichen wird nur innerhalb desselben Eintrags; zwischen zwei Serien
     * gibt es nichts abzuwaegen. Massgeblich ist die beste Entscheidung jeder
     * Gruppe, nach denselben Regeln wie pickBest(). Bei Gleichstand gewinnt,
     * was mehr Folgen abdeckt: ein Staffelpaket vor der Einzelfolge in
     * derselben Qualitaet.
     *
     * @param array<string, list<\App\Decision\Decision>> $gruppen
     * @return list<list<\App\Decision\Decision>>
     */
    private function nachVorrang(array $gruppen): array
    {
        $liste = [];

        foreach ($gruppen as $gruppe) {
            $beste = $this->pickBest($gruppe);

            if ($beste !== null) {
                $liste[] = ['beste' => $beste, 'gruppe' => $gruppe];
            }
        }

        usort($liste, function (array $a, array $b): int {
            $da = $a['beste'];
            $db = $b['beste'];

            $nachEintrag = (int) $da->candidate->item['id'] <=> (int) $db->candidate->item['id'];

            if ($nachEintrag !== 0) {
                return $nachEintrag;
            }

            if ($this->gleichwertig($da, $db)) {
                $nachAbdeckung = count($db->candidate->unitIds()) <=> count($da->candidate->unitIds());

                if ($nachAbdeckung !== 0) {
                    return $nachAbdeckung;
                }
            }

            // Sonst dieselbe Wahl wie zwischen zwei Releases fuer dieselbe Folge.
            return $this->pickBest([$da, $db]) === $da ? -1 : 1;
        });

        return array_column($liste, 'gruppe');
    }

    /** Gleiche Stufe, Fassung und Formatwertung — dann entscheidet die Abdeckung. */
    private function gleichwertig(\App\Decision\Decision $a, \App\Decision\Decision $b): bool
    {
        $profilId = (int) $a->candidate->item['quality_profile_id'];
        $profil   = $this->profileFor($profilId);

        return $profil->rank($a->candidate->qualityId()) === $profil->rank($b->candidate->qualityId())
            && $a->candidate->revision() === $b->candidate->revision()
            && $this->formate()->punkte($a->candidate->release->title, $profilId)
                === $this->formate()->punkte($b->candidate->release->title, $profilId);
    }
}
