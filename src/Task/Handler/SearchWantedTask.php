<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Domain\MediaType;
use App\Task\TaskProgress;

/**
 * Sucht gezielt nach dem, was fehlt.
 *
 * Der RSS-Abruf deckt nur ab, was gerade erscheint. Alles Aeltere muss aktiv
 * gesucht werden, und zwar je Eintrag beim Indexer angefragt statt in einer
 * Liste gesucht. Bei Serien geht die Anfrage nach tvdbid, weil Newznab-Indexer
 * danach ordnen; bei Filmen nach tmdbid oder imdbid.
 *
 * Nicht gesucht wird nach Folgen, die noch nicht ausgestrahlt sind, nach
 * Eintraegen ohne Metadaten und nach Folgen, die erst vor Kurzem erfolglos
 * gesucht wurden. Sonst laeuft jede Suche in dieselben Leerlaeufe.
 */
class SearchWantedTask extends AbstractAcquisitionTask
{
    /** Nach einer erfolglosen Suche so lange nicht erneut fragen. */
    private const RETRY_AFTER_HOURS = 6;

    /**
     * Indexer, die in diesem Lauf abgewunken haben.
     *
     * Wer einmal «zu viele Anfragen» sagt, sagt es beim naechsten Titel wieder.
     * Ihn weiter zu fragen bringt nichts und verlaengert nur seine Sperre.
     *
     * @var array<int, true>
     */
    private array $ueberlastet = [];

    /** Ob im letzten Suchlauf ueberhaupt ein Indexer geantwortet hat. */
    private bool $gefragt = false;

    /** @var list<string> Was jeder Indexer beim letzten Suchlauf beigetragen hat. */
    private array $auskunft = [];

    /** Wie viele Beitraege insgesamt kamen, bevor gefiltert wurde. */
    private int $rohtreffer = 0;

    /**
     * Der Satz fuer «nichts gefunden».
     *
     * «Nichts gefunden» allein ist zu duenn. Es kann dreierlei heissen, und die
     * drei brauchen verschiedene Antworten:
     *
     *   - Kein Indexer hat geantwortet   -> am Indexer liegt es
     *   - Alle haben geantwortet, 0 Beitraege -> es gibt das Release nicht
     *   - Beitraege kamen, aber keiner passte -> Titel oder Nummerierung
     *
     * Deshalb steht hier, wer wie viel geliefert hat.
     */
    private function auskunftssatz(): string
    {
        if ($this->auskunft === []) {
            return 'kein Indexer hat geantwortet';
        }

        $wer = implode(', ', $this->auskunft);

        if ($this->rohtreffer === 0) {
            return 'nichts gefunden — ' . $wer;
        }

        return sprintf(
            '%d Beiträge, aber keiner passte — %s',
            $this->rohtreffer,
            $wer
        );
    }

    /** Obergrenze je Durchlauf, damit ein Lauf nicht stundenlang blockiert. */
    protected const MAX_SEARCHES = 40;

    /**
     * Ein ausgesetzter Indexer wird nur nachgefragt, wenn er spaetestens so
     * bald wieder bereitsteht (siehe run()). Laenger haelt keine Sperre, die
     * ein Indexer selbst ausspricht; was darueber liegt, uebernimmt der
     * naechste planmaessige Lauf.
     */
    private const NACHHOLEN_HOECHSTENS_STUNDEN = 24;

    /**
     * Welche Einheiten in Frage kommen.
     *
     * Hier: die ohne jede Datei. Die Aufwertungssuche erbt alles Weitere und
     * tauscht nur diese Bedingung — der ganze Ablauf danach ist derselbe, vom
     * Anfragen beim Indexer bis zum Zugriff.
     */
    protected function auswahl(): string
    {
        return 'NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)';
    }

    /** Nach einer erfolglosen Suche so lange nicht erneut fragen. */
    protected function wartezeit(): int
    {
        return self::RETRY_AFTER_HOURS;
    }

    /** Was gemeldet wird, wenn es nichts zu suchen gibt. */
    protected function nichtsZuTun(): string
    {
        return 'Es fehlt nichts, wonach sich suchen ließe.';
    }

    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        $this->boot();

