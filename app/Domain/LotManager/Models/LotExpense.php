<?php

namespace App\Domain\LotManager\Models;

use App\Domain\Accounts\Models\User;
use App\Domain\LotManager\Enums\ExpenseCategory;
use App\Domain\Lots\Concerns\BelongsToLot;
use App\Domain\Support\Money;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A running cost of the business (rent, salaries, diesel…), as opposed to a car's own costs (VehicleCost).
 * `spent_on` is the seller's local date. Owners and managers on Pro only; receipts on the private disk.
 *
 * @property int $id
 * @property string $ulid
 * @property int $lot_id
 * @property ExpenseCategory $category
 * @property int $amount
 * @property string $currency
 * @property Carbon $spent_on
 * @property string|null $paid_to
 * @property string|null $note
 * @property string|null $receipt_path
 * @property int|null $created_by
 */
class LotExpense extends Model
{
    use BelongsToLot, HasUlids;

    public const DISK = 'local';

    protected $fillable = ['lot_id', 'category', 'amount', 'currency', 'spent_on', 'paid_to', 'note', 'receipt_path', 'created_by'];

    protected $hidden = ['id', 'lot_id', 'receipt_path', 'created_by'];

    protected function casts(): array
    {
        return [
            'category' => ExpenseCategory::class,
            'amount' => 'integer',
            'spent_on' => 'date',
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
