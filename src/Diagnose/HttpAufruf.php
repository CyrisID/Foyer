<?php

declare(strict_types=1);

namespace App\Diagnose;

/** Ein mitgeschriebener HTTP-Aufruf. Geheimnisse sind bereits maskiert. */
final class HttpAufruf
{
    public function __construct(
        public readonly string $methode,
        public readonly string $url,
        public readonly int $status,
        public readonly int $dauerMs,
        public readonly string $auszug,
        public readonly bool $fehler,
    ) {
    }

    public function statusText(): string
    {
        return $this->status === 0 ? 'keine Antwort' : (string) $this->status;
    }
}