        if ($this->indexers->forSearch() === []) {
            $ausgesetzt = $this->indexers->ausgesetztFuerSuche();

            // Eingerichtet, aber gerade ausgesetzt, ist etwas anderes als gar
            // nicht eingerichtet. Beides hiess bisher «Kein Indexer für die
            // Suche eingerichtet», und die gezielte Suche fiel aus. Nach dem
            // ersten abgelehnten Zugriff traf das jeden weiteren Teil einer
            // Reihe: einer wurde geholt, der Rest wartete bis zum naechsten
            // planmaessigen Lauf.
            if ($ausgesetzt === []) {
                $this->logger->warn('Kein Indexer für die Suche eingerichtet.');
                $progress->report(100, 'Kein Indexer eingerichtet.');

                return;
            }

            $this->alleAusgesetzt($body, $ausgesetzt, $progress);

            return;
        }

        $this->ohneMetadatenMelden($body);

        $targets = $this->missingTargets($body);
        $total   = count($targets);

        if ($total === 0) {
            $progress->report(100, $this->nichtsZuTun());

            return;
        }

        $searched    = 0;
        $grabbed     = 0;
        $empty       = 0;
        $ausgesetzt  = 0;
        $nichtGeholt = 0;

        /** @var array<int, array{label: string, ab: ?string}> $nachholen je Einheit */
        $nachholen = [];

