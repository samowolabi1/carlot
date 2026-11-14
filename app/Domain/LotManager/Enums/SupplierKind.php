<?php

namespace App\Domain\LotManager\Enums;

use App\Domain\Support\HasOptions;

/** Where the seller gets cars (and services) from. */
enum SupplierKind: string
{
    use HasOptions;

    case Importer = 'importer';
    case Auction = 'auction';
    case Dealer = 'dealer';
    case Private = 'private';
    case Workshop = 'workshop';
    case Clearing = 'clearing';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Importer => 'Importer',
            self::Auction => 'Auction',
            self::Dealer => 'Another dealer',
            self::Private => 'Private seller',
            self::Workshop => 'Mechanic or workshop',
            self::Clearing => 'Clearing agent',
            self::Other => 'Other',
        };
    }
}
