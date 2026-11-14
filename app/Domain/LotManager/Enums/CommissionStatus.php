<?php

namespace App\Domain\LotManager\Enums;

use App\Domain\Support\HasOptions;

/** A commission is due when its car is delivered, and paid when the seller pays it out. */
enum CommissionStatus: string
{
    use HasOptions;

    case Due = 'due';
    case Paid = 'paid';

    public function label(): string
    {
        return match ($this) {
            self::Due => 'Due',
            self::Paid => 'Paid',
        };
    }
}