        foreach ($targets as $index => $target) {
            $progress->report(
                (int) round($index / $total * 100),
                sprintf('Suche %s (%d von %d)', $target['label'], $index + 1, $total)
            );

            $decisions = $this->searchFor($target);

            // Hat kein einziger Indexer geantwortet, wurde auch nicht gesucht.
            // Das darf nicht als «erfolglos» in die Wartezeit eingehen: sonst
            // liegt der Eintrag tagelang still, obwohl nie jemand gefragt hat.
            if (!$this->gefragt) {
                $ausgesetzt++;
                // Nicht als «erfolglos» werten, aber den Grund festhalten:
                // sonst steht in der Liste gar nichts, obwohl es eine Antwort
                // gibt.
                $this->zurueckstellen($target, $nachholen);

                // Bleibt in diesem Lauf noch einer, der gefragt werden kann?
                // Frei heisst: nicht ausgesetzt und nicht schon einmal mit
                // «zu viele» abgewiesen.
                $frei = array_filter(
                    $this->indexers->forSearch(),
                    fn (array $indexer): bool => !isset($this->ueberlastet[(int) $indexer['id']])
                );

                if ($frei === []) {
                    $this->logger->warn(
                        'Alle Indexer winken ab; der Lauf wird abgebrochen und später fortgesetzt.'
                    );

                    // Was danach noch kaeme, wurde ebenso wenig gesucht. Es
                    // bekommt denselben Grund und kommt mit in die Nachholung,
                    // statt stumm liegen zu bleiben.
                    foreach (array_slice($targets, $index + 1) as $rest) {
                        $ausgesetzt++;
                        $this->zurueckstellen($rest, $nachholen);
                    }

                    break;
                }

                continue;
            }

            $searched++;
            $accepted = array_values(array_filter(
                $decisions,
                static fn ($d): bool => $d->isAccepted()
            ));

            if ($accepted === []) {
                $empty++;

                // War dabei ein Indexer ausgesetzt, hat er nicht mitgesucht.
                // Bis 0.8.12 zaehlte das trotzdem als «nichts gefunden»: die
                // Einheit wartete sechs Stunden, und der Grund nannte den
                // fehlenden Indexer nicht. Lag es genau an ihm, etwa weil er
                // nach einem «zu viele» beim vorigen Teil einer Reihe fuenf
                // Minuten aussetzte, kam der Rest der Reihe erst mit dem
                // naechsten planmaessigen Lauf. Jetzt steht er im Grund, und
                // eine gezielte Suche wird nachgeholt, sobald er wieder fragt.
                $fehlend = $this->indexers->ausgesetztFuerSuche();

                // Ohne Entscheidung gibt es keine Ablehnungsgruende — dann
                // erklaert die Auskunft je Indexer, woran es lag.
                $this->markSearched(
                    $target,
                    count($decisions),
                    ($decisions === [] ? $this->auskunftssatz() : $this->gruende($decisions))
                        . ($fehlend === [] ? '' : '; ' . $this->aussetzung($fehlend))
                );

                // Nachgeholt wird, sobald der erste ausgesetzte Indexer wieder
                // fragt: nach einem «zu viele» in fuenf Minuten, nach einer
                // erschoepften Tagesgrenze um Mitternacht. Bis 0.8.12 nur bei
                // hoechstens einer halben Stunde, weil eine einzige Nachholung
                // auf den spaetesten Zeitpunkt aller Einheiten wartete; jetzt
                // bekommt jeder Zeitpunkt seine eigene (siehe nachholen()).
                $ab = $fehlend === [] ? null : min(array_column($fehlend, 'bis'));

                if ($ab !== null && (int) strtotime($ab) <= time() + self::NACHHOLEN_HOECHSTENS_STUNDEN * 3600) {
                    $nachholen[(int) $target['unit_id']] = ['label' => (string) $target['label'], 'ab' => $ab];
                }

                if ($decisions !== []) {
                    $this->logger->debug(sprintf(
                        '%s: %d Treffer, keiner brauchbar. Erster Grund: %s',
                        $target['label'],
                        count($decisions),
                        $decisions[0]->summary()
                    ));
                }

                continue;
            }

            $best    = $this->pickBest($accepted);
            $profile = $this->profileFor((int) $best->candidate->item['quality_profile_id']);

            if ($this->holdIfDelayed($best, $profile)) {
                $this->markSearched(
                    $target,
                    count($decisions),
                    'zurückgehalten, es könnte noch etwas Besseres kommen'
                );

                continue;
            }

            $geholt = $this->grabber->grab($best->candidate) !== null;

            // Scheiterte es am Indexer, das beste Release eines anderen
            // (siehe ersatzVonAnderemIndexer). Was der erste Versuch ueber
            // Grund und Wiederholung wusste, bleibt fuer den Fall, dass auch
            // der Ersatz nicht klappt: nachgeholt wird das bessere.
            $grund    = $this->grabber->letzterGrund();
            $wiederAb = $this->grabber->wiederMoeglichAb();
            $ersatz   = $geholt ? null : $this->ersatzVonAnderemIndexer($best, $accepted);

            if ($ersatz !== null) {
                $this->logger->info(sprintf(
                    '%s: Zugriff über %s gescheitert (%s), versucht wird %s über %s.',
                    $target['label'],
                    $best->candidate->release->indexerName,
                    $grund ?? 'ohne Grund',
                    $ersatz->candidate->release->title,
                    $ersatz->candidate->release->indexerName
                ));

                if ($this->holdIfDelayed($ersatz, $profile)) {
                    $this->markSearched(
                        $target,
                        count($decisions),
                        'zurückgehalten, es könnte noch etwas Besseres kommen'
                    );

                    continue;
                }

                if ($this->grabber->grab($ersatz->candidate) !== null) {
                    $geholt = true;
                    $best   = $ersatz;
                } else {
                    $grund = ($grund ?? 'Grund steht im Protokoll') . sprintf(
                        '; Ersatz über %s: %s',
                        $ersatz->candidate->release->indexerName,
                        $this->grabber->letzterGrund() ?? 'Grund steht im Protokoll'
                    );
                }
            }

            if ($geholt) {
                $grabbed++;
                $this->geholtMelden($best, $profile);

                // Geholt: dann ist der Grund hinfaellig, die Zeile zeigt ab
                // jetzt den Fortschritt.
                $this->markSearched($target, count($decisions), null);

                continue;
            }

            // Gefunden, aber nicht bekommen. Genau das ist der Fall, in dem die
            // Liste vorher «204 Treffer» sagte und sonst nichts — und man
            // ratlos davorsass, weil ja offensichtlich etwas da war.
            $nichtGeholt++;
            $this->markSearched(
                $target,
                count($decisions),
                'gefunden, aber nicht geholt: ' . ($grund ?? 'Grund steht im Protokoll')
            );

            // War das Scheitern voruebergehend und steht sein Ende fest —
            // Zugriffsgrenze, ein Indexer, der fuer ein paar Minuten «zu
            // viele» sagt —, wird der Zugriff dann nachgeholt.
            if ($wiederAb !== null) {
                $nachholen[(int) $target['unit_id']] = ['label' => (string) $target['label'], 'ab' => $wiederAb];
            }
        }

        $nachgeholtUm = $this->nachholen($body, $nachholen);

