<?php

declare(strict_types=1);

namespace App\Setup;

final class Requirement
{
    public function __construct(
        public readonly string $label,
        public readonly bool $met,
        public readonly string $found,
        public readonly bool $mandatory = true,
        public readonly string $hint = '',
    ) {
    }
}
