<?php

declare(strict_types=1);

namespace App\Domain;

use App\Core\Database;

/**
 * Beantwortet alle Fragen rund um Qualitaeten: ist sie im Profil erlaubt, wie
 * ordnet sie sich ein, und waere ein Release eine Aufwertung gegenueber dem,
 * was schon auf der Platte liegt.
 *
 * Die Rangfolge steht in quality_definition.rank und nicht in der ID, damit
 * sich spaeter Qualitaeten einschieben lassen, ohne bestehende Daten zu
 * beruehren.
 */
final class QualityProfile
{
    /** @var array<int, int> quality_id => rank */
    private array $ranks;

    /** @var array<int, array{title:string, min:?float, max:?float}> */
    private array $definitions;

    /** @var list<int> erlaubte Qualitaeten in aufsteigender Rangfolge */
    private array $allowed;

    /** @param array<string, mixed> $profile Zeile aus quality_profile */
    public function __construct(private readonly array $profile, Database $database)
    {
        $this->ranks       = [];
        $this->definitions = [];

        foreach ($database->all('SELECT quality_id, title, `rank`, min_size_mb_min, max_size_mb_min FROM quality_definition') as $row) {
            $id                     = (int) $row['quality_id'];
            $this->ranks[$id]       = (int) $row['rank'];
            $this->definitions[$id] = [
                'title' => (string) $row['title'],
                'min'   => $row['min_size_mb_min'] === null ? null : (float) $row['min_size_mb_min'],
                'max'   => $row['max_size_mb_min'] === null ? null : (float) $row['max_size_mb_min'],
            ];
        }

        $items = json_decode((string) $profile['items'], true) ?: [];
        $ids   = [];

        foreach ($items as $entry) {
            if (($entry['allowed'] ?? false) === true && isset($entry['quality_id'])) {
                $ids[] = (int) $entry['quality_id'];
            }
        }

        usort($ids, fn (int $a, int $b): int => $this->rank($a) <=> $this->rank($b));

        $this->allowed = $ids;
    }

    public function name(): string
    {
        return (string) $this->profile['name'];
    }

    public function isAllowed(int $qualityId): bool
    {
        return in_array($qualityId, $this->allowed, true);
    }

    public function rank(int $qualityId): int
    {
        return $this->ranks[$qualityId] ?? 0;
    }

    public function title(int $qualityId): string
    {
        return $this->definitions[$qualityId]['title'] ?? 'Unbekannt';
    }

    /**
     * Die gewuenschten Tonsprachen. Leer heisst: egal.
     *
     * @return list<string>
     */
    public function sprachen(): array
    {
        return \App\Parser\Sprache::ausEingabe($this->profile['languages'] ?? null);
    }

    /**
     * Wird ohne passende Sprache abgelehnt, oder nur nachrangig behandelt?
     *
     * Der Unterschied ist wichtig: wer nur deutsche Filme will, will keine
     * englischen. Wer deutsch bevorzugt, nimmt notfalls auch englisch, statt
     * gar nichts zu bekommen.
     */
    public function spracheZwingend(): bool
    {
        return (bool) ($this->profile['language_required'] ?? false);
    }

    public function upgradeAllowed(): bool
    {
        return (bool) $this->profile['upgrade_allowed'];
    }

    public function id(): int
    {
        return (int) ($this->profile['id'] ?? 0);
    }

    /**
     * Die Untergrenze in Formatpunkten.
     *
     * Null heisst: keine Untergrenze. Das ist die Vorgabe und das bisherige
     * Verhalten.
     */
    public function mindestpunkte(): int
    {
        return (int) ($this->profile['min_format_score'] ?? 0);
    }

    /**
     * Zaehlt «MULTi» als Treffer fuer die geforderte Sprache?
     *
     * Vorgabe ja — meistens ist die gesuchte Sprache dabei. Wer es abschaltet,
     * verlangt eine ausdrueckliche Angabe und verzichtet dafuer auf Treffer.
     */
    public function multiGilt(): bool
    {
        return (int) ($this->profile['multi_gilt'] ?? 1) === 1;
    }

    public function cutoffRank(): int
    {
        return $this->rank((int) $this->profile['cutoff_quality_id']);
    }

    /** Ist die Wunschqualitaet erreicht, wird nicht weiter gesucht. */
    public function cutoffMet(int $qualityId, int $revision = 1): bool
    {
        return $this->rank($qualityId) >= $this->cutoffRank();
    }

    /**
     * Waere das neue Release besser als das vorhandene?
     *
     * Bei gleichem Rang entscheidet die Revision: ein PROPER oder REPACK
     * derselben Qualitaet ist eine Aufwertung, eine zweite Fassung ohne
     * Kennzeichnung nicht.
     */
    public function isUpgrade(int $currentQuality, int $currentRevision, int $newQuality, int $newRevision): bool
    {
        $currentRank = $this->rank($currentQuality);
        $newRank     = $this->rank($newQuality);

        if ($newRank !== $currentRank) {
            return $newRank > $currentRank;
        }

        return $newRevision > $currentRevision;
    }

    /**
     * Zulaessige Groesse in Byte fuer eine Qualitaet bei gegebener Laufzeit.
     *
     * @return array{0: ?int, 1: ?int} untere und obere Schranke
     */
    public function sizeLimits(int $qualityId, int $runtimeMinutes): array
    {
        $definition = $this->definitions[$qualityId] ?? null;

        if ($definition === null || $runtimeMinutes <= 0) {
            return [null, null];
        }

        $min = $definition['min'] === null ? null : (int) ($definition['min'] * $runtimeMinutes * 1024 * 1024);
        $max = $definition['max'] === null || $definition['max'] <= 0
            ? null
            : (int) ($definition['max'] * $runtimeMinutes * 1024 * 1024);

        return [$min, $max];
    }
}
