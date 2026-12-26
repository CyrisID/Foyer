<?php

declare(strict_types=1);

namespace App\Web;

/**
 * Blaetterung.
 *
 * Ohne sie berechnet der Bestand seine Unterabfragen fuer jede einzelne Zeile
 * und schickt bei tausend Titeln knapp siebenhundert Kilobyte HTML. Mit hundert
 * Zeilen je Seite kostet dieselbe Ansicht rund zwei statt fuenfzig Millisekunden.
 */
final class Pager
{
    public readonly int $seiten;
    public readonly int $seite;
    public readonly int $versatz;

    /**
     * @param bool $gedeckelt Wurde die Gesamtzahl abgeschnitten? Dann ist
     *     $gesamt eine Untergrenze und die Oberflaeche sagt «mehr als».
     */
    public function __construct(
        public readonly int $gesamt,
        int $seite,
        public readonly int $proSeite = 100,
        public readonly bool $gedeckelt = false,
    ) {
        $this->seiten  = max(1, (int) ceil($gesamt / $this->proSeite));
        $this->seite   = max(1, min($seite, $this->seiten));
        $this->versatz = ($this->seite - 1) * $this->proSeite;
    }

    public function braucht(): bool
    {
        return $this->seiten > 1;
    }

    public function von(): int
    {
        return $this->gesamt === 0 ? 0 : $this->versatz + 1;
    }

    public function bis(): int
    {
        return min($this->versatz + $this->proSeite, $this->gesamt);
    }

    /**
     * Die Seitenzahlen fuer die Leiste: immer erste und letzte, dazu die
     * Nachbarschaft der aktuellen. Ein null steht fuer eine Luecke.
     *
     * @return list<int|null>
     */
    public function leiste(): array
    {
        if ($this->seiten <= 9) {
            return range(1, $this->seiten);
        }

        $zahlen = [1];

        for ($n = max(2, $this->seite - 2); $n <= min($this->seiten - 1, $this->seite + 2); $n++) {
            if ($n - (int) end($zahlen) > 1) {
                $zahlen[] = null;
            }

            $zahlen[] = $n;
        }

        if ($this->seiten - (int) end($zahlen) > 1) {
            $zahlen[] = null;
        }

        $zahlen[] = $this->seiten;

        return $zahlen;
    }
}
