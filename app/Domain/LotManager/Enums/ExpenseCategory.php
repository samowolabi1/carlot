<?php

namespace App\Domain\LotManager\Enums;

use App\Domain\Support\HasOptions;

/** The shop's running costs that don't belong to one car (car costs are VehicleCost). */
enum ExpenseCategory: string
{
    use HasOptions;

    case Rent = 'rent';
    case Salaries = 'salaries';
    case Power = 'power';
    case Transport = 'transport';
    case Marketing = 'marketing';
    case Security = 'security';
    case Upkeep = 'upkeep';
    case Phone = 'phone';
    case BankCharges = 'bank_charges';
    case Levies = 'levies';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Rent => 'Rent',
            self::Salaries => 'Salaries and wages',
            self::Power => 'Power and diesel',
            self::Transport => 'Transport and fuel',
            self::Marketing => 'Marketing and adverts',
            self::Security => 'Security',
            self::Upkeep => 'Yard upkeep and repairs',
            self::Phone => 'Phone and data',
            self::BankCharges => 'Bank charges',
            self::Levies => 'Government levies and fees',
            self::Other => 'Other',
        };
    }
}
