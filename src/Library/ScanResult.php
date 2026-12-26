<?php

declare(strict_types=1);

namespace App\Library;

/**
 * Bilanz eines Durchlaufs. Wird am Ende protokolliert, damit nachvollziehbar
 * bleibt, was ein Scan tatsaechlich veraendert hat.
 */
final class ScanResult
{
    public int $foldersSeen    = 0;
    public int $filesSeen      = 0;
    public int $itemsCreated   = 0;
    public int $itemsMatched   = 0;
    public int $filesImported  = 0;
    public int $filesKnown     = 0;
    public int $filesRemoved   = 0;
    public int $unparsable     = 0;

    /** @var list<string> */
    public array $skipped = [];

    public function note(string $message): void
    {
        // Nur die ersten Faelle sammeln, sonst wird der Bericht unbrauchbar lang.
        if (count($this->skipped) < 50) {
            $this->skipped[] = $message;
        }
    }

    public function summary(): string
    {
        return sprintf(
            '%d Ordner, %d Dateien: %d Einträge neu, %d zugeordnet, %d Dateien übernommen, '
            . '%d bereits bekannt, %d entfernt, %d nicht erkannt',
            $this->foldersSeen,
            $this->filesSeen,
            $this->itemsCreated,
            $this->itemsMatched,
            $this->filesImported,
            $this->filesKnown,
            $this->filesRemoved,
            $this->unparsable
        );
    }
}