        $summary = sprintf(
            '%d gesucht, %d geholt, %d ohne brauchbaren Treffer%s%s%s',
            $searched,
            $grabbed,
            $empty,
            $nichtGeholt > 0
                ? sprintf(', %d gefunden, aber nicht geholt', $nichtGeholt)
                : '',
            $ausgesetzt > 0
                ? sprintf(', %d zurückgestellt (Indexer winkte ab)', $ausgesetzt)
                : '',
            $nachgeholtUm !== null
                ? sprintf('; %d erneut %s', count($nachholen), $nachgeholtUm)
                : ''
        );

        $progress->report(100, $summary);
        $this->logger->info("Suche beendet: $summary");
    }

    /**
     * Kein Indexer steht bereit, aber eingerichtet sind welche.
     *
     * Ein planmaessiger Lauf faellt dann aus — der naechste kommt von selbst,
     * und was er nicht geschafft hat, steht dort zuerst an. Eine gezielte
     * Suche dagegen hat jemand angestossen, der auf sie wartet: sie wird an
     * den Eintraegen vermerkt und nachgeholt, sobald ein Indexer wieder
     * bereitsteht.
     *
     * @param array<string, mixed> $body
     * @param list<array{id: int, name: string, bis: string}> $ausgesetzt
     */
    private function alleAusgesetzt(array $body, array $ausgesetzt, TaskProgress $progress): void
    {
        $lage = $this->aussetzung($ausgesetzt);

        if ($body === []) {
            $this->logger->info("Die geplante Suche fällt diesmal aus: $lage.");
            $progress->report(100, "Ausgefallen: $lage");

            return;
        }

        $nachholen = [];

        foreach ($this->missingTargets($body) as $target) {
            $this->zurueckstellen($target, $nachholen, $ausgesetzt);
        }

        if ($nachholen === []) {
            $progress->report(100, $this->nichtsZuTun());

            return;
        }

        $this->logger->info(sprintf('Suche zurückgestellt, %s.', $lage));

        $um = $this->nachholen($body, $nachholen);

        $progress->report(100, sprintf(
            '%d zurückgestellt (%s)%s',
            count($nachholen),
            $lage,
            $um === null ? '' : '; erneut ' . $um
        ));
    }

    /**
     * Eine Einheit, die nicht gesucht werden konnte: Grund vermerken und zum
     * Nachholen vormerken.
     *
     * Der Zeitpunkt der letzten Suche bleibt, wie er ist. Gefragt wurde ja
     * niemand; als «erfolglos gesucht» zaehlte die Einheit sonst in die
     * Wartezeit und laege stundenlang still.
     *
     * @param array<string, mixed> $target
     * @param array<int, array{label: string, ab: ?string}> $nachholen
     * @param list<array{id: int, name: string, bis: string}>|null $ausgesetzt
     */
    private function zurueckstellen(array $target, array &$nachholen, ?array $ausgesetzt = null): void
    {
        $ausgesetzt ??= $this->indexers->ausgesetztFuerSuche();

        $grund = $ausgesetzt === []
            ? $this->auskunftssatz()
            : 'zurückgestellt — ' . $this->aussetzung($ausgesetzt);

        $this->database->update(
            'media_unit',
            ['last_search_reason' => mb_substr($grund, 0, 255)],
            'id = ?',
            [(int) $target['unit_id']]
        );

        // Der fruehste Zeitpunkt: sobald einer wieder fragt, lohnt die Suche.
        $nachholen[(int) $target['unit_id']] = [
            'label' => (string) $target['label'],
            'ab'    => $ausgesetzt === [] ? null : min(array_column($ausgesetzt, 'bis')),
        ];
    }

    /**
     * «Indexer A ausgesetzt bis 01:35» — fuer jeden ausgesetzten Indexer.
     *
     * @param list<array{id: int, name: string, bis: string}> $ausgesetzt
     */
    private function aussetzung(array $ausgesetzt): string
    {
        return implode(', ', array_map(
            static fn (array $indexer): string => sprintf(
                '%s ausgesetzt bis %s',
                $indexer['name'],
                self::zeitpunkt($indexer['bis'])
            ),
            $ausgesetzt
        ));
    }

    /**
     * Holt nach, was dieser Lauf nicht geschafft hat — einmal.
     *
     * Nur eine gezielte Suche wird nachgeholt: auf sie wartet jemand. Der
     * planmaessige Lauf kommt ohnehin wieder, und was er liegen liess, steht
     * dann zuerst an.
     *
     * Und nur einmal. Die Nachholung traegt ein Merkmal und erzeugt selbst
     * keine weitere: ist das Kontingent eines Indexers fuer den ganzen Tag
     * erschoepft, zaehlt beim Anbieter jede Absage mit, und alle paar Minuten
     * anzuklopfen hielte die Sperre nur am Leben. Was auch beim zweiten Mal
     * nicht geht, uebernimmt der naechste planmaessige Lauf.
     *
     * @param array<string, mixed> $body
     * @param array<int, array{label: string, ab: ?string}> $nachholen
     * @return string|null wann nachgeholt wird, etwa «um 01:36»
     */
    private function nachholen(array $body, array $nachholen): ?string
    {
        if ($nachholen === [] || $body === [] || !empty($body['nachgeholt'])) {
            return null;
        }

        $name = $this->auftragsname();

        if ($name === null) {
            return null;
        }

        // Je Zeitpunkt eine eigene Nachholung. Eine gemeinsame musste auf den
        // spaetesten warten, und eine Einheit, deren Indexer in fuenf Minuten
        // wieder fragt, lag dann bis zum Ende der laengsten Sperre still.
        $gruppen = [];

        foreach ($nachholen as $unitId => $eintrag) {
            $gruppen[(string) ($eintrag['ab'] ?? '')][$unitId] = (string) $eintrag['label'];
        }

        ksort($gruppen);

        $warteschlange = new \App\Task\CommandQueue($this->database);
        $termine       = [];

        foreach ($gruppen as $bis => $einheiten) {
            // Eine Minute Luft hinter dem Zeitpunkt. Ohne bekannten Zeitpunkt
            // fuenf Minuten — so lange setzt ein Indexer nach dem ersten
            // Fehlschlag aus.
            $ab = (string) $this->database->scalar(
                'SELECT DATE_ADD(GREATEST(COALESCE(CAST(? AS DATETIME), NOW() + INTERVAL 4 MINUTE), NOW()),
                                 INTERVAL 1 MINUTE)',
                [$bis === '' ? null : $bis]
            );

            $warteschlange->spaeter(
                $name,
                ['unit_ids' => array_keys($einheiten), 'nachgeholt' => true],
                $ab
            );

            $um        = self::wann($ab);
            $termine[] = $um;

            // Am Eintrag sichtbar, nicht nur im Protokoll: wer in «In
            // Bearbeitung» nachsieht, soll lesen, dass es weitergeht und wann.
            //
            // Gekuerzt wird um genau die Laenge des Zusatzes. Mit festen 225
            // Zeichen und einem Termin an einem anderen Tag (35 Zeichen) wurden
            // es 260, mehr als die Spalte fasst; im strengen Modus scheiterte
            // daran der Lauf, nachdem die Nachholung schon eingereiht war.
            $zusatz      = ' · neuer Versuch ' . $um;
            $platzhalter = implode(',', array_fill(0, count($einheiten), '?'));
            $this->database->execute(
                "UPDATE media_unit
                    SET last_search_reason = CONCAT(LEFT(COALESCE(last_search_reason, ''), ?), ?)
                  WHERE id IN ($platzhalter)",
                [max(0, 255 - mb_strlen($zusatz)), $zusatz, ...array_keys($einheiten)]
            );

            $namen = array_values($einheiten);

            $this->logger->info(sprintf(
                'Erneut gesucht wird %s: %s%s.',
                $um,
                implode(', ', array_map(static fn (string $n): string => '«' . $n . '»', array_slice($namen, 0, 5))),
                count($namen) > 5 ? sprintf(' und %d weitere', count($namen) - 5) : ''
            ));
        }

        return implode(', ', array_unique($termine));
    }

    /**
     * «01:35» fuer heute, «12.10. 14:00» fuer einen anderen Tag.
     *
     * Die eigene Zugriffsgrenze wird oft erst am naechsten Tag wieder frei;
     * «neuer Versuch um 14:00» liesse dann offen, welches 14:00 gemeint ist.
     */
    private static function zeitpunkt(string $zeitpunkt): string
    {
        return substr($zeitpunkt, 0, 10) === date('Y-m-d')
            ? substr($zeitpunkt, 11, 5)
            : date('d.m. H:i', (int) strtotime($zeitpunkt));
    }

    /** «um 01:36» oder «am 12.10. um 14:00». */
    private static function wann(string $zeitpunkt): string
    {
        return substr($zeitpunkt, 0, 10) === date('Y-m-d')
            ? 'um ' . substr($zeitpunkt, 11, 5)
            : 'am ' . date('d.m.', (int) strtotime($zeitpunkt)) . ' um ' . substr($zeitpunkt, 11, 5);
    }

    /**
     * Unter welchem Namen dieser Lauf in der Warteschlange steht.
     *
     * Die Aufwertungssuche erbt alles hiervon und muss als «SearchUpgrades»
     * nachgeholt werden, nicht als «SearchWanted». Gesucht wird entlang der
     * Vererbung: ein Testersatz, der von dieser Klasse ableitet, steht selbst
     * nicht in der Liste.
     */
    private function auftragsname(): ?string
    {
        foreach ([static::class, ...array_values(class_parents($this))] as $klasse) {
            $name = array_search($klasse, \App\Task\Registry::TASKS, true);

            if (is_string($name)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Gezielt angefragte Eintraege ohne Metadaten nennen.
     *
     * Ohne Metadaten wird nicht gesucht — es fehlen Jahr und Kennungen. Das
     * geschah bisher stumm: wer vier Teile einer Reihe aufnahm und der
     * Abgleich bei einem scheiterte, sah drei Suchen und keinen Grund fuer
     * die vierte.
     *
     * @param array<string, mixed> $body
     */
    private function ohneMetadatenMelden(array $body): void
    {
        $ids = $this->kennungen($body, 'item_id', 'item_ids');

        if ($ids === []) {
            return;
        }

        $platzhalter = implode(',', array_fill(0, count($ids), '?'));

        foreach ($this->database->all(
            "SELECT title FROM media_item WHERE id IN ($platzhalter) AND last_info_sync IS NULL",
            $ids
        ) as $eintrag) {
            $this->logger->warn(sprintf(
                '«%s» hat noch keine Metadaten und wird deshalb noch nicht gesucht. '
                . 'Das holt der nächste planmäßige Suchlauf nach, sobald der Abgleich sie hat.',
                (string) $eintrag['title']
            ));
        }
    }

    /**
     * Kennungen aus dem Rumpf: einzeln oder als Liste, nur positive Zahlen.
     *
     * @param array<string, mixed> $body
     * @return list<int>
     */
    private function kennungen(array $body, string $einzeln, string $liste): array
    {
        $roh = [];

        if (isset($body[$einzeln])) {
            $roh[] = $body[$einzeln];
        }

        if (isset($body[$liste]) && is_array($body[$liste])) {
            $roh = [...$roh, ...$body[$liste]];
        }

        return array_values(array_unique(array_filter(
            array_map('intval', $roh),
            static fn (int $id): bool => $id > 0
        )));
    }

    /**
     * Was fehlt, ist überwacht, hat Metadaten und wurde bereits ausgestrahlt.
     *
     * @param array<string, mixed> $body
     * @return list<array<string, mixed>>
     */
    protected function missingTargets(array $body): array
    {
        $where  = [];
        $params = [];

        // Einzeln oder als Liste. Die Liste kam mit den Reihen: vier Teile in
        // einem Lauf statt vier Laeufen, die sich gegenseitig den Indexer
        // wegnehmen — und mit dem Nachholen, das genau die Einheiten traegt,
        // die beim ersten Mal liegen blieben.
        foreach (['i.id' => ['item_id', 'item_ids'], 'u.id' => ['unit_id', 'unit_ids']] as $spalte => [$einzeln, $liste]) {
            if (!isset($body[$einzeln]) && !isset($body[$liste])) {
                continue;
            }

            $ids = $this->kennungen($body, $einzeln, $liste);

            // Verlangt, aber leer oder unbrauchbar: dann nichts, nicht alles.
            if ($ids === []) {
                $where[] = '1 = 0';

                continue;
            }

            $where[] = $spalte . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }

        // Bei einer ausdruecklichen Anfrage die Wartezeit uebergehen.
        $respectCooldown = $body === [];

        if ($respectCooldown) {
            $where[]  = '(u.last_search IS NULL OR u.last_search < DATE_SUB(NOW(), INTERVAL ? HOUR))';
            $params[] = $this->wartezeit();
        }

        $condition = $where === [] ? '1 = 1' : implode(' AND ', $where);

        // Die Obergrenze gilt nur fuer den Zeitplan. Wer «Alles suchen»
        // drueckt, meint alles: mit der Grenze kamen immer nur die neuesten
        // Eintraege dran, meist Specials und Titel, die kein Indexer fuehrt,
        // und aeltere Folgen, die sich finden liessen, nie.
        $grenze = $body === [] ? ' LIMIT ' . static::MAX_SEARCHES : '';

        // Reihenfolge: nie Gesuchtes zuerst, dann was am laengsten wartet.
        // Nach Erstausstrahlung allein kamen bei 131 offenen Eintraegen
        // immer dieselben 40 neuesten dran (die Wartezeit ist kuerzer als
        // der Abstand der Laeufe), und 91 wurden nie automatisch gesucht.

        $rows = $this->database->all(
            "SELECT u.id AS unit_id, u.number AS episode, u.air_date,
                    g.number AS season,
                    i.id AS item_id, i.media_type, i.title, i.year,
                    i.tmdb_id, i.tvdb_id, i.imdb_id
               FROM media_unit u
               JOIN media_item i ON i.id = u.item_id
          LEFT JOIN media_group g ON g.id = u.group_id
              WHERE " . $this->auswahl() . "
                -- Nur ein laufender Auftrag haelt eine Folge von der Suche ab.
                -- Hier zaehlte jeder, auch ein gescheiterter: nach «falsche
                -- Sprache» blieb dessen Verknuepfung stehen, und die Ersatzsuche
                -- fand fuer genau diese Folgen nichts zu tun. Ein Hinweis
                -- zaehlt als laufend: dort liegt ein fertiger Download und
                -- wartet auf seinen Import. Dieselbe Liste wie in der Pruefung
                -- «Läuft bereits».
                AND NOT EXISTS (SELECT 1 FROM queue_unit qu
                                  JOIN queue_item q ON q.id = qu.queue_id
                                 WHERE qu.unit_id = u.id
                                   AND q.status NOT IN ('failed', 'imported'))
                AND u.monitored = 1
                AND i.monitored = 1
                AND i.last_info_sync IS NOT NULL
                AND (u.air_date IS NULL OR u.air_date <= CURDATE())
                AND $condition
           ORDER BY u.last_search IS NOT NULL, u.last_search ASC, u.air_date DESC" . $grenze,
            $params
        );

        $targets = [];

        foreach ($rows as $row) {
            $type = MediaType::from((string) $row['media_type']);

            $targets[] = [
                ...$row,
                'type'  => $type,
                'label' => $type === MediaType::Movie
                    ? sprintf('%s (%s)', $row['title'], $row['year'] ?? 'ohne Jahr')
                    : sprintf('%s S%02dE%02d', $row['title'], (int) $row['season'], (int) $row['episode']),
            ];
        }

        return $targets;
    }

    /**
     * @param array<string, mixed> $target
     * @return list<\App\Decision\Decision>
     */
    private function searchFor(array $target): array
    {
        $decisions     = [];
        $this->gefragt = false;
        // Was jeder Indexer beigetragen hat. «Nichts gefunden» ist als Auskunft
        // zu duenn: es kann heissen «keiner hat geantwortet», «alle haben
        // geantwortet und nichts gehabt» oder «es kam etwas, aber nicht die
        // gesuchte Folge». Drei verschiedene Probleme, drei verschiedene
        // Antworten.
        $this->auskunft   = [];
        $this->rohtreffer = 0;

        foreach ($this->indexers->forSearch() as $indexer) {
            if (isset($this->ueberlastet[(int) $indexer['id']])) {
                continue;
            }

            try {
                $releases = $target['type'] === MediaType::Movie
                    ? $this->newznab->searchMovie(
                        $indexer,
                        (string) $target['title'],
                        $target['year'] === null ? null : (int) $target['year'],
                        $target['tmdb_id'] === null ? null : (int) $target['tmdb_id'],
                        $target['imdb_id'] === null ? null : (string) $target['imdb_id'],
                    )
                    : $this->newznab->searchEpisode(
                        $indexer,
                        (string) $target['title'],
                        $target['tvdb_id'] === null ? null : (int) $target['tvdb_id'],
                        $target['season'] === null ? null : (int) $target['season'],
                        $target['episode'] === null ? null : (int) $target['episode'],
                    );

                $this->indexers->markSuccess((int) $indexer['id']);
                $this->gefragt = true;
                $this->rohtreffer += count($releases);
                $this->auskunft[] = sprintf('%s %d', $indexer['name'], count($releases));
            } catch (\App\Indexer\IndexerUeberlastet $absage) {
                // Der Indexer hat abgewinkt, nicht gesucht. Er wird fuer eine
                // Weile ausgesetzt und der Rest dieses Laufs verschont ihn —
                // sonst rennt jede weitere Anfrage in dieselbe Absage.
                $this->logger->warn($absage->getMessage());
                $this->indexers->markFailure((int) $indexer['id'], 1);
                $this->ueberlastet[(int) $indexer['id']] = true;
                $this->auskunft[] = $indexer['name'] . ' ausgesetzt';
                continue;
            } catch (\Throwable $error) {
                $abgelehnt = $error instanceof \App\Indexer\IndexerAbgelehnt;
                $this->logger->warn(sprintf('%s: %s', $indexer['name'], $error->getMessage()));
                $this->indexers->markFailure(
                    (int) $indexer['id'],
                    $abgelehnt ? \App\Indexer\IndexerAbgelehnt::STUFE : 1
                );
                $this->auskunft[] = $indexer['name'] . ($abgelehnt ? ' lehnt den Zugang ab' : ' antwortet nicht');
                continue;
            }

            foreach ($releases as $release) {
                // Der erwartete Eintrag wird mitgegeben: bei einer gezielten
                // Suche steht bereits fest, worum es geht, und der Titel im
                // Release-Namen darf davon abweichen.
                $decision = $this->evaluate($release, (int) $target['item_id'], jahr: true);

                if ($decision === null) {
                    continue;
                }

                // Der Treffer muss auch wirklich die gesuchte Folge enthalten.
                if (!in_array((int) $target['unit_id'], $decision->candidate->unitIds(), true)) {
                    continue;
                }

                $decisions[] = $decision;
            }
        }

        return $decisions;
    }

    /**
     * Den Suchlauf am Eintrag vermerken — samt Ergebnis.
     *
     * Bisher stand hier nur der Zeitpunkt. Warum nichts genommen wurde, ging
     * ins Protokoll auf der Debug-Stufe und war ein paar Stunden spaeter
     * herausgerollt; die Seite «In Bearbeitung» sagte deshalb nur, DASS etwas
     * fehlt. Die Auskunft steht aber ohnehin fest, wenn der Lauf entscheidet.
     *
     * @param array<string, mixed> $target
     */
    private function markSearched(array $target, int $gefunden = 0, ?string $grund = null): void
    {
        $this->database->update(
            'media_unit',
            [
                'last_search'        => date('Y-m-d H:i:s'),
                'last_search_found'  => $gefunden,
                'last_search_reason' => $grund === null ? null : mb_substr($grund, 0, 255),
            ],
            'id = ?',
            [(int) $target['unit_id']]
        );
    }

    /**
     * Die Ablehnungen zu einem Satz zusammenfassen.
     *
     * Zwoelf Releases ergeben zwoelf Begruendungen, und die einzeln zu lesen
     * hilft niemandem. Gezaehlt wird deshalb nach Grund: «Sprache 8 ·
     * Qualitaet 4» sagt in vier Woertern, woran es liegt.
     *
     * @param list<\App\Decision\Decision> $decisions
     */
    private function gruende(array $decisions): string
    {
        $zaehlung = [];

        foreach ($decisions as $decision) {
            foreach ($decision->rejections as $rejection) {
                $zaehlung[$rejection->source] = ($zaehlung[$rejection->source] ?? 0) + 1;
            }
        }

        if ($zaehlung === []) {
            return '';
        }

        arsort($zaehlung);

        $teile = [];

        foreach (array_slice($zaehlung, 0, 3, true) as $quelle => $anzahl) {
            $teile[] = $anzahl > 1 ? "$quelle $anzahl" : (string) $quelle;
        }

        return implode(' · ', $teile);
    }
}
