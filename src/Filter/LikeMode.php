<?php

declare(strict_types=1);

namespace Componenta\Cycle\Filter;

enum LikeMode: string
{
    case Contains = 'contains';
    case StartsWith = 'starts';
    case EndsWith = 'ends';
    case Exact = 'exact';

    public function pattern(string $value): string
    {
        return match ($this) {
            self::Contains => "%{$value}%",
            self::StartsWith => "{$value}%",
            self::EndsWith => "%{$value}",
            self::Exact => $value,
        };
    }
}
