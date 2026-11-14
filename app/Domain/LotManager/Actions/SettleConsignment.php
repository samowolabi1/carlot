<?php

namespace App\Domain\LotManager\Actions;

use App\Domain\Audit\AuditLog;
use App\Domain\LotManager\Enums\ConsignmentStatus;
use App\Domain\LotManager\Enums\OrderStatus;
use App\Domain\LotManager\Models\Consignment;
use App\Domain\LotManager\Models\SalesOrder;

/**
 * When a consigned car is delivered, its owner's payout is fixed from the sale (the deal at that moment)
 * and the owner is due to be paid. Called by ChangeOrderStatus inside its transaction; idempotent.
 */
class SettleConsignment
{
    public function run(SalesOrder $order): ?Consignment
    {
        if ($order->status !== OrderStatus::Delivered) {
            return null;
        }

        $consignment = Consignment::withoutGlobalScopes()->where('vehicle_id', $order->vehicle_id)
            ->where('status', ConsignmentStatus::Active)->lockForUpdate()->first();

        if ($consignment === null) {
            return null;
        }

        $revenue = $order->agreed_price - $order->discount;
        $consignment->forceFill([
            'status' => ConsignmentStatus::Sold,
            'sales_order_id' => $order->id,
            'sale_amount' => $revenue,
            'payout_amount' => $consignment->payoutFor($revenue),
            'sold_at' => now(),
        ])->save();

        AuditLog::record('consignment.sold', $consignment, ['sale' => $revenue, 'payout' => $consignment->payout_amount], null, $consignment->lot_id);

        return $consignment;
    }
}
