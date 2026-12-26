<?php

declare(strict_types=1);

namespace App\Diagnose;

/**
 * Eine einzelne Pruefstufe.
 *
 * Der Wert liegt im Feld rat: eine gescheiterte Stufe soll nicht nur sagen,
 * dass etwas nicht ging, sondern was als Naechstes zu tun waere.
 */
final class Stufe
{
    public const OK       = 'ok';
    public const HINWEIS  = 'hinweis';
    public const FEHLER   = 'fehler';

    public function __construct(
        public readonly string $name,
        public readonly string $ergebnis,
        public readonly string $meldung = '',
        public readonly string $rat = '',
        public readonly int $dauerMs = 0,
    ) {
    }

    public static function ok(string $name, string $meldung = '', int $dauerMs = 0): self
    {
        return new self($name, self::OK, $meldung, dauerMs: $dauerMs);
    }

    public static function hinweis(string $name, string $meldung, string $rat = ''): self
    {
        return new self($name, self::HINWEIS, $meldung, $rat);
    }

    public static function fehler(string $name, string $meldung, string $rat = ''): self
    {
        return new self($name, self::FEHLER, $meldung, $rat);
    }

    public function gescheitert(): bool
    {
        return $this->ergebnis === self::FEHLER;
    }
}
