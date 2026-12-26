<?php

declare(strict_types=1);

namespace App\Domain;

enum MediaType: string
{
    case Movie  = 'movie';
    case Series = 'series';

    public function label(): string
    {
        return match ($this) {
            self::Movie  => 'Film',
            self::Series => 'Serie',
        };
    }
}
