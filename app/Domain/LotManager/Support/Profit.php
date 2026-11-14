<?php

namespace App\Domain\LotManager\Support;

use App\Domain\Inventory\Models\Vehicle;
use App\Domain\LotManager\Enums\ConsignmentStatus;
use App\Domain\LotManager\Models\Commission;
use App\Domain\LotManager\Models\Consignment;
use App\Domain\LotManager\Models\SalesOrder;
use App\Domain\LotManager\Models\VehicleCost;

/**
 * Profit per car = agreed price − discount − the car's costs − (for a consigned car) what its owner gets −
 * commissions (TDD M19). Owner and manager only (LotPolicy::viewCosts); never on customer pages, receipts
 * or API resources.
 */
final class Profit
{
    /** What the seller spent on the car itself. */
    public static function costs(int $vehicleId): int
    {
        return (int) VehicleCost::withoutGlobalScopes()->where('vehicle_id', $vehicleId)->sum('amount');
    }

    /** The car's consignment, if it is (or was) sold for its owner and not given back. */
    public static function consignment(int $vehicleId): ?Consignment
    {
        return Consignment::withoutGlobalScopes()->where('vehicle_id', $vehicleId)
            ->where('status', '!=', ConsignmentStatus::Returned)->latest('id')->first();
    }

    /** What the car's owner gets from a sale at this amount: the settled payout once sold, else by the deal. */
    public static function payout(int $vehicleId, int $revenue): int
    {
        $consignment = self::consignment($vehicleId);

        if ($consignment === null) {
            return 0;
        }

        return $consignment->payout_amount ?? $consignment->payoutFor($revenue);
    }

    /** Profit before commissions (what "% of the profit" commissions are worked out on). */
    public static function gross(SalesOrder $order): int
    {
        $revenue = $order->agreed_price - $order->discount;

        return $revenue - self::costs($order->vehicle_id) - self::payout($order->vehicle_id, $revenue);
    }

    /** @return array{revenue: int, costs: int, commissions: int, profit: int, margin: ?float} */
    public static function forOrder(SalesOrder $order): array
    {
        $revenue = $order->agreed_price - $order->discount;
        $commissions = (int) Commission::withoutGlobalScopes()->where('sales_order_id', $order->id)->sum('amount');

        return self::figures($revenue, self::costs($order->vehicle_id) + self::payout($order->vehicle_id, $revenue), $commissions);
    }

    /** The expected profit on an unsold car at its list price. @return array{revenue: int, costs: int, commissions: int, profit: int, margin: ?float}|null */
    public static function atListPrice(Vehicle $vehicle): ?array
    {
        if (! $vehicle->price) {
            return null;
        }
        $revenue = (int) $vehicle->price;

        return self::figures($revenue, self::costs($vehicle->id) + self::payout($vehicle->id, $revenue), 0);
    }

    /** @return array{revenue: int, costs: int, commissions: int, profit: int, margin: ?float} */
    private static function figures(int $revenue, int $costs, int $commissions): array
    {
        $profit = $revenue - $costs - $commissions;

        return [
            'revenue' => $revenue,
            'costs' => $costs,
            'commissions' => $commissions,
            'profit' => $profit,
            'margin' => $revenue > 0 ? round($profit / $revenue * 100, 1) : null,
        ];
    }
}
