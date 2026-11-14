<?php

namespace App\Domain\LotManager\Models;

use App\Domain\Accounts\Models\User;
use App\Domain\LotManager\Enums\CommissionStatus;
use App\Domain\LotManager\Enums\PaymentMethod;
use App\Domain\Lots\Concerns\BelongsToLot;
use App\Domain\Support\Money;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What the seller owes a staff member or an outside agent for a car that was delivered (AccrueCommissions).
 * One per order and payee type. Owners and managers on Pro only.
 *
 * @property int $id
 * @property string $ulid
 * @property int $lot_id
 * @property int $sales_order_id
 * @property string $payee_type staff or agent
 * @property int|null $user_id
 * @property string $payee_name
 * @property string|null $payee_phone
 * @property int $amount
 * @property string $currency
 * @property string|null $basis
 * @property CommissionStatus $status
 * @property Carbon|null $paid_at
 * @property PaymentMethod|null $paid_method
 * @property int|null $paid_by
 */
class Commission extends Model
{
    use BelongsToLot, HasUlids;

    public const STAFF = 'staff';

    public const AGENT = 'agent';

    protected $fillable = ['lot_id', 'sales_order_id', 'payee_type', 'user_id', 'payee_name', 'payee_phone', 'amount', 'currency', 'basis', 'status'];

    protected $hidden = ['id', 'lot_id', 'sales_order_id', 'user_id', 'paid_by'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'status' => CommissionStatus::class,
            'paid_at' => 'datetime',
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

    /** @return BelongsTo<SalesOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id')->withoutGlobalScope('lot');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function money(): string
    {
        return (string) Money::format($this->amount, $this->currency);
    }
}
