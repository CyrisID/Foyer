<?php

declare(strict_types=1);

namespace App\Decision;

final class Rejection
{
    public function __construct(
        public readonly string $source,
        public readonly string $reason,
    ) {
    }
}
