<?php

namespace App\Domain\LotManager\Models;

use App\Domain\Inventory\Models\Vehicle;
use App\Domain\LotManager\Enums\ConsignmentDeal;
use App\Domain\LotManager\Enums\ConsignmentStatus;
use App\Domain\LotManager\Enums\PaymentMethod;
use App\Domain\Lots\Concerns\BelongsToLot;
use App\Domain\Support\Money;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A car the seller sells on behalf of its owner. The owner gets an agreed amount (fixed deal) or the sale
 * price less the seller's percentage (commission deal); Consignments::settle() fixes the payout on delivery.
 * The seller's profit on the car is what's left after the payout and its own costs. Owners and managers on Pro.
 *
 * @property int $id
 * @property string $ulid
 * @property int $lot_id
 * @property int $vehicle_id
 * @property string $owner_name
 * @property string|null $owner_phone
 * @property ConsignmentDeal $deal
 * @property int $owner_amount
 * @property int $commission_rate basis points
 * @property string $currency
 * @property Carbon $agreed_on
 * @property string|null $note
 * @property ConsignmentStatus $status
 * @property int|null $sales_order_id
 * @property int|null $sale_amount
 * @property int|null $payout_amount
 * @property Carbon|null $sold_at
 * @property Carbon|null $returned_at
 * @property string|null $return_reason
 * @property Carbon|null $paid_out_at
 * @property PaymentMethod|null $paid_method
 * @property string|null $paid_reference
 * @property int|null $created_by
 */
class Consignment extends Model
{
    use BelongsToLot, HasUlids;

    protected $fillable = ['lot_id', 'vehicle_id', 'owner_name', 'owner_phone', 'deal', 'owner_amount', 'commission_rate', 'currency', 'agreed_on', 'note', 'created_by'];

    protected $hidden = ['id', 'lot_id', 'vehicle_id', 'sales_order_id', 'created_by'];

    protected function casts(): array
    {
        return [
            'deal' => ConsignmentDeal::class,
            'status' => ConsignmentStatus::class,
            'owner_amount' => 'integer',
            'commission_rate' => 'integer',
            'sale_amount' => 'integer',
            'payout_amount' => 'integer',
            'agreed_on' => 'date',
            'sold_at' => 'datetime',
            'returned_at' => 'datetime',
            'paid_out_at' => 'datetime',
            'paid_method' => PaymentMethod::class,
        ];
    }

    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withoutGlobalScope('lot')->withTrashed();
    }

    /** @return BelongsTo<SalesOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id')->withoutGlobalScope('lot');
    }

    /** What the owner gets for a sale at this amount (minor units). */
    public function payoutFor(int $revenue): int
    {
        return $this->deal === ConsignmentDeal::Fixed
            ? $this->owner_amount
            : max(0, $revenue - $this->sellerShare($revenue));
    }

    /** The seller's percentage on a commission deal, rounded to whole naira. */
    public function sellerShare(int $revenue): int
    {
        return (int) (round($revenue * $this->commission_rate / 10000 / 100) * 100);
    }

    /** "Owner gets ₦8,000,000" or "Seller keeps 10%". */
    public function terms(): string
    {
        return $this->deal === ConsignmentDeal::Fixed
            ? 'Owner gets '.Money::format($this->owner_amount, $this->currency)
            : 'Seller keeps '.rtrim(rtrim(number_format($this->commission_rate / 100, 2), '0'), '.').'%';
    }

    public function money(?int $minor): string
    {
        return (string) Money::format($minor ?? 0, $this->currency);
    }
}
