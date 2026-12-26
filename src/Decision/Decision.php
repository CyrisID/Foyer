<?php

declare(strict_types=1);

namespace App\Decision;

final class Decision
{
    /** @param list<Rejection> $rejections */
    public function __construct(
        public readonly ReleaseCandidate $candidate,
        public readonly array $rejections = [],
    ) {
    }

    public function isAccepted(): bool
    {
        return $this->rejections === [];
    }

    public function summary(): string
    {
        if ($this->isAccepted()) {
            return 'angenommen';
        }

        return implode('; ', array_map(
            static fn (Rejection $r): string => $r->reason,
            $this->rejections
        ));
    }
}
