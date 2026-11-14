<?php

namespace App\Domain\Lots\Models;

use App\Domain\Accounts\Models\User;
use App\Domain\LotManager\Enums\CommissionType;
use App\Domain\Lots\Enums\LotRole;
use App\Domain\Support\Money;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $lot_id
 * @property int $user_id
 * @property LotRole $role
 * @property int|null $invited_by
 * @property Carbon|null $accepted_at
 * @property CommissionType|null $commission_type (always set in the database; null only on an unsaved row)
 * @property int $commission_value basis points for percentages, minor units for a fixed amount
 */
class LotMember extends Pivot
{
    protected $table = 'lot_members';

    public $incrementing = true;

    protected $fillable = ['lot_id', 'user_id', 'role', 'invited_by', 'accepted_at', 'commission_type', 'commission_value'];

    protected function casts(): array
    {
        return [
            'role' => LotRole::class,
            'accepted_at' => 'datetime',
            'commission_type' => CommissionType::class,
            'commission_value' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Lot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    /** "1.5% of the sale price", "₦50,000 per car" or null without a commission. */
    public function commissionLabel(): ?string
    {
        $type = $this->commission_type ?? CommissionType::None;

        return match ($type) {
            CommissionType::None => null,
            CommissionType::Fixed => Money::format($this->commission_value).' per car',
            default => rtrim(rtrim(number_format($this->commission_value / 100, 2), '0'), '.').'% of the '.($type === CommissionType::PercentSale ? 'sale price' : 'profit'),
        };
    }
}
