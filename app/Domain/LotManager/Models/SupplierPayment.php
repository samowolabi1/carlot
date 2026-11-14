<?php

namespace App\Domain\LotManager\Models;

use App\Domain\Accounts\Models\User;
use App\Domain\LotManager\Enums\PaymentMethod;
use App\Domain\Lots\Concerns\BelongsToLot;
use App\Domain\Support\Money;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money the seller paid a supplier. Never deleted: voided with a reason (audit-logged).
 *
 * @property int $id
 * @property string $ulid
 * @property int $lot_id
 * @property int $supplier_id
 * @property int $amount
 * @property string $currency
 * @property PaymentMethod $method
 * @property string|null $reference
 * @property string|null $note
 * @property Carbon $paid_on
 * @property int|null $created_by
 * @property Carbon|null $voided_at
 * @property string|null $void_reason
 */
class SupplierPayment extends Model
{
    use BelongsToLot, HasUlids;

    protected $fillable = ['lot_id', 'supplier_id', 'amount', 'currency', 'method', 'reference', 'note', 'paid_on', 'created_by'];

    protected $hidden = ['id', 'lot_id', 'supplier_id', 'created_by'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'method' => PaymentMethod::class,
            'paid_on' => 'date',
            'voided_at' => 'datetime',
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

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withoutGlobalScope('lot');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function money(): string
    {
        return (string) Money::format($this->amount, $this->currency);
    }
}
