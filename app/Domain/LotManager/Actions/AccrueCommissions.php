<?php

namespace App\Domain\LotManager\Actions;

use App\Domain\LotManager\Enums\CommissionStatus;
use App\Domain\LotManager\Enums\CommissionType;
use App\Domain\LotManager\Enums\OrderStatus;
use App\Domain\LotManager\Models\Commission;
use App\Domain\LotManager\Models\SalesOrder;
use App\Domain\LotManager\Support\Profit;
use App\Domain\Lots\Models\LotMember;
use App\Domain\Support\Money;

/**
 * Works out what is owed for a delivered car: the order's staff member by their commission rule, and the
 * order's outside agent by the amount agreed with them. Idempotent (one row per order and payee type); a
 * commission already paid is never changed. Called by ChangeOrderStatus on delivery and SetOrderAgent.
 */
class AccrueCommissions
{
    public function run(SalesOrder $order): void
    {
        if ($order->status !== OrderStatus::Delivered) {
            return;
        }

        $this->staff($order);
        $this->agent($order);
    }

    private function staff(SalesOrder $order): void
    {
        $member = $order->staff_id
            ? LotMember::query()->where('lot_id', $order->lot_id)->where('user_id', $order->staff_id)->with('user')->first()
            : null;
        $type = $member?->commission_type ?? CommissionType::None;
        $revenue = $order->agreed_price - $order->discount;

        [$amount, $basis] = match ($type) {
            CommissionType::PercentSale => [self::percent($revenue, $member->commission_value ?? 0), $member?->commissionLabel().' ('.Money::format($revenue).')'],
            CommissionType::PercentProfit => [self::percent(max(0, Profit::gross($order)), $member->commission_value ?? 0), $member?->commissionLabel().' ('.Money::format(max(0, Profit::gross($order))).')'],
            CommissionType::Fixed => [$member->commission_value ?? 0, $member?->commissionLabel()],
            CommissionType::None => [0, null],
        };

        $this->save($order, Commission::STAFF, $amount, [
            'user_id' => $order->staff_id,
            'payee_name' => (string) ($member?->user->name ?? $member?->user->phone ?? 'Staff'),
            'payee_phone' => $member?->user->phone,
            'basis' => $basis,
        ]);
    }

    private function agent(SalesOrder $order): void
    {
        $this->save($order, Commission::AGENT, filled($order->agent_name) ? $order->agent_commission : 0, [
            'user_id' => null,
            'payee_name' => (string) $order->agent_name,
            'payee_phone' => $order->agent_phone,
            'basis' => 'Agreed with the agent',
        ]);
    }

    /** @param  array<string, mixed>  $payee */
    private function save(SalesOrder $order, string $type, int $amount, array $payee): void
    {
        $existing = Commission::withoutGlobalScopes()->where('sales_order_id', $order->id)->where('payee_type', $type)->first();

        if ($existing?->status === CommissionStatus::Paid) {
            return;
        }

        if ($amount <= 0) {
            $existing?->delete();

            return;
        }

        $commission = $existing ?? new Commission(['lot_id' => $order->lot_id, 'sales_order_id' => $order->id, 'payee_type' => $type, 'status' => CommissionStatus::Due]);
        $commission->fill([...$payee, 'amount' => $amount, 'currency' => $order->currency]);
        $commission->save();
    }

    /** A percentage (basis points) of an amount, rounded to whole naira. */
    public static function percent(int $amount, int $basisPoints): int
    {
        return (int) (round($amount * $basisPoints / 10000 / 100) * 100);
    }
}
