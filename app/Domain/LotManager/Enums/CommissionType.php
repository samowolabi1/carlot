<?php

namespace App\Domain\LotManager\Enums;

use App\Domain\Support\HasOptions;

/** How a staff member's commission on a car they sold is worked out. */
enum CommissionType: string
{
    use HasOptions;

    case None = 'none';
    case PercentSale = 'percent_sale';
    case PercentProfit = 'percent_profit';
    case Fixed = 'fixed';

    public function label(): string
    {
        return match ($this) {
            self::None => 'No commission',
            self::PercentSale => '% of the sale price',
            self::PercentProfit => '% of the profit',
            self::Fixed => 'Fixed amount per car',
        };
    }

    public function isPercent(): bool
    {
        return $this === self::PercentSale || $this === self::PercentProfit;
    }
}
