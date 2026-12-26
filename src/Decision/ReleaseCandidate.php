<?php

declare(strict_types=1);

namespace App\Decision;

use App\Domain\MediaType;
use App\Indexer\ReleaseInfo;
use App\Parser\ParsedRelease;

/**
 * Ein Release zusammen mit allem, was zur Beurteilung noetig ist: die
 * Rohangaben vom Indexer, der zerlegte Name und die Zuordnung zur Bibliothek.
 */
final class ReleaseCandidate
{
    /**
     * @param array<string, mixed>       $item      Zeile aus media_item
     * @param list<array<string, mixed>> $units     betroffene Einheiten
     * @param array<string, mixed>       $profile   Qualitaetsprofil des Eintrags
     */
    public function __construct(
        public readonly ReleaseInfo $release,
        public readonly ParsedRelease $parsed,
        public readonly array $item,
        public readonly array $units,
        public readonly array $profile,
    ) {
    }

    public function mediaType(): MediaType
    {
        return MediaType::from((string) $this->item['media_type']);
    }

    public function qualityId(): int
    {
        return $this->parsed->quality?->qualityId ?? 0;
    }

    public function revision(): int
    {
        return $this->parsed->quality?->revision ?? 1;
    }

    /** @return list<int> */
    public function unitIds(): array
    {
        return array_map(static fn (array $u): int => (int) $u['id'], $this->units);
    }

    /**
     * Gesamtlaufzeit der betroffenen Einheiten in Minuten. Grundlage der
     * Groessenpruefung: eine Doppelfolge darf doppelt so gross sein.
     */
    public function totalRuntime(): int
    {
        $itemRuntime = (int) $this->item['runtime'];
        $total       = 0;

        foreach ($this->units as $unit) {
            $total += ((int) ($unit['runtime'] ?? 0)) ?: $itemRuntime;
        }

        return $total;
    }
}
