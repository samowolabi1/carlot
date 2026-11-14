<?php

namespace App\Domain\LotManager\Enums;

use App\Domain\Support\HasOptions;

/** A car sold on behalf of its owner: on sale, sold (owner to be paid), paid out, or given back. */
enum ConsignmentStatus: string
{
    use HasOptions;

    case Active = 'active';
    case Sold = 'sold';
    case PaidOut = 'paid_out';
    case Returned = 'returned';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'On sale',
            self::Sold => 'Sold, owner to be paid',
            self::PaidOut => 'Owner paid',
            self::Returned => 'Returned to owner',
        };
    }
}
