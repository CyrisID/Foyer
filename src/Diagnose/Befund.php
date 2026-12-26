<?php

declare(strict_types=1);

namespace App\Diagnose;

/**
 * Das Ergebnis einer Pruefung: die Stufen, das Protokoll der Aufrufe und
 * gegebenenfalls Werte, die dabei herausgekommen sind und in das Formular
 * uebernommen werden koennen.
 */
final class Befund
{
    /**
     * @param list<Stufe>      $stufen
     * @param list<HttpAufruf> $aufrufe
     * @param array<string, mixed> $gefunden
     */
    public function __construct(
        public readonly array $stufen,
        public readonly array $aufrufe,
        public readonly array $gefunden = [],
    ) {
    }

    public function gelungen(): bool
    {
        foreach ($this->stufen as $stufe) {
            if ($stufe->gescheitert()) {
                return false;
            }
        }

        return $this->stufen !== [];
    }

    public function gesamtdauer(): int
    {
        $summe = 0;

        foreach ($this->aufrufe as $aufruf) {
            $summe += $aufruf->dauerMs;
        }

        return $summe;
    }

    /** @return array<string, mixed> */
    public function alsJson(): array
    {
        return [
            'gelungen' => $this->gelungen(),
            'stufen'   => array_map(static fn (Stufe $s): array => [
                'name'     => $s->name,
                'ergebnis' => $s->ergebnis,
                'meldung'  => $s->meldung,
                'rat'      => $s->rat,
                'dauer'    => $s->dauerMs,
            ], $this->stufen),
            'aufrufe' => array_map(static fn (HttpAufruf $a): array => [
                'methode' => $a->methode,
                'url'     => $a->url,
                'status'  => $a->statusText(),
                'dauer'   => $a->dauerMs,
                'auszug'  => $a->auszug,
                'fehler'  => $a->fehler,
            ], $this->aufrufe),
            'gefunden' => $this->gefunden,
            'dauer'    => $this->gesamtdauer(),
        ];
    }
}
