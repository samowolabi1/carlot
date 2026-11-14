<?php

namespace App\Domain\LotManager\Enums;

use App\Domain\Support\HasOptions;

/** What a car's owner gets when the seller sells it for them. */
enum ConsignmentDeal: string
{
    use HasOptions;

    case Fixed = 'fixed';
    case Commission = 'commission';

    public function label(): string
    {
        return match ($this) {
            self::Fixed => 'Owner gets an agreed amount',
            self::Commission => 'Seller keeps a percentage',
        };
    }
}
