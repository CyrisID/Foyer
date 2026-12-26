<?php

declare(strict_types=1);

namespace App\Task;

use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Domain\QualityProfile;

/**
 * Gemeinsamer Rumpf aller Aufgaben. Der Worker erzeugt sie mit genau dieser
 * Signatur, damit er nichts ueber die einzelne Aufgabe wissen muss.
 */
abstract class AbstractTask implements TaskInterface
{
    /** @var array<int, QualityProfile> Einmal je Lauf gelesen */
    private array $profile = [];

    public function __construct(
        protected readonly Database $database,
        protected readonly Config $config,
        protected readonly Logger $logger,
    ) {
    }

    /**
     * Ein Qualitaetsprofil, einmal je Lauf gelesen. Bis 0.8.29 stand das
     * wortgleich in der Suche und im Import.
     */
    protected function profileFor(int $profileId): QualityProfile
    {
        if (!isset($this->profile[$profileId])) {
            $row = $this->database->one('SELECT * FROM quality_profile WHERE id = ?', [$profileId]);

            if ($row === null) {
                throw new \RuntimeException("Qualitätsprofil $profileId gibt es nicht.");
            }

            $this->profile[$profileId] = new QualityProfile($row, $this->database);
        }

        return $this->profile[$profileId];
    }
}
